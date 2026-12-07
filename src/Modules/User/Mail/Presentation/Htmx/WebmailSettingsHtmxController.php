<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Mail\Application\Service\Auth\WebmailOAuth2TokenService;
use App\Modules\Mail\Application\Service\Security\MailboxSecretCipher;
use App\Modules\Mail\Application\Service\Security\SmimeRecipientCertificateStore;
use App\Modules\Mail\Application\Service\Sieve\WebmailSieveScriptBuilder;
use App\Modules\Mail\Application\Service\WebmailAuthService;
use App\Modules\Mail\Application\Service\WebmailCircuitBreakerService;
use App\Modules\Mail\Application\Service\WebmailFolderService;
use App\Modules\Mail\Domain\Exception\WebmailAuthException;
use App\Modules\Mail\Domain\Model\MailServer;
use App\Modules\Mail\Domain\Model\UserMailbox;
use App\Modules\Mail\Domain\Repository\MailRepositoryInterface;
use App\Modules\Mail\Infrastructure\Protocol\Sieve\ManageSieveSocketClient;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/**
 * HTMX Partial Controller for Mailbox Settings, S/MIME, ManageSieve Filters/Vacation, and Login.
 */
final readonly class WebmailSettingsHtmxController
{
    private const string TEMPLATE_ALERT = 'mail/webmail/partials/alert.twig';
    private const string ALERT_CLASS_SMALL = 'py-2 px-3 small';

    private WebmailCircuitBreakerService $circuitBreaker;

    public function __construct(
        private TwigEnvironment $twig,
        private CurrentUser $currentUser,
        private ResponseFactoryInterface $responseFactory,
        private WebmailAuthService $authService,
        private WebmailFolderService $folderService,
        ?WebmailCircuitBreakerService $circuitBreaker = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?MailRepositoryInterface $mailRepo = null,
        private ?EncryptionServiceInterface $encryption = null,
        private ?WebmailOAuth2TokenService $oauthTokenService = null,
    ) {
        $this->circuitBreaker = $circuitBreaker ?? new WebmailCircuitBreakerService();
    }

    /** Handles webmail login / connect form submission. */
    public function loginSubmit(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $body   = (array) $request->getParsedBody();

        $mailboxId = (int) ($body['mailbox_id'] ?? 0);
        $email     = (string) ($body['email'] ?? '');
        $password  = (string) ($body['password'] ?? '');
        $serverId  = (int) ($body['mail_server_id'] ?? 0);
        $remember  = (bool) ($body['remember_credentials'] ?? true);
        $ctx       = $this->resolvePermissionContext($request);

        try {
            if ($mailboxId > 0) {
                $this->authService->reauthenticateMailbox($mailboxId, $userId, $password, $remember);
                $targetId = $mailboxId;
            } else {
                $mailbox = $this->authService->connectAndLinkMailbox(
                    $userId, $email, $password, $serverId, $remember, $ctx
                );
                $targetId = $mailbox->id;
            }
            $this->circuitBreaker->recordSuccess($targetId);
            $basePath = '';
            $rx = '#^/(' . implode('|', TierRegistry::names()) . ')(?=/|$)#';
            if (preg_match($rx, $request->getUri()->getPath(), $m) === 1) {
                $basePath = '/' . $m[1];
            } elseif ((string) getenv('APP_TIER') !== '') {
                $basePath = (new TierPrefixResolver())->resolveTier()->baseUri();
            }
            $response = $this->responseFactory->createResponse(200)
                ->withHeader('HX-Redirect', $basePath . '/mail?mailbox_id=' . $targetId);
        } catch (WebmailAuthException $e) {
            error_log('[WebmailSettingsHtmxController] loginSubmit denied: ' . $e->getMessage());
            $response = $this->renderAlert('danger', 'Access denied to mailbox or mail server.', 403);
        } catch (Exception $e) {
            error_log('[WebmailSettingsHtmxController] loginSubmit failed: ' . $e->getMessage());
            $response = $this->renderAlert('danger', 'Failed to authenticate mailbox credentials.', 400);
        }

        return $response;
    }

    /** Renders mailbox settings modal with folder mappings, signature, S/MIME, and ManageSieve. */
    public function settingsModal(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $this->unlockSession();
        $params = $request->getQueryParams();
        $mailboxId = (int) ($params['mailbox_id'] ?? 0);
        $rawTab = strtolower(trim((string) ($params['tab'] ?? 'identity')));
        $allowedTabs = ['identity', 'folders', 'signature', 'preferences', 'smime', 'sieve'];
        $activeTab = in_array($rawTab, $allowedTabs, true) ? $rawTab : 'identity';

        $mailboxes = $this->authService->getUserMailboxes($userId);
        $targetMailbox = array_find($mailboxes, static fn($mbox): bool => $mbox->id === $mailboxId);
        if ($targetMailbox === null) {
            return $this->renderAlert('danger', 'Mailbox not found.', 404, 'm-3');
        }

        $folders = $this->folderService->getMailboxFolders($mailboxId, $userId, true);
        $server = $this->mailRepo?->findMailServerById($targetMailbox->mailServerId);
        $sieveState = $this->loadManageSieveState($targetMailbox, $server);
        $oauthAvailable = $targetMailbox->isOAuth2()
            || $targetMailbox->oauthIntegrationId !== null
            || ($server !== null && $server->oauthIntegrationId !== null);

        return $this->htmlResponse($this->twig->render('mail/webmail/partials/settings_modal.twig', [
            'mailbox'                  => $targetMailbox,
            'folders'                  => $folders,
            'active_tab'               => $activeTab,
            'oauth_available'          => $oauthAvailable,
            'sieve_enabled'            => $server !== null && $server->sieveEnabled,
            'sieve_rules'              => $sieveState['rules'],
            'sieve_vacation'           => $sieveState['vacation'],
            'sieve_has_foreign_active' => $sieveState['has_foreign_active'],
        ]));
    }

    /** Handles mailbox settings (identity, folders, signature, S/MIME, notifications) submission. */
    public function saveSettings(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $this->unlockSession();
        $body = (array) $request->getParsedBody();
        $mailboxId = (int) ($body['mailbox_id'] ?? 0);
        $ctx = $this->resolvePermissionContext($request);

        try {
            $success = $this->authService->updateMailboxSettings($mailboxId, $userId, $body, $ctx);
            $recipientPem = trim((string) ($body['smime_recipient_cert_pem'] ?? ''));
            if ($success && $recipientPem !== '') {
                $rcptEmail = trim((string) ($body['smime_recipient_email'] ?? ''));
                (new SmimeRecipientCertificateStore())->storeCertificate(
                    $userId,
                    $recipientPem,
                    $rcptEmail !== '' ? $rcptEmail : null
                );
            }
            $cleanSig = HtmlSanitizerService::sanitizeOutgoingEmail((string) ($body['signature_html'] ?? ''));
            $triggerJson = json_encode([
                'mailFoldersChanged' => true,
                'mailSettingsSaved'  => [
                    'mailbox_id'     => $mailboxId,
                    'signature_html' => $cleanSig,
                ],
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $response = $success
                ? $this->renderAlert('success', 'Mailbox settings saved successfully!', 200, self::ALERT_CLASS_SMALL)
                    ->withHeader('HX-Trigger', $triggerJson)
                : $this->renderAlert('danger', 'Failed to save mailbox settings.', 400, self::ALERT_CLASS_SMALL);
        } catch (WebmailAuthException $e) {
            error_log('[WebmailSettingsHtmxController] saveSettings denied: ' . $e->getMessage());
            $response = $this->renderAlert(
                'danger',
                'Access denied to update shared mailbox settings.',
                403,
                self::ALERT_CLASS_SMALL
            );
        } catch (Exception $e) {
            error_log('[WebmailSettingsHtmxController] saveSettings failed: ' . $e->getMessage());
            $response = $this->renderAlert('danger', 'Failed to save mailbox settings.', 400, self::ALERT_CLASS_SMALL);
        }

        return $response;
    }

    /** Compiles and uploads ManageSieve filter rules & Vacation auto-reply over TCP 4190. */
    public function saveSieveSettings(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $body = (array) $request->getParsedBody();
        $mailboxId = (int) ($body['mailbox_id'] ?? 0);

        $mailboxes = $this->authService->getUserMailboxes($userId);
        $mailbox = array_find($mailboxes, static fn($m): bool => $m->id === $mailboxId);
        if ($mailbox === null || ($mailbox->owner !== $userId)) {
            return $this->renderAlert('danger', 'Access denied to ManageSieve filters.', 403, self::ALERT_CLASS_SMALL);
        }

        $server = $this->mailRepo?->findMailServerById($mailbox->mailServerId);
        if ($server === null || !$server->sieveEnabled) {
            return $this->renderAlert(
                'warning',
                'ManageSieve is not enabled on this mail server.',
                400,
                self::ALERT_CLASS_SMALL
            );
        }

        try {
            $builder = new WebmailSieveScriptBuilder();
            $rules = $this->extractPostedSieveRules($body);
            $vacation = [
                'enabled' => !empty($body['vacation_enabled']),
                'days'    => (int) ($body['vacation_days'] ?? 7),
                'subject' => (string) ($body['vacation_subject'] ?? ''),
                'body'    => (string) ($body['vacation_body'] ?? ''),
            ];
            $script = $builder->buildScript($rules, $vacation, $mailbox->email);
            $client = $this->openAuthenticatedSieveClient($mailbox, $server);
            try {
                if (empty($body['force_overwrite_sieve']) && $this->hasForeignActiveSieveScript($client, $builder)) {
                    $msg = 'An external Sieve script is active on this server. Confirm overwrite to proceed.';
                    $response = $this->renderAlert('warning', $msg, 409, self::ALERT_CLASS_SMALL);
                } else {
                    $hasActiveContent = $rules !== [] || !empty($vacation['enabled']);
                    $client->putAndActivateScript(WebmailSieveScriptBuilder::SCRIPT_NAME, $script, $hasActiveContent);
                    $msg = 'ManageSieve filters and vacation auto-reply synchronized.';
                    $response = $this->renderAlert('success', $msg, 200, self::ALERT_CLASS_SMALL);
                }
            } finally {
                $client->disconnect();
            }
        } catch (Exception $e) {
            error_log('[WebmailSettingsHtmxController] saveSieveSettings failed: ' . $e->getMessage());
            $msg = 'Failed to synchronize ManageSieve script with server.';
            $response = $this->renderAlert('danger', $msg, 400, self::ALERT_CLASS_SMALL);
        }

        return $response;
    }

    /** @return array{rules: list<array<string, mixed>>, vacation: array<string, mixed>, has_foreign_active: bool} */
    private function loadManageSieveState(UserMailbox $mailbox, ?MailServer $server): array
    {
        $builder = new WebmailSieveScriptBuilder();
        $empty = $builder->parseScript('') + ['has_foreign_active' => false];
        if ($server === null || !$server->sieveEnabled || $this->encryption === null) {
            return $empty;
        }
        try {
            $client = $this->openAuthenticatedSieveClient($mailbox, $server);
            try {
                $foreign = $this->hasForeignActiveSieveScript($client, $builder);
                $raw = $client->getScript(WebmailSieveScriptBuilder::SCRIPT_NAME);
                return $builder->parseScript($raw) + ['has_foreign_active' => $foreign];
            } finally {
                $client->disconnect();
            }
        } catch (Exception) {
            return $empty;
        }
    }

    private function hasForeignActiveSieveScript(
        ManageSieveSocketClient $client,
        WebmailSieveScriptBuilder $builder,
    ): bool {
        $foreign = false;
        try {
            $active = $client->listScripts()['active'];
            if ($active !== null && $active !== '') {
                $foreign = $active !== WebmailSieveScriptBuilder::SCRIPT_NAME
                    || !$builder->isAmmonlyManagedScript($client->getScript($active));
            }
        } catch (Exception $e) {
            error_log('[WebmailSettingsHtmxController] LISTSCRIPTS probe notice: ' . $e->getMessage());
        }

        return $foreign;
    }

    private function openAuthenticatedSieveClient(UserMailbox $mailbox, MailServer $server): ManageSieveSocketClient
    {
        if ($this->encryption === null) {
            throw new WebmailAuthException('Encryption service unavailable for ManageSieve.');
        }
        $host = $server->sieveHost ?? $server->imapHost;
        $enc = $this->resolveSieveEncryption($server);
        $client = new ManageSieveSocketClient();
        $client->connect($host, $server->sievePort, $enc, $server->allowSelfSigned, $server->requireTls);

        if ($mailbox->isOAuth2()) {
            $tokenSvc = $this->oauthTokenService ?? new WebmailOAuth2TokenService($this->encryption);
            $client->authenticateOAuth2($mailbox->username, $tokenSvc->resolveAccessToken($mailbox, $server));
        } else {
            $prefix = (new TierPrefixResolver())->resolvePrefix();
            $pass = MailboxSecretCipher::decrypt($this->encryption, $mailbox->password, $prefix, $mailbox->id);
            $client->authenticatePlain($mailbox->username, $pass);
        }

        return $client;
    }

    private function resolveSieveEncryption(MailServer $server): string
    {
        $sieveEnc = strtolower(trim($server->sieveEncryption));
        if (in_array($sieveEnc, ['ssl', 'starttls', 'tls', 'none'], true)) {
            return $sieveEnc;
        }

        return strtolower($server->imapEncryption) === 'none' ? 'none' : 'starttls';
    }

    /**
     * @param array<string, mixed> $body
     * @return list<array<string, mixed>>
     */
    private function extractPostedSieveRules(array $body): array
    {
        $headers = (array) ($body['rule_header'] ?? []);
        $operators = (array) ($body['rule_operator'] ?? []);
        $values = (array) ($body['rule_value'] ?? []);
        $actions = (array) ($body['rule_action'] ?? []);
        $targets = (array) ($body['rule_target'] ?? []);
        $names = (array) ($body['rule_name'] ?? []);
        $rules = [];
        foreach ($values as $idx => $val) {
            if (trim((string) $val) === '') {
                continue;
            }
            $rules[] = [
                'name'     => (string) ($names[$idx] ?? ('Rule #' . ($idx + 1))),
                'header'   => (string) ($headers[$idx] ?? 'Subject'),
                'operator' => (string) ($operators[$idx] ?? 'contains'),
                'value'    => (string) $val,
                'action'   => (string) ($actions[$idx] ?? 'fileinto'),
                'target'   => (string) ($targets[$idx] ?? ''),
                'enabled'  => true,
            ];
        }

        return $rules;
    }

    private function resolvePermissionContext(ServerRequestInterface $request): ?PermissionContext
    {
        $attr = $request->getAttribute('permission_context') ?? $request->getAttribute(PermissionContext::class);
        if ($attr instanceof PermissionContext) {
            return $attr;
        }

        return $this->contextFactory?->createFromRequest($request);
    }

    private function renderAlert(
        string $type,
        string $message,
        int $status = 200,
        ?string $class = null
    ): ResponseInterface {
        $vars = ['type' => $type, 'message' => $message];
        if ($class !== null) {
            $vars['class'] = $class;
        }

        return $this->htmlResponse($this->twig->render(self::TEMPLATE_ALERT, $vars), $status);
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write($html);
        return $response;
    }

    private function unlockSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }
}
