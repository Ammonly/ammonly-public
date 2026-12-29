<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Application\Service\SecurityAuditLoggerInterface;
use App\Core\Audit\Domain\Model\SecurityEventSeverity;
use App\Core\Audit\Domain\Model\SecurityEventType;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Security\Csrf\YiiSessionCsrfTokenManager;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Core\Session\Domain\Model\SessionAuthMethod;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Users\Application\Identity\UserIdentity;
use App\Modules\Workspace\Start\Users\Domain\Model\AuthAttemptLog;
use App\Modules\Workspace\Start\Users\Domain\Model\AuthFailureReason;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Handles session switching, 4-tier boundary guards, step-up freshness wiping, and identity restoration.
 *
 * @package App\Modules\Workspace\Start\Users\Application\Service
 */
final readonly class ImpersonationSessionManager
{
    public const string SESSION_IMPERSONATOR = 'impersonator_user';
    public const string SESSION_IMPERSONATOR_ID = 'impersonator_user_id';
    public const string SESSION_USER_USER = 'impersonated_user_user';
    public const string SESSION_STARTED_AT = 'impersonation_started_at';
    public const string SESSION_USER = 'user';
    public const string SESSION_USER_ID = 'user_id';
    private const string CONTENT_TYPE_PLAIN = 'text/plain; charset=utf-8';
    private const string ROUTE_LOGIN = '/login';

    public function __construct(
        private SessionInterface                 $session,
        private CurrentUser                      $currentUser,
        private UserImpersonationService         $impersonationService,
        private ResponseFactoryInterface         $responseFactory,
        private ?InstanceContextManagerInterface $instanceContextManager = null,
        private ?SecurityAuditLoggerInterface    $securityAuditLogger = null,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function resolveCurrentSessionUser(): ?array
    {
        if ($this->session->has(self::SESSION_USER)) {
            $user = $this->session->get(self::SESSION_USER);
            if (is_array($user)) {
                return $user;
            }
        }

        return null;
    }

    /** @param array<string, mixed>|null $currentUserSession */
    public function validateImpersonationPreconditions(
        ?array $currentUserSession, int $id, string $targetContext, ServerRequestInterface $request,
    ): ?ResponseInterface {
        $initialCheck = $this->checkSessionAndImpersonating($currentUserSession);
        if ($initialCheck !== null) {
            return $initialCheck;
        }
        $actorUserId = (int) ($currentUserSession['id'] ?? 0);
        $actorTier = $this->resolveActorTier($currentUserSession);
        $targetTier = $this->resolveTargetTier($targetContext);
        $boundaryCheck = $this->checkCrossBoundaryViolation(
            $actorTier, $targetTier, $targetContext, $actorUserId, $id, $request
        );

        return $boundaryCheck ?? $this->checkPrivilegesAndAudit($actorUserId, $id, $targetContext, $request);
    }

    /** @param array<string, mixed> $currentUserSession */
    public function switchSessionIdentity(
        array $currentUserSession, object $targetUser, string $targetContext, ServerRequestInterface $request,
    ): void {
        $this->regenerateSessionIdSafely();
        $this->session->set(YiiSessionCsrfTokenManager::SESSION_CSRF_KEY, bin2hex(random_bytes(32)));
        $this->session->remove(ReAuthenticationService::SESSION_AUTH_TIME_KEY);
        $this->session->remove(ReAuthenticationService::SESSION_MFA_STEPUP_TIME_KEY);
        $this->session->set('is_mfa_verified', false);

        $actorUserId = (int) ($currentUserSession['id'] ?? 0);
        $this->session->set(self::SESSION_IMPERSONATOR, $this->buildImpersonatorSnapshot($currentUserSession));
        $this->session->set(self::SESSION_IMPERSONATOR_ID, $actorUserId);
        $this->session->set(self::SESSION_STARTED_AT, time());

        $targetTier = $this->resolveTargetTier($targetContext) ?? AppTier::from('panel');
        $targetSessionData = $this->buildTargetSessionData($targetUser, $targetTier);
        if ($targetTier->hasCapability('impersonation_target')) {
            $this->session->set(self::SESSION_USER_USER, $targetSessionData);
            if ($this->instanceContextManager !== null && !$this->instanceContextManager->isRemote()) {
                $this->instanceContextManager->switchToInstance(1);
            }
        }

        $this->session->set(self::SESSION_USER, $targetSessionData);
        $this->session->set(self::SESSION_USER_ID, $targetUser->getId());
        $this->session->set('app_locale', $targetUser->getLocale());
        $this->session->set('last_activity', time());
        $this->session->set('auth_method', SessionAuthMethod::Impersonation->value);
        $targetHash = method_exists($targetUser, 'getPasswordHash') ? (string) $targetUser->getPasswordHash() : '';
        $this->syncPasswordFingerprint($targetHash !== '' ? hash('sha256', $targetHash) : '');
        $this->currentUser->login(new UserIdentity($targetUser->getId(), $targetUser->getLocale()));
        $this->recordImpersonationAuthEvent(
            $targetTier, (int) $targetUser->getId(), (string) $targetUser->getUsername(),
            'impersonation_start', $request
        );

        $this->securityAuditLogger?->log(
            SecurityEventType::USER_IMPERSONATION_START,
            SecurityEventSeverity::HIGH,
            "User ID {$actorUserId} started impersonating user ID {$targetUser->getId()}"
                . " ({$targetUser->getUsername()})",
            [
                'actor_user_id' => $actorUserId, 'target_user_id' => $targetUser->getId(),
                'target_user' => $targetUser->getUsername(), 'context' => $targetTier->value,
            ],
            $request,
            $actorUserId
        );
    }

    /** Reverts active impersonation session back to the primary impersonator identity. */
    public function revertSession(ServerRequestInterface $request): bool
    {
        if (!$this->session->has(self::SESSION_IMPERSONATOR)) {
            return false;
        }
        $impersonator = $this->session->get(self::SESSION_IMPERSONATOR);
        $actorUserId = self::restoreActorSessionState($this->session, $impersonator);
        if ($actorUserId <= 0) {
            return true;
        }
        $impArr = is_array($impersonator) ? $impersonator : [];
        $this->currentUser->login(new UserIdentity($actorUserId, (string) ($impArr['locale'] ?? 'en')));
        $rawImpTier = (string) ($impArr['user_tier'] ?? $impArr['auth_tier_name'] ?? '');
        $fallbackTier = (bool) ($impArr['is_user_user'] ?? false)
            ? AppTier::from('workspace')
            : (new TierPrefixResolver())->resolveTier($request->getUri()->getPath());
        $impTier = AppTier::tryFromProfile($rawImpTier)
            ?? AppTier::tryFromTierId((int) ($impArr['auth_tier_id'] ?? 0))
            ?? $fallbackTier;
        $this->recordImpersonationAuthEvent(
            $impTier, $actorUserId, (string) ($impArr['username'] ?? ''), 'impersonation_stop', $request
        );
        $this->securityAuditLogger?->log(
            SecurityEventType::USER_IMPERSONATION_STOP, SecurityEventSeverity::LOW,
            "User ID {$actorUserId} reverted impersonation back to primary identity",
            ['actor_user_id' => $actorUserId], $request, $actorUserId
        );

        return true;
    }

    /** Regenerates ID, rotates CSRF, wipes step-up keys, restores actor identity; returns actor ID or 0. */
    public static function restoreActorSessionState(SessionInterface $session, mixed $impersonator): int
    {
        $session->remove(ReAuthenticationService::SESSION_AUTH_TIME_KEY);
        $session->remove(ReAuthenticationService::SESSION_MFA_STEPUP_TIME_KEY);
        $isValid = is_array($impersonator)
            && !empty($impersonator['id']) && is_numeric($impersonator['id']) && (int) $impersonator['id'] > 0;
        $actorUserId = 0;
        if ($isValid) {
            $actorUserId = (int) $impersonator['id'];
            self::regenerateIdSafely($session);
            $session->set(YiiSessionCsrfTokenManager::SESSION_CSRF_KEY, bin2hex(random_bytes(32)));
            $session->set(self::SESSION_USER, $impersonator);
            $session->set(self::SESSION_USER_ID, $actorUserId);
            $session->set('app_locale', (string) ($impersonator['locale'] ?? 'en'));
            $session->set('last_activity', time());
            $restored = SessionAuthMethod::tryFrom((string) ($impersonator['auth_method'] ?? ''))
                ?? SessionAuthMethod::PasswordLogin;
            $session->set('auth_method', $restored->value);
        }
        $fp = is_array($impersonator) && is_string($impersonator['password_fingerprint'] ?? null)
            ? $impersonator['password_fingerprint'] : '';
        $fp !== '' ? $session->set('password_fingerprint', $fp) : $session->remove('password_fingerprint');
        foreach ([self::SESSION_IMPERSONATOR, self::SESSION_IMPERSONATOR_ID,
            self::SESSION_USER_USER, self::SESSION_STARTED_AT] as $k) {
            $session->remove($k);
        }

        return $actorUserId;
    }

    private function regenerateSessionIdSafely(): void
    {
        self::regenerateIdSafely($this->session);
    }

    private static function regenerateIdSafely(SessionInterface $session): void
    {
        try {
            $session->regenerateId();
            return;
        } catch (\Exception $e) {
            error_log('[ImpersonationSessionManager] SessionInterface::regenerateId failed: ' . $e->getMessage());
        }
        // @codeCoverageIgnoreStart
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent() && !session_regenerate_id(true)) {
            error_log('[ImpersonationSessionManager] Native session_regenerate_id(true) returned false.');
        }
        // @codeCoverageIgnoreEnd
    }

    /** @param array<string, mixed> $currentUserSession */
    private function resolveActorTier(array $currentUserSession): AppTier
    {
        $rawTier = $currentUserSession['user_tier']
            ?? $currentUserSession['auth_tier_name']
            ?? $this->session->get('auth_tier_name');
        $parsed = (is_string($rawTier) && $rawTier !== '') ? AppTier::tryFromProfile($rawTier) : null;
        if ($parsed !== null) {
            return $parsed;
        }
        $tierId = $this->session->get('auth_tier_id');
        $byId = is_numeric($tierId) ? AppTier::tryFromTierId((int) $tierId) : null;

        return $byId ?? ((bool) ($currentUserSession['is_user_user'] ?? false)
            ? AppTier::from('workspace')
            : AppTier::from('panel'));
    }

    private function resolveTargetTier(string $targetContext): ?AppTier
    {
        $clean = strtolower(trim($targetContext));
        if ($clean === '' || $clean === 'local') {
            return AppTier::from('panel');
        }

        return AppTier::tryFromProfile($clean);
    }

    /**
     * @param array<string, mixed> $currentUserSession
     * @return array<string, mixed>
     */
    private function buildImpersonatorSnapshot(array $currentUserSession): array
    {
        $existingFp = $this->session->has('password_fingerprint') ? $this->session->get('password_fingerprint') : null;
        if (is_string($existingFp) && $existingFp !== '') {
            $currentUserSession['password_fingerprint'] = $existingFp;
        }
        $existingMethod = $this->session->has('auth_method') ? $this->session->get('auth_method') : null;
        if (is_string($existingMethod) && $existingMethod !== '') {
            $currentUserSession['auth_method'] = $existingMethod;
        }

        return $currentUserSession;
    }

    private function recordImpersonationAuthEvent(
        AppTier $tier, int $userId, string $username, string $eventType, ServerRequestInterface $request
    ): void {
        $repo = $this->impersonationService->resolveUserRepositoryForTier($tier);
        if ($repo === null || $userId <= 0) {
            return;
        }
        $userType = match (true) {
            $tier === AppTier::from('panel')          => 'administrator',
            $tier->hasCapability('company_isolation') => 'customer',
            $tier === AppTier::from('cms')            => 'cms_customer',
            default                                   => 'user',
        };
        $sid = $this->session->getId() ?? '';
        $repo->logAuthAttempt(new AuthAttemptLog(
            userId: $userId, status: true, failureReason: AuthFailureReason::SUCCESS->value,
            ipAddress: ClientIpResolver::fromEnvironment()->resolve($request),
            userAgent: substr(strip_tags($request->getHeaderLine('User-Agent') ?: 'Web'), 0, 512),
            httpProtocol: (string) ($request->getServerParams()['SERVER_PROTOCOL'] ?? 'HTTP/1.1'),
            loginIdentifier: $username !== '' ? $username : null, userType: $userType,
            actorTierId: $tier->tierId(), eventType: $eventType,
            authMethod: SessionAuthMethod::Impersonation->value,
            acceptLanguage: $request->getHeaderLine('Accept-Language') ?: null,
            sessionHash: $sid !== '' ? hash('sha256', $sid) : null
        ));
    }

    /** @return array<string, mixed> */
    private function buildTargetSessionData(object $targetUser, AppTier $targetTier): array
    {
        return [
            'id' => $targetUser->getId(), 'username' => $targetUser->getUsername(),
            'email' => $targetUser->getEmail(), 'is_superuser' => $targetUser->isSuperuser(),
            'status' => $targetUser->getStatus(), 'special_access' => $targetUser->getSpecialAccess(),
            'is_active' => $targetUser->isActive(), 'locale' => $targetUser->getLocale(),
            'profile_id' => method_exists($targetUser, 'getProfileId') ? $targetUser->getProfileId() : null,
            'access_id' => method_exists($targetUser, 'getAccessId') ? $targetUser->getAccessId() : null,
            'is_user_user' => !$targetTier->isControlPlane(), 'user_tier' => $targetTier->value,
        ];
    }

    private function syncPasswordFingerprint(string $fingerprint): void
    {
        if ($fingerprint !== '') {
            $this->session->set('password_fingerprint', $fingerprint);
            return;
        }
        $this->session->remove('password_fingerprint');
    }

    private function checkCrossBoundaryViolation(
        AppTier $actorTier, ?AppTier $targetTier, string $targetContext,
        int $actorUserId, int $id, ServerRequestInterface $request,
    ): ?ResponseInterface {
        if ($targetTier === null) {
            return $this->createForbidden('Forbidden: Invalid impersonation target tier.');
        }
        if ($actorTier !== $targetTier) {
            $this->securityAuditLogger?->log(
                SecurityEventType::PERMISSION_DENIED,
                SecurityEventSeverity::HIGH,
                sprintf(
                    'Cross-boundary violation: %s actor ID %d tried to impersonate %s target ID %d',
                    $actorTier->value, $actorUserId, $targetTier->value, $id
                ),
                [
                    'actor_user_id' => $actorUserId, 'actor_tier' => $actorTier->value,
                    'target_user_id' => $id, 'target_tier' => $targetTier->value, 'context' => $targetContext,
                ],
                $request,
                $actorUserId
            );

            return $this->createForbidden(
                'Forbidden: Cross-boundary impersonation is strictly disallowed across application tiers.'
            );
        }

        return null;
    }

    private function checkSessionAndImpersonating(?array $currentUserSession): ?ResponseInterface
    {
        if ($currentUserSession === null) {
            return $this->createRedirect(self::ROUTE_LOGIN);
        }

        if ($this->session->has(self::SESSION_IMPERSONATOR)) {
            $response = $this->responseFactory->createResponse(400);
            $response->getBody()->write('Cannot switch user while already impersonating. Revert first.');

            return $response->withHeader('Content-Type', self::CONTENT_TYPE_PLAIN);
        }

        return null;
    }

    private function checkPrivilegesAndAudit(
        int $actorUserId, int $id, string $targetContext, ServerRequestInterface $request
    ): ?ResponseInterface {
        if (!$this->impersonationService->canImpersonate($actorUserId, $id, $targetContext)) {
            $this->securityAuditLogger?->log(
                SecurityEventType::PERMISSION_DENIED,
                SecurityEventSeverity::HIGH,
                "Unauthorized impersonation attempt by user ID {$actorUserId} to target ID {$id}",
                ['actor_user_id' => $actorUserId, 'target_user_id' => $id, 'context' => $targetContext],
                $request,
                $actorUserId
            );

            return $this->createForbidden('Forbidden: Insufficient privileges to impersonate this user.');
        }

        return null;
    }

    public function createRedirect(string $url): ResponseInterface
    {
        return $this->responseFactory->createResponse(302)->withHeader('Location', $url);
    }

    public function createForbidden(string $message): ResponseInterface
    {
        $response = $this->responseFactory->createResponse(403);
        $response->getBody()->write($message);

        return $response->withHeader('Content-Type', self::CONTENT_TYPE_PLAIN);
    }
}
