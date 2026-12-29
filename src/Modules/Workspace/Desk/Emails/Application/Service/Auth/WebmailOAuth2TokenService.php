<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Auth;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Security\Encryption\EncryptionException;
use App\Core\Security\Encryption\EncryptionServiceInterface;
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
use Exception;
use PDO;

/**
 * Resolves and refreshes OAuth 2.0 Bearer tokens for `XOAUTH2` IMAP/SMTP/ManageSieve sessions.
 *
 * Reads OAuth provider endpoints strictly from Module `#80 integrations` (zero hardcoded URLs),
 * enforces SSRF protection via `SsrfProtectionClientInterface`, and binds encrypted tokens to
 * `{tierPrefix}:mailbox:{id}` via `MailboxSecretCipher`.
 */
final readonly class WebmailOAuth2TokenService
{
    private const int EXPIRY_SKEW_SECONDS = 60;

    private SecurityIntegrationConfigLoader $integrationLoader;
    private SsrfProtectionClientInterface $httpClient;
    private ?WebmailMailboxAccountRepositoryInterface $accountRepo;

    public function __construct(
        private EncryptionServiceInterface $encryption,
        ?SecurityIntegrationConfigLoader $integrationLoader = null,
        ?SsrfProtectionClientInterface $httpClient = null,
        ?PDO $pdo = null,
        private ?string $tablePrefix = null,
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
     * Resolves an active plaintext OAuth2 Bearer access token for the given mailbox.
     */
    public function resolveAccessToken(UserMailbox $mailbox, ?MailServer $server = null): string
    {
        $prefix = $this->tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $cachedAccess = $this->decryptOptional($mailbox->oauthAccessTokenEncrypted, $prefix, $mailbox->id);
        if ($cachedAccess !== '' && !$this->isTokenExpired($mailbox->oauthTokenExpiresAt)) {
            return $cachedAccess;
        }

        $refreshToken = $this->decryptOptional($mailbox->oauthRefreshTokenEncrypted, $prefix, $mailbox->id);
        if ($refreshToken === '') {
            $fallbackPass = $this->decryptOptional($mailbox->password, $prefix, $mailbox->id);
            if ($cachedAccess !== '' || $fallbackPass !== '') {
                return $cachedAccess !== '' ? $cachedAccess : $fallbackPass;
            }
            throw new WebmailAuthException('OAuth 2.0 refresh token is missing for mailbox #' . $mailbox->id . '.');
        }

        return $this->refreshAccessToken($mailbox, $server, $refreshToken, $prefix);
    }

    private function refreshAccessToken(
        UserMailbox $mailbox,
        ?MailServer $server,
        string $refreshToken,
        string $prefix,
    ): string {
        $integrationId = $mailbox->oauthIntegrationId ?? $server?->oauthIntegrationId;
        $provider = $this->integrationLoader->loadOAuthIntegrationById($integrationId);
        if ($provider === null) {
            throw new WebmailAuthException('Active OAuth 2.0 integration is not configured for mailbox.');
        }

        $formFields = [
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id'     => $provider['client_id'],
        ];
        if ($provider['client_secret'] !== '') {
            $formFields['client_secret'] = $provider['client_secret'];
        }
        if ($provider['scopes'] !== '') {
            $formFields['scope'] = $provider['scopes'];
        }

        $resp = $this->httpClient->post(
            $provider['token_url'],
            [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Accept'       => 'application/json',
            ],
            http_build_query($formFields, '', '&', PHP_QUERY_RFC3986),
            10
        );

        $decoded = $resp['status'] === 200 ? json_decode($resp['body'], true) : null;
        $newAccess = is_array($decoded) ? trim((string) ($decoded['access_token'] ?? '')) : '';
        if ($newAccess === '') {
            throw new WebmailAuthException('OAuth 2.0 token endpoint rejected refresh request.');
        }

        $newRefresh = trim((string) ($decoded['refresh_token'] ?? ''));
        $expiresIn = max(60, (int) ($decoded['expires_in'] ?? 3600));
        $expiresAt = (new DateTimeImmutable())->modify('+' . $expiresIn . ' seconds')->format('Y-m-d H:i:s');
        $effectiveRefresh = $newRefresh !== '' ? $newRefresh : $refreshToken;
        $this->persistRefreshedTokens($mailbox->id, $prefix, $newAccess, $effectiveRefresh, $expiresAt);

        return $newAccess;
    }

    private function persistRefreshedTokens(
        int $mailboxId,
        string $prefix,
        string $accessToken,
        string $refreshToken,
        string $expiresAt,
    ): void {
        if ($this->accountRepo === null || $mailboxId <= 0) {
            return;
        }
        try {
            $encAccess = MailboxSecretCipher::encrypt($this->encryption, $accessToken, $prefix, $mailboxId);
            $encRefresh = MailboxSecretCipher::encrypt($this->encryption, $refreshToken, $prefix, $mailboxId);
            $this->accountRepo->saveOAuthTokens($mailboxId, $encAccess, $encRefresh, $expiresAt);
        } catch (Exception $e) {
            error_log('[WebmailOAuth2TokenService] Failed to persist refreshed OAuth2 token: ' . $e->getMessage());
        }
    }

    private function decryptOptional(?string $cipher, string $prefix, int $mailboxId): string
    {
        if ($cipher === null || trim($cipher) === '') {
            return '';
        }
        try {
            return MailboxSecretCipher::decrypt($this->encryption, $cipher, $prefix, $mailboxId);
        } catch (EncryptionException) {
            return '';
        }
    }

    private function isTokenExpired(?string $expiresAt): bool
    {
        if ($expiresAt === null || trim($expiresAt) === '') {
            return false;
        }
        $ts = strtotime($expiresAt);
        if ($ts === false) {
            return true;
        }

        return ($ts - self::EXPIRY_SKEW_SECONDS) <= time();
    }
}
