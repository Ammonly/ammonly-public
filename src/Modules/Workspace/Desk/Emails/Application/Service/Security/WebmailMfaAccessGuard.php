<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Core\Security\StepUp\ReAuthenticationServiceInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailAuthException;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use Yiisoft\Session\SessionInterface;

/**
 * Single-MFA Session Pass-Through and Step-Up Guard for Webmail Mailboxes.
 *
 * Honors system-wide MFA verification performed during login (`is_mfa_verified = true`)
 * so users are not prompted twice when opening MFA-protected mailboxes, while blocking
 * impersonated sessions and enforcing 5-minute MFA step-up on sensitive mailbox mutations.
 */
final readonly class WebmailMfaAccessGuard
{
    private const array IMPERSONATION_BLOCKED_HTMX_SUFFIXES = [
        '/htmx/mail/login',
        '/htmx/mail/oauth2/authorize',
        '/htmx/mail/oauth2/callback',
        '/htmx/mail/settings/save',
        '/htmx/mail/settings/password',
        '/htmx/mail/settings/sieve-save',
        '/htmx/mail/account/unassign',
    ];

    public function __construct(
        private ?SessionInterface $session = null,
        private ?ReAuthenticationServiceInterface $reAuthService = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    /**
     * Asserts that the active session is not an admin impersonation session.
     *
     * @throws WebmailAuthException
     */
    public function assertNotImpersonated(?SessionInterface $session = null): void
    {
        $activeSession = $session ?? $this->session;
        if ($activeSession !== null && $this->isImpersonatedSession($activeSession)) {
            throw new WebmailAuthException('Webmail security operation is forbidden during user impersonation.');
        }
    }

    /**
     * Checks whether the current session satisfies mailbox MFA unlock (`Single-MFA Pass-Through`).
     */
    public function isMailboxUnlockedForSession(UserMailbox $mailbox, ?SessionInterface $session = null): bool
    {
        if (!$mailbox->requireMfaUnlock) {
            return true;
        }
        $activeSession = $session ?? $this->session;
        if ($activeSession === null || $this->isImpersonatedSession($activeSession)) {
            return false;
        }

        $mfaVerifiedAtLogin = (bool) ($activeSession->get('is_mfa_verified') ?? false);
        $mfaTimestamp = (int) ($activeSession->get(ReAuthenticationService::SESSION_MFA_STEPUP_TIME_KEY) ?? 0);

        return $mfaVerifiedAtLogin || $mfaTimestamp > 0;
    }

    /**
     * Asserts that an MFA-protected mailbox is unlocked in the current session.
     *
     * @throws WebmailAuthException       When accessed from an impersonated session.
     * @throws MfaStepUpRequiredException When MFA verification is required to unlock the mailbox.
     */
    public function assertMailboxUnlocked(
        UserMailbox $mailbox,
        int $userId,
        ?SessionInterface $session = null,
    ): void {
        if (!$mailbox->requireMfaUnlock) {
            return;
        }
        $activeSession = $session ?? $this->session;
        if ($activeSession !== null && $this->isImpersonatedSession($activeSession)) {
            throw new WebmailAuthException('MFA-protected mailbox cannot be accessed during user impersonation.');
        }
        if (!$this->isMailboxUnlockedForSession($mailbox, $activeSession)) {
            throw new MfaStepUpRequiredException($this->hasUserEnrolledMfa($userId), 'webmail', 'view');
        }
    }

    /**
     * Enforces fresh 5-minute MFA step-up for sensitive mailbox security mutations
     * (password change/rotation, S/MIME private key replacement, external Sieve redirect).
     *
     * @throws WebmailAuthException       When attempted during impersonation.
     * @throws MfaStepUpRequiredException When fresh MFA verification or mandatory enrollment is required.
     */
    public function assertSensitiveMutationAllowed(
        int $userId,
        ?UserMailbox $mailbox = null,
        ?PermissionContext $ctx = null,
        ?SessionInterface $session = null,
    ): void {
        $activeSession = $session ?? $this->session;
        if ($activeSession !== null && $this->isImpersonatedSession($activeSession)) {
            throw new WebmailAuthException('Mailbox security settings cannot be modified during impersonation.');
        }
        if ($ctx !== null) {
            $this->permissionGuard?->assertOperationMfaStepUp($ctx, 'webmail', 'edit');
        }

        $userHasMfa = $this->hasUserEnrolledMfa($userId);
        $requiresMfa = $userHasMfa || ($mailbox !== null && $mailbox->requireMfaUnlock);
        if (!$requiresMfa) {
            return;
        }
        if (!$userHasMfa) {
            throw new MfaStepUpRequiredException(false, 'webmail', 'edit');
        }
        if (!$this->hasFreshMfaWindow($activeSession)) {
            throw new MfaStepUpRequiredException(true, 'webmail', 'edit');
        }
    }

    public function hasUserEnrolledMfa(int $userId): bool
    {
        if ($userId <= 0 || $this->reAuthService === null) {
            return false;
        }

        return $this->reAuthService instanceof ReAuthenticationService
            && $this->reAuthService->hasActiveMfaForUser($userId);
    }

    /**
     * Guards an interactive HTTP/HTMX mailbox request, returning `null` when unlocked or a PSR-7 challenge/403.
     */
    public function guardMailboxHttpRequest(
        \Psr\Http\Message\ServerRequestInterface $request,
        int $mailboxId,
        int $userId,
        \App\Modules\Workspace\Desk\Emails\Application\Service\WebmailAuthService $authService,
        \Psr\Http\Message\ResponseFactoryInterface $responseFactory,
        bool $asJson = false,
    ): ?\Psr\Http\Message\ResponseInterface {
        if ($mailboxId <= 0 || $userId <= 0) {
            return null;
        }
        $response = null;
        try {
            $mailbox = $authService->getMailboxForUser($mailboxId, $userId);
            $this->assertMailboxUnlocked($mailbox, $userId);
        } catch (MfaStepUpRequiredException $e) {
            $response = \App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder::buildFromException(
                $responseFactory,
                $e,
                $request
            );
        } catch (\Exception $e) {
            error_log('[WebmailMfaAccessGuard] Mailbox lock denied: ' . $e->getMessage());
            $res = $responseFactory->createResponse(403);
            if ($asJson) {
                $res = $res->withHeader('Content-Type', 'application/json; charset=utf-8');
                $res->getBody()->write((string) json_encode([
                    'success' => false,
                    'error'   => ['code' => 'FORBIDDEN', 'message' => 'Access denied to webmail.'],
                ]));
            }
            $response = $res;
        }

        return $response;
    }

    /**
     * Central HTMX request gate enforcing impersonation blocks and MFA unlock across query/body mailbox IDs.
     */
    public function guardHtmxRequest(
        \Psr\Http\Message\ServerRequestInterface $request,
        int $userId,
        \App\Modules\Workspace\Desk\Emails\Application\Service\WebmailAuthService $authService,
        \Psr\Http\Message\ResponseFactoryInterface $responseFactory,
    ): ?\Psr\Http\Message\ResponseInterface {
        $path = $request->getUri()->getPath();
        if (str_ends_with($path, '/htmx/mail/mfa-unlock')) {
            return null;
        }
        if (
            $this->session !== null
            && $this->isImpersonatedSession($this->session)
            && $this->isImpersonationBlockedPath($path)
        ) {
            return $responseFactory->createResponse(403);
        }

        $denied = null;
        foreach ($this->extractCandidateMailboxIds($request) as $mailboxId) {
            $denied = $this->guardMailboxHttpRequest($request, $mailboxId, $userId, $authService, $responseFactory);
            if ($denied !== null) {
                break;
            }
        }

        return $denied;
    }

    private function isImpersonationBlockedPath(string $path): bool
    {
        foreach (self::IMPERSONATION_BLOCKED_HTMX_SUFFIXES as $suffix) {
            if (str_ends_with($path, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<int> */
    private function extractCandidateMailboxIds(\Psr\Http\Message\ServerRequestInterface $request): array
    {
        $query = $request->getQueryParams();
        $parsed = $request->getParsedBody();
        $body = is_array($parsed) ? $parsed : [];
        $candidates = [
            (int) ($query['mailbox_id'] ?? 0),
            (int) ($query['target_mailbox_id'] ?? 0),
            (int) ($body['mailbox_id'] ?? 0),
            (int) ($body['target_mailbox_id'] ?? 0),
        ];

        return array_values(array_unique(array_filter($candidates, static fn(int $id): bool => $id > 0)));
    }

    private function isImpersonatedSession(SessionInterface $session): bool
    {
        return (string) ($session->get('auth_method') ?? '') === 'impersonation'
            || (int) ($session->get('_impersonator_id') ?? 0) > 0;
    }

    private function hasFreshMfaWindow(?SessionInterface $session): bool
    {
        if ($session === null) {
            return false;
        }
        if ($this->reAuthService instanceof ReAuthenticationService) {
            return $this->reAuthService->hasFreshMfa($session);
        }
        $ts = (int) ($session->get(ReAuthenticationService::SESSION_MFA_STEPUP_TIME_KEY) ?? 0);

        return $ts > 0 && (time() - $ts) <= ReAuthenticationServiceInterface::DEFAULT_MFA_STEPUP_WINDOW;
    }
}
