<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Auth;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Repository\SecurityIntegrationConfigLoader;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClient;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClientInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\MailboxSecretCipher;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailAuthException;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailServer;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\WebmailMailboxAccountRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Repository\SqlWebmailMailboxAccountRepository;
use DateTimeImmutable;
use PDO;
use Yiisoft\Session\SessionInterface;

/**
 * Web OAuth 2.0 Authorization Code + PKCE (`S256`) Flow for `XOAUTH2` Mailboxes.
 *
 * Resolves OAuth endpoints strictly from `#80 integrations` (zero hardcoded domains),
 * binds CSRF `state` and PKCE `code_verifier` to the authenticated user session,
 * exchanges authorization codes via IP-pinned `SsrfProtectionClientInterface`, and
 * persists AAD-encrypted tokens into `{prefix}mod_user_mailboxes_records`.
 */
final readonly class WebmailOAuth2PkceFlowService
{
    public const string SESSION_KEY = 'webmail_oauth2_pkce';
    private const int STATE_TTL_SECONDS = 600;
    private const int MAX_PENDING_STATES = 5;

    private SecurityIntegrationConfigLoader $integrationLoader;
    private SsrfProtectionClientInterface $httpClient;
    private ?WebmailMailboxAccountRepositoryInterface $accountRepo;

    public function __construct(
        private EncryptionServiceInterface $encryption,
        ?SecurityIntegrationConfigLoader $integrationLoader = null,
        ?SsrfProtectionClientInterface $httpClient = null,
        ?PDO $pdo = null,
        private ?string $tablePrefix = null,
        private ?SessionInterface $session = null,
        ?WebmailMailboxAccountRepositoryInterface $accountRepo = null,
    ) {
        $resolvedPdo = $pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        $this->integrationLoader = $integrationLoader
            ?? new SecurityIntegrationConfigLoader($resolvedPdo, $this->encryption);
        $this->httpClient = $httpClient ?? new SsrfProtectionClient();
        $this->accountRepo = $accountRepo ?? ($resolvedPdo !== null
            ? new SqlWebmailMailboxAccountRepository($resolvedPdo, $this->tablePrefix)
            : null);
    }

    /**
     * Initiates an OAuth 2.0 Authorization Code + PKCE (`S256`) flow and returns the redirect URL.
     */
    public function beginAuthorization(
        UserMailbox $mailbox,
        ?MailServer $server,
        int $actorUserId,
        string $basePath = '',
    ): string {
        if ($actorUserId <= 0 || $mailbox->owner !== $actorUserId) {
            throw new WebmailAuthException('Only the mailbox owner can authorize OAuth 2.0 credentials.');
        }

        $integrationId = $mailbox->oauthIntegrationId ?? $server?->oauthIntegrationId;
        $provider = $this->integrationLoader->loadOAuthIntegrationById($integrationId);
        if ($provider === null || $provider['authorize_url'] === '') {
            throw new WebmailAuthException('Active OAuth 2.0 integration with authorize_url is not configured.');
        }
        $this->assertHttpsUrl($provider['authorize_url'], 'OAuth 2.0 authorize_url must use HTTPS.');

        $redirectUri = $this->resolveRedirectUri($provider['redirect_uri'], $basePath);
        $state = bin2hex(random_bytes(32));
        $verifier = $this->base64UrlEncode(random_bytes(48));
        $challenge = $this->base64UrlEncode(hash('sha256', $verifier, true));

        $this->storeSessionPkceState($state, [
            'mailbox_id'     => $mailbox->id,
            'user_id'        => $actorUserId,
            'integration_id' => $provider['id'],
            'verifier'       => $verifier,
            'redirect_uri'   => $redirectUri,
            'expires_at'     => time() + self::STATE_TTL_SECONDS,
        ]);

        $query = [
            'response_type'         => 'code',
            'client_id'             => $provider['client_id'],
            'redirect_uri'          => $redirectUri,
            'state'                 => $state,
            'code_challenge'        => $challenge,
            'code_challenge_method' => 'S256',
            'access_type'           => 'offline',
            'prompt'                => 'consent',
            'login_hint'            => $mailbox->email,
        ];
        if ($provider['scopes'] !== '') {
            $query['scope'] = $provider['scopes'];
        }
        $sep = str_contains($provider['authorize_url'], '?') ? '&' : '?';

        return $provider['authorize_url'] . $sep . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Completes OAuth 2.0 callback, exchanges `code` + PKCE `code_verifier`, and stores encrypted tokens.
     */
    public function completeCallback(string $code, string $state, int $actorUserId): int
    {
        $cleanCode = trim($code);
        $cleanState = trim($state);
        if ($cleanCode === '' || $cleanState === '' || $actorUserId <= 0) {
            throw new WebmailAuthException('Invalid OAuth 2.0 authorization callback parameters.');
        }

        $pending = $this->consumeSessionPkceState($cleanState);
        if (
            $pending === null
            || (int) ($pending['user_id'] ?? 0) !== $actorUserId
            || (int) ($pending['expires_at'] ?? 0) < time()
        ) {
            throw new WebmailAuthException('Expired or mismatched OAuth 2.0 PKCE state.');
        }

        $mailboxId = (int) ($pending['mailbox_id'] ?? 0);
        $integrationId = (int) ($pending['integration_id'] ?? 0);
        $provider = $this->integrationLoader->loadOAuthIntegrationById($integrationId > 0 ? $integrationId : null);
        if ($provider === null || $mailboxId <= 0) {
            throw new WebmailAuthException('OAuth 2.0 integration is no longer available.');
        }

        $form = [
            'grant_type'    => 'authorization_code',
            'code'          => $cleanCode,
            'redirect_uri'  => (string) ($pending['redirect_uri'] ?? ''),
            'client_id'     => $provider['client_id'],
            'code_verifier' => (string) ($pending['verifier'] ?? ''),
        ];
        if ($provider['client_secret'] !== '') {
            $form['client_secret'] = $provider['client_secret'];
        }

        $resp = $this->httpClient->post(
            $provider['token_url'],
            [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Accept'       => 'application/json',
            ],
            http_build_query($form, '', '&', PHP_QUERY_RFC3986),
            10
        );
        $decoded = $resp['status'] === 200 ? json_decode($resp['body'], true) : null;
        $accessToken = is_array($decoded) ? trim((string) ($decoded['access_token'] ?? '')) : '';
        if ($accessToken === '') {
            throw new WebmailAuthException('OAuth 2.0 provider rejected authorization code exchange.');
        }

        $refreshToken = trim((string) ($decoded['refresh_token'] ?? ''));
        $expiresIn = max(60, (int) ($decoded['expires_in'] ?? 3600));
        $expiresAt = (new DateTimeImmutable())->modify('+' . $expiresIn . ' seconds')->format('Y-m-d H:i:s');
        $this->persistAuthorizedTokens([
            'mailbox_id'     => $mailboxId,
            'actor_user_id'  => $actorUserId,
            'integration_id' => $provider['id'],
            'access_token'   => $accessToken,
            'refresh_token'  => $refreshToken,
            'expires_at'     => $expiresAt,
        ]);

        return $mailboxId;
    }

    /**
     * @param array{
     *     mailbox_id: int, actor_user_id: int, integration_id: int,
     *     access_token: string, refresh_token: string, expires_at: string
     * } $payload
     */
    private function persistAuthorizedTokens(array $payload): void
    {
        if ($this->accountRepo === null) {
            throw new WebmailAuthException('Database connection unavailable for OAuth 2.0 persistence.');
        }
        $mailboxId = $payload['mailbox_id'];
        $prefix = $this->tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $encAccess = MailboxSecretCipher::encrypt($this->encryption, $payload['access_token'], $prefix, $mailboxId);
        $encRefresh = $payload['refresh_token'] !== ''
            ? MailboxSecretCipher::encrypt($this->encryption, $payload['refresh_token'], $prefix, $mailboxId)
            : null;

        $saved = $this->accountRepo->saveOAuthTokens(
            $mailboxId,
            $encAccess,
            $encRefresh,
            $payload['expires_at'],
            $payload['actor_user_id'],
            $payload['integration_id']
        );
        if (!$saved) {
            throw new WebmailAuthException('Mailbox ownership verification failed during OAuth 2.0 token save.');
        }
    }

    private function resolveRedirectUri(string $configuredUri, string $basePath): string
    {
        if ($configuredUri !== '') {
            $this->assertHttpsUrl($configuredUri, 'OAuth 2.0 redirect_uri must use HTTPS.');
            return $configuredUri;
        }
        $appUrl = rtrim(RuntimeSettingResolver::getString('app_url', null, null, ''), '/');
        if ($appUrl === '') {
            throw new WebmailAuthException('Configure redirect_uri in OAuth 2.0 integration or app_url in settings.');
        }
        $this->assertHttpsUrl($appUrl, 'System app_url must use HTTPS for OAuth 2.0 callbacks.');

        return $appUrl . $basePath . '/htmx/mail/oauth2/callback';
    }

    private function assertHttpsUrl(string $url, string $message): void
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (filter_var($url, FILTER_VALIDATE_URL) === false || $scheme !== 'https') {
            throw new WebmailAuthException($message);
        }
    }

    /** @param array<string, mixed> $entry */
    private function storeSessionPkceState(string $state, array $entry): void
    {
        if ($this->session === null) {
            throw new WebmailAuthException('Active user session is required for OAuth 2.0 PKCE.');
        }
        $raw = $this->session->get(self::SESSION_KEY);
        $bucket = is_array($raw) ? $raw : [];
        $now = time();
        foreach ($bucket as $k => $v) {
            if (!is_array($v) || (int) ($v['expires_at'] ?? 0) < $now) {
                unset($bucket[$k]);
            }
        }
        if (count($bucket) >= self::MAX_PENDING_STATES) {
            $bucket = array_slice($bucket, -(self::MAX_PENDING_STATES - 1), null, true);
        }
        $bucket[$state] = $entry;
        $this->session->set(self::SESSION_KEY, $bucket);
    }

    /** @return array<string, mixed>|null */
    private function consumeSessionPkceState(string $state): ?array
    {
        if ($this->session === null) {
            return null;
        }
        $raw = $this->session->get(self::SESSION_KEY);
        $bucket = is_array($raw) ? $raw : [];
        $matched = null;
        foreach ($bucket as $storedKey => $entry) {
            if (is_string($storedKey) && hash_equals($storedKey, $state) && is_array($entry)) {
                unset($bucket[$storedKey]);
                $this->session->set(self::SESSION_KEY, $bucket);
                $matched = $entry;
                break;
            }
        }

        return $matched;
    }

    private function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
