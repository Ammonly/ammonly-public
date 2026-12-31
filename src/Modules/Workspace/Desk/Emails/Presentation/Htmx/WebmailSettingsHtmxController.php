<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Http\HtmxTriggerResponder;

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailOAuth2TokenService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Auth\WebmailPasswordChangeService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\WebmailMfaAccessGuard;
use App\Modules\Workspace\Desk\Emails\Application\Service\Sieve\WebmailManageSieveSynchronizer;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailAuthService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailCircuitBreakerService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailFolderService;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailAuthException;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/**
 * HTMX Partial Controller for Mailbox Settings, S/MIME, ManageSieve Filters, Out-of-Office Vacation, and Login.
 */
final readonly class WebmailSettingsHtmxController
{
    private const string TEMPLATE_ALERT = 'mail/webmail/partials/alert.twig';
    private const string ALERT_CLASS_SMALL = 'py-2 px-3 small';
    private const array ALLOWED_TABS = [
        'identity',
        'folders',
        'signature',
        'preferences',
        'password',
        'smime',
        'filters',
        'vacation',
    ];

    private WebmailCircuitBreakerService $circuitBreaker;
    private WebmailManageSieveSynchronizer $sieveSynchronizer;

    public function __construct(
        private TwigEnvironment $twig,
        private CurrentUser $currentUser,
        private ResponseFactoryInterface $responseFactory,
        private WebmailAuthService $authService,
        private WebmailFolderService $folderService,
        ?WebmailCircuitBreakerService $circuitBreaker = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?EncryptionServiceInterface $encryption = null,
        private ?WebmailOAuth2TokenService $oauthTokenService = null,
        ?WebmailManageSieveSynchronizer $sieveSynchronizer = null,
        private ?WebmailPasswordChangeService $passwordService = null,
        private ?WebmailMfaAccessGuard $mfaAccessGuard = null,
    ) {
        $this->circuitBreaker = $circuitBreaker ?? new WebmailCircuitBreakerService();
        $this->sieveSynchronizer = $sieveSynchronizer
            ?? new WebmailManageSieveSynchronizer($this->encryption, $this->oauthTokenService);
    }

    /** Handles webmail login / connect form submission. */
    public function loginSubmit(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $body   = RequestValidationService::extractBody($request);

        $mailboxId = (int) ($body['mailbox_id'] ?? 0);
        $email     = (string) ($body['email'] ?? '');
        $password  = (string) ($body['password'] ?? '');
        $serverId  = (int) ($body['mail_server_id'] ?? 0);
        $remember  = (bool) ($body['remember_credentials'] ?? true);
        $ctx       = $this->resolvePermissionContext($request);

        try {
            $this->mfaAccessGuard?->assertNotImpersonated();
            if ($mailboxId > 0) {
                $this->authService->reauthenticateMailbox($mailboxId, $userId, $password, $remember);
                $targetId = $mailboxId;
            } else {
                $mailbox = $this->authService->connectAndLinkMailbox(
                    $userId,
                    $email,
                    $password,
                    $serverId,
                    $remember,
                    $ctx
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
        } catch (MfaStepUpRequiredException $e) {
            return MfaStepUpResponseBuilder::buildFromException($this->responseFactory, $e, $request);
        } catch (WebmailAuthException $e) {
            error_log('[WebmailSettingsHtmxController] loginSubmit denied: ' . $e->getMessage());
            $response = $this->renderAlert('danger', 'Access denied to mailbox or mail server.', 403);
        } catch (Exception $e) {
            error_log('[WebmailSettingsHtmxController] loginSubmit failed: ' . $e->getMessage());
            $response = $this->renderAlert('danger', 'Failed to authenticate mailbox credentials.', 400);
        }

        return $response;
    }

    /** Renders mailbox settings modal with folder mappings, signature, S/MIME, Filters, and Auto-Reply tabs. */
    public function settingsModal(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $this->unlockSession();
        $params = $request->getQueryParams();
        $mailboxId = (int) ($params['mailbox_id'] ?? 0);
        $rawTab = strtolower(trim((string) ($params['tab'] ?? 'identity')));
        $mappedTab = $rawTab === 'sieve' ? 'filters' : $rawTab;
        $activeTab = in_array($mappedTab, self::ALLOWED_TABS, true) ? $mappedTab : 'identity';

        $mailboxes = $this->authService->getUserMailboxes($userId);
        $targetMailbox = array_find($mailboxes, static fn($mbox): bool => $mbox->id === $mailboxId);
        if ($targetMailbox === null) {
            return $this->renderAlert('danger', 'Mailbox not found.', 404, 'm-3');
        }

        $folders = $this->folderService->getMailboxFolders($mailboxId, $userId, true);
        $server = $this->authService->findMailServerById($targetMailbox->mailServerId);
        $sieveEnabled = $server !== null && $server->sieveEnabled;
        if (in_array($activeTab, ['filters', 'vacation'], true) && !$sieveEnabled) {
            $activeTab = 'identity';
        }
        $sieveState = $this->sieveSynchronizer->loadState($targetMailbox, $server);
        $oauthAvailable = $targetMailbox->isOAuth2()
            || $targetMailbox->oauthIntegrationId !== null
            || ($server !== null && $server->oauthIntegrationId !== null);
        $remotePwdAvailable = !$targetMailbox->isOAuth2()
            && $targetMailbox->owner === $userId
            && $server !== null
            && $server->passwordChangeEnabled;
        $activePasswordTask = $this->passwordService?->findActiveQueueTaskForMailbox($mailboxId, $userId);

        return $this->htmlResponse($this->twig->render('mail/webmail/partials/settings_modal.twig', [
            'mailbox'                          => $targetMailbox,
            'folders'                          => $folders,
            'active_tab'                       => $activeTab,
            'oauth_available'                  => $oauthAvailable,
            'is_mailbox_owner'                 => $targetMailbox->owner === $userId,
            'remote_password_change_available' => $remotePwdAvailable,
            'active_password_task'             => $activePasswordTask,
            'user_has_mfa'                     => $this->mfaAccessGuard?->hasUserEnrolledMfa($userId) ?? false,
            'sieve_enabled'                    => $sieveEnabled,
            'sieve_rules'                      => $sieveState['rules'],
            'sieve_vacation'                   => $sieveState['vacation'],
            'sieve_has_foreign_active'         => $sieveState['has_foreign_active'],
        ]));
    }

    /** Handles mailbox settings (identity, folders, signature, S/MIME, notifications, and optional Sieve sync). */
    public function saveSettings(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $this->unlockSession();
        $body = RequestValidationService::extractBody($request);
        $mailboxId = (int) ($body['mailbox_id'] ?? 0);
        $ctx = $this->resolvePermissionContext($request);

        try {
            $this->mfaAccessGuard?->assertNotImpersonated();
            if ($this->mfaAccessGuard !== null && $this->hasSensitivePayloadKeys($body)) {
                $targetMailbox = array_find(
                    $this->authService->getUserMailboxes($userId),
                    static fn($m): bool => $m->id === $mailboxId
                );
                if ($this->isSensitiveSettingsPayload($body, $targetMailbox)) {
                    $this->mfaAccessGuard->assertSensitiveMutationAllowed($userId, $targetMailbox, $ctx);
                }
            }
            $success = $this->authService->updateMailboxSettings($mailboxId, $userId, $body, $ctx);
            $sieveError = $success ? $this->trySyncSieveDuringMainSave($mailboxId, $userId, $body) : null;
            if ($sieveError !== null) {
                return $sieveError;
            }
            $cleanSig = HtmlSanitizerService::sanitizeOutgoingEmail((string) ($body['signature_html'] ?? ''));
            $response = $success
                ? HtmxTriggerResponder::withTriggers(
                    $this->renderAlert('success', 'Mailbox settings saved successfully!', 200, self::ALERT_CLASS_SMALL),
                    [
                        'mailFoldersChanged' => true,
                        'mailSettingsSaved'  => [
                            'mailbox_id'     => $mailboxId,
                            'signature_html' => $cleanSig,
                        ],
                    ]
                )
                : $this->renderAlert('danger', 'Failed to save mailbox settings.', 400, self::ALERT_CLASS_SMALL);
        } catch (MfaStepUpRequiredException $e) {
            return MfaStepUpResponseBuilder::buildFromException($this->responseFactory, $e, $request);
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
        $body = RequestValidationService::extractBody($request);
        $mailboxId = (int) ($body['mailbox_id'] ?? 0);

        $mailboxes = $this->authService->getUserMailboxes($userId);
        $mailbox = array_find($mailboxes, static fn($m): bool => $m->id === $mailboxId);
        if ($mailbox === null || $mailbox->owner !== $userId) {
            return $this->renderAlert('danger', 'Access denied to ManageSieve filters.', 403, self::ALERT_CLASS_SMALL);
        }

        $server = $this->authService->findMailServerById($mailbox->mailServerId);
        if ($server === null || !$server->sieveEnabled) {
            return $this->renderAlert(
                'warning',
                'ManageSieve is not enabled on this mail server.',
                400,
                self::ALERT_CLASS_SMALL
            );
        }

        try {
            $this->mfaAccessGuard?->assertNotImpersonated();
            if ($mailbox->requireMfaUnlock || $this->containsSieveRedirect($body)) {
                $this->mfaAccessGuard?->assertSensitiveMutationAllowed(
                    $userId,
                    $mailbox,
                    $this->resolvePermissionContext($request)
                );
            }
            $res = $this->sieveSynchronizer->synchronize($mailbox, $server, $body);
            $response = $this->renderAlert($res['type'], $res['message'], $res['status'], self::ALERT_CLASS_SMALL);
        } catch (MfaStepUpRequiredException $e) {
            $response = MfaStepUpResponseBuilder::buildFromException($this->responseFactory, $e, $request);
        } catch (WebmailAuthException $e) {
            error_log('[WebmailSettingsHtmxController] saveSieveSettings denied: ' . $e->getMessage());
            $response = $this->renderAlert(
                'danger',
                'Access denied to ManageSieve filters.',
                403,
                self::ALERT_CLASS_SMALL
            );
        } catch (Exception $e) {
            error_log('[WebmailSettingsHtmxController] saveSieveSettings failed: ' . $e->getMessage());
            $msg = 'Failed to synchronize ManageSieve script with server.';
            $response = $this->renderAlert('danger', $msg, 400, self::ALERT_CLASS_SMALL);
        }

        return $response;
    }

    /** @param array<string, mixed> $body */
    private function trySyncSieveDuringMainSave(int $mailboxId, int $userId, array $body): ?ResponseInterface
    {
        if (empty($body['sieve_form_present'])) {
            return null;
        }
        $mailboxes = $this->authService->getUserMailboxes($userId);
        $mailbox = array_find($mailboxes, static fn($m): bool => $m->id === $mailboxId);
        $server = ($mailbox !== null && $mailbox->owner === $userId)
            ? $this->authService->findMailServerById($mailbox->mailServerId)
            : null;
        if ($mailbox === null || $server === null || !$server->sieveEnabled) {
            return null;
        }
        $res = $this->sieveSynchronizer->synchronize($mailbox, $server, $body, true);

        return $res['ok']
            ? null
            : $this->renderAlert($res['type'], $res['message'], $res['status'], self::ALERT_CLASS_SMALL);
    }

    private function resolvePermissionContext(ServerRequestInterface $request): ?PermissionContext
    {
        $attr = $request->getAttribute('permission_context') ?? $request->getAttribute(PermissionContext::class);
        if ($attr instanceof PermissionContext) {
            return $attr;
        }

        return $this->contextFactory?->createFromRequest($request);
    }

    /** @param array<string, mixed> $body */
    private function hasSensitivePayloadKeys(array $body): bool
    {
        return array_key_exists('require_mfa_unlock_present', $body)
            || trim((string) ($body['smime_private_key'] ?? '')) !== ''
            || !empty($body['sieve_form_present'])
            || $this->containsSieveRedirect($body);
    }

    /** @param array<string, mixed> $body */
    private function isSensitiveSettingsPayload(
        array $body,
        ?\App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox $targetMailbox
    ): bool {
        $mutatesMfaFlag = array_key_exists('require_mfa_unlock_present', $body)
            && ($targetMailbox === null || !empty($body['require_mfa_unlock']) !== $targetMailbox->requireMfaUnlock);

        return trim((string) ($body['smime_private_key'] ?? '')) !== ''
            || $mutatesMfaFlag
            || !empty($body['sieve_form_present'])
            || $this->containsSieveRedirect($body);
    }

    /** @param array<string, mixed> $body */
    private function containsSieveRedirect(array $body): bool
    {
        $actions = $body['rule_action'] ?? [];
        if (!is_array($actions)) {
            return false;
        }
        foreach ($actions as $act) {
            if (strtolower(trim((string) $act)) === 'redirect') {
                return true;
            }
        }

        return false;
    }

    private function renderAlert(
        string $type,
        string $message,
        int $status = 200,
        ?string $class = null,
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
