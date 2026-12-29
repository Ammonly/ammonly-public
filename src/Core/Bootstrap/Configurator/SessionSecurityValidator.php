<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Audit\Application\Service\SecurityAuditLoggerInterface;
use App\Core\Audit\Domain\Model\SecurityEventSeverity;
use App\Core\Audit\Domain\Model\SecurityEventType;
use App\Core\Memory\Domain\Contract\RequestMemoryResettableInterface;
use App\Core\Security\Csrf\YiiSessionCsrfTokenManager;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\StepUp\ReAuthenticationService;
use App\Core\Session\Application\Policy\PassiveSessionRequestMatcher;
use App\Core\Session\Application\Service\SessionLifetimePolicyResolver;
use App\Core\Session\Domain\Model\SessionAuthMethod;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Start\Users\Application\Service\ImpersonationSessionManager;
use App\Modules\Workspace\Start\Users\Domain\Model\AuthAttemptLog;
use App\Modules\Workspace\Start\Users\Domain\Model\AuthFailureReason;
use App\Modules\Workspace\Start\Users\Domain\Model\User;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlSessionSubjectReader;
use App\Modules\Workspace\Start\Users\Infrastructure\Repository\SqlUserRepository;
use App\Modules\Workspace\Start\Users\Presentation\Web\Identity;
use PDO;
use PDOException;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Validates session security, idle timeouts, impersonation lifetimes, and identity binding.
 */
final class SessionSecurityValidator implements RequestMemoryResettableInterface
{
    /** @var list<string> Session keys purged whenever a session is invalidated or expires. */
    private const array CLEARED_SESSION_KEYS = [
        'user_id', 'user', 'last_activity', 'auth_tier_id', 'auth_tier_name',
        'impersonator_user', 'impersonator_user_id', 'impersonated_user_user', 'impersonation_started_at',
        'password_fingerprint', 'sudo_verified_at', 'mfa_verified_at', 'mfa_enrollment_required',
        ReAuthenticationService::SESSION_AUTH_TIME_KEY, ReAuthenticationService::SESSION_MFA_STEPUP_TIME_KEY,
        'admin_active_tier', YiiSessionCsrfTokenManager::SESSION_CSRF_KEY, '_csrf_token', 'csrf_token',
    ];

    /** @var list<string> CMS customer session keys purged on idle timeout or tier mismatch. */
    private const array CLEARED_CMS_CUSTOMER_KEYS = [
        'cms_customer', 'cms_customer_id', 'cms_customer_email', 'cms_customer_name',
        'auth_tier_id', 'user_type', 'auth_log_id', 'auth_method', 'last_activity',
    ];

    private ?string $lastValidatedSignature = null;

    public function __construct(
        private readonly SessionInterface              $session,
        private readonly CurrentUser                   $currentUser,
        private readonly UserRepositoryInterface       $userRepository,
        private readonly ?UserRepositoryInterface      $userUserRepository = null,
        private readonly ?PDO                          $pdo = null,
        private readonly ?SecurityAuditLoggerInterface $securityAuditLogger = null
    ) {
    }

    /** @inheritDoc */
    public function resetRequestMemory(): void
    {
        $this->lastValidatedSignature = null;
    }

    /** Validates session security tokens, idle expirations, and user identity. */
    public function validate(ServerRequestInterface $request): void
    {
        if ($this->session->has('user_id')) {
            $targetTier = $this->resolveRequestTier($request);
            $expectedUserId = (string) (int) $this->session->get('user_id');
            if (!$this->isSignatureCurrent($this->buildActiveSessionSignature($targetTier), $expectedUserId)) {
                $this->validateActiveSession($targetTier, $request);
            }
            return;
        }
        if ($this->session->has('cms_customer_id') || $this->session->has('cms_customer')) {
            $this->validateCmsCustomerIdleTimeout($this->resolveRequestTier($request), $request);
            return;
        }

        $attrUserId = $request->getAttribute('user_id');
        if ($attrUserId !== null && $this->tryLoginAttributeUser((int) $attrUserId)) {
            return;
        }

        $this->lastValidatedSignature = null;
    }

    private function isSignatureCurrent(string $signature, string $expectedUserId): bool
    {
        return $this->lastValidatedSignature === $signature
            && !$this->currentUser->isGuest()
            && $this->currentUser->getId() === $expectedUserId;
    }

    private function tryLoginAttributeUser(int $userId): bool
    {
        $attrSig = 'attr:' . $userId;
        if ($this->isSignatureCurrent($attrSig, (string) $userId)) {
            return true;
        }

        $user = $this->userRepository->findById($userId);
        if ($user !== null && $user->isActive()) {
            $this->currentUser->login(new Identity($userId, $user->getLocale()));
            $this->lastValidatedSignature = $attrSig;
            return true;
        }

        return false;
    }

    private function validateActiveSession(AppTier $targetTier, ?ServerRequestInterface $request = null): void
    {
        $now = time();
        $lastActivity = (int) ($this->session->get('last_activity', $now));
        $sessionTierId = (int) $this->session->get('auth_tier_id', 0);
        $idleTimeout = SessionLifetimePolicyResolver::resolveIdleTimeout($this->pdo, $targetTier->prefix());

        if (($now - $lastActivity > $idleTimeout) || $sessionTierId !== $targetTier->tierId()) {
            $this->clearUserSession();
            return;
        }
        if (!PassiveSessionRequestMatcher::isPassiveRequest($request)) {
            $this->session->set('last_activity', $now);
        }
        if (!$this->checkImpersonationLifetime($now, $targetTier, $request)) {
            return;
        }
        $actorRepo = fn(AppTier $tier): UserRepositoryInterface => $this->resolveTierUserRepository($tier, false);

        $userId = (int) $this->session->get('user_id');
        $isUserUser = $this->session->has('impersonated_user_user');
        $userRepo = ($isUserUser && $this->userUserRepository !== null)
            ? $this->userUserRepository
            : $this->resolveTierUserRepository($targetTier, $isUserUser);

        [$user, $orgAttrs] = $this->loadSessionSubject($userRepo, $userId, $targetTier, $isUserUser);
        $currentPasswordHash = $user?->getPasswordHash() ?? '';
        if (
            $user === null
            || !$user->isActive()
            || ($currentPasswordHash !== '' && !$this->verifyPasswordFingerprint($currentPasswordHash))
            || !(new ImpersonatorSessionGuard())->isSessionTrusted($this->session, $targetTier, $actorRepo)
        ) {
            $this->clearUserSession();
            return;
        }
        if ($currentPasswordHash === '') {
            $this->session->remove('password_fingerprint');
        }

        $this->currentUser->login(new Identity($userId, $user->getLocale()));
        $userSessionData = $this->buildValidatedUserSessionPayload(
            $user,
            $targetTier->tierId(),
            $targetTier,
            $isUserUser,
            $userRepo,
            $orgAttrs
        );
        $this->session->set('user', $userSessionData);
        $this->session->set('user_id', (int) $userSessionData['id']);
        $this->session->set('auth_tier_id', $targetTier->tierId());
        $this->session->set('auth_tier_name', $targetTier->value);
        $this->lastValidatedSignature = $this->buildActiveSessionSignature($targetTier);
    }

    /**
     * Builds refreshed session user payload using authoritative DB/repository claims.
     *
     * @param array<string, mixed>|null $orgAttrs
     * @return array<string, mixed>
     */
    private function buildValidatedUserSessionPayload(
        User $user, int $effectiveTierId, AppTier $targetTier, bool $isUserUser,
        UserRepositoryInterface $userRepo, ?array $orgAttrs
    ): array {
        $orgAttrs ??= $this->loadAuthoritativeOrgAttributes($user, $targetTier, $userRepo);
        $profileId = $user->getProfileId()
            ?? (isset($orgAttrs['profile_id']) && is_numeric($orgAttrs['profile_id'])
                ? (int) $orgAttrs['profile_id']
                : null);

        $userSessionData = [
            'id' => $user->getId(), 'username' => $user->getUsername(), 'email' => $user->getEmail(),
            'is_superuser' => $user->isSuperuser(), 'is_active' => $user->isActive(), 'status' => $user->getStatus(),
            'special_access' => $user->getSpecialAccess(), 'auth_tier_id' => $effectiveTierId,
            'auth_tier_name' => $targetTier->value, 'profile_id' => $profileId,
        ];
        foreach (SqlSessionSubjectReader::ORG_SCOPE_COLUMNS as $scopeKey) {
            if (array_key_exists($scopeKey, $orgAttrs)) {
                $userSessionData[$scopeKey] = $orgAttrs[$scopeKey];
            }
        }
        if (array_key_exists('structure_ids', $orgAttrs) && is_array($orgAttrs['structure_ids'])) {
            $userSessionData['structure_ids'] = array_values(array_map('intval', $orgAttrs['structure_ids']));
        }
        if ($isUserUser) {
            $userSessionData['is_user_user'] = true;
        }

        return $userSessionData;
    }

    /** @return array<string, mixed> */
    private function loadAuthoritativeOrgAttributes(
        User $user,
        AppTier $targetTier,
        UserRepositoryInterface $userRepo
    ): array {
        $userId = (int) $user->getId();
        if ($userId <= 0) {
            return [];
        }

        if ($this->pdo !== null) {
            return (new SqlSessionSubjectReader())->findOrgAttributes($this->pdo, $userId, $targetTier);
        }

        $profile = $userRepo->getUserProfile($userId);

        return is_array($profile) ? $profile : [];
    }

    /** @return array{0: ?User, 1: array<string, mixed>|null} */
    private function loadSessionSubject(
        UserRepositoryInterface $userRepo, int $userId, AppTier $targetTier, bool $isUserUser
    ): array {
        $reader = new SqlSessionSubjectReader();
        if ($this->pdo !== null && !$isUserUser && $userRepo instanceof SqlUserRepository
            && $reader->supports($userRepo, $this->pdo, $targetTier)
        ) {
            try {
                return $reader->find($userRepo, $userId, $targetTier) ?? [null, []];
            } catch (PDOException $e) {
                error_log('[SessionSecurityValidator] Combined subject read failed: ' . $e->getMessage());
            }
        }

        return [$userRepo->findById($userId), null];
    }

    private function verifyPasswordFingerprint(string $currentPasswordHash): bool
    {
        $sessionFingerprint = $this->session->get('password_fingerprint');
        if (!is_string($sessionFingerprint) || $sessionFingerprint === '') {
            return false;
        }

        return hash_equals(hash('sha256', $currentPasswordHash), $sessionFingerprint);
    }

    private function buildActiveSessionSignature(AppTier $targetTier): string
    {
        return 'sess:'
            . ($this->session->getId() ?? '')
            . ':' . (int) $this->session->get('user_id', 0)
            . ':' . (int) $this->session->get('auth_tier_id', 0)
            . ':' . (int) $this->session->has('impersonated_user_user')
            . ':' . (int) $this->session->has('impersonator_user')
            . ':' . (string) $this->session->get('password_fingerprint', '')
            . ':' . $targetTier->value;
    }

    private function checkImpersonationLifetime(
        int $now,
        AppTier $targetTier,
        ?ServerRequestInterface $request = null
    ): bool {
        if (!$this->session->has('impersonator_user')) {
            return true;
        }
        $maxLifetime = RuntimeSettingResolver::getInt('impersonation_max_ttl', null, $targetTier->prefix());
        if ($now - (int) $this->session->get('impersonation_started_at', $now) <= $maxLifetime) {
            return true;
        }
        $impersonator = $this->session->get('impersonator_user');
        $actorUserId = ImpersonationSessionManager::restoreActorSessionState($this->session, $impersonator);
        if ($actorUserId <= 0) {
            $this->clearUserSession();
        } else {
            $this->logExpiredImpersonationStop(
                is_array($impersonator) ? $impersonator : [], $actorUserId, $targetTier, $request
            );
        }

        return $actorUserId > 0;
    }

    /** @param array<string, mixed> $impersonator */
    private function logExpiredImpersonationStop(
        array $impersonator,
        int $actorUserId,
        AppTier $targetTier,
        ?ServerRequestInterface $request
    ): void {
        $rawImpTier = (string) (
            $impersonator['user_tier'] ?? $impersonator['auth_tier_name'] ?? $this->session->get('auth_tier_name') ?? ''
        );
        $impTier = AppTier::tryFromProfile($rawImpTier)
            ?? ((bool) ($impersonator['is_user_user'] ?? false) ? AppTier::from('workspace') : $targetTier);
        $sid = $this->session->getId() ?? '';
        $ip = $request !== null ? ClientIpResolver::fromEnvironment()->resolve($request) : '127.0.0.1';
        $rawUa = $request !== null ? $request->getHeaderLine('User-Agent') : '';
        $ua = $rawUa !== '' ? $rawUa : 'Web';
        $this->resolveTierUserRepository($impTier, false)->logAuthAttempt(new AuthAttemptLog(
            userId: $actorUserId, status: true, failureReason: AuthFailureReason::SUCCESS->value,
            ipAddress: $ip, userAgent: substr(strip_tags($ua), 0, 512),
            loginIdentifier: ($u = (string) ($impersonator['username'] ?? '')) !== '' ? $u : null,
            actorTierId: $impTier->tierId(), eventType: 'impersonation_stop',
            authMethod: SessionAuthMethod::Impersonation->value,
            sessionHash: $sid !== '' ? hash('sha256', $sid) : null
        ));
        $this->securityAuditLogger?->log(
            SecurityEventType::USER_IMPERSONATION_STOP, SecurityEventSeverity::LOW,
            "Impersonation expired for actor user ID {$actorUserId}",
            ['actor_user_id' => $actorUserId, 'reason' => 'ttl_expired'], $request, $actorUserId
        );
    }

    private function clearUserSession(): void
    {
        $this->lastValidatedSignature = null;
        foreach (self::CLEARED_SESSION_KEYS as $key) {
            $this->session->remove($key);
        }
        $this->currentUser->logout();
        $this->regenerateActiveSessionId();
    }

    private function regenerateActiveSessionId(): void
    {
        try {
            if ($this->session->isActive()) {
                $this->session->regenerateId();
            }
        } catch (\Exception $e) {
            error_log('[SessionSecurityValidator] Session ID regeneration failed: ' . $e->getMessage());
        }
    }

    private function resolveTierUserRepository(AppTier $targetTier, bool $isUserUser): UserRepositoryInterface
    {
        if ($this->pdo !== null && !$isUserUser && !$targetTier->isControlPlane()
            && $this->userRepository instanceof SqlUserRepository
        ) {
            return new SqlUserRepository($this->pdo, $targetTier->prefix(), usersTable: $targetTier->usersTable());
        }

        return $this->userRepository;
    }

    private function validateCmsCustomerIdleTimeout(AppTier $targetTier, ?ServerRequestInterface $req = null): void
    {
        $now = time();
        $lastActivity = (int) $this->session->get('last_activity', $now);
        $sessionTierId = (int) $this->session->get('auth_tier_id', 0);
        $idleTimeout = SessionLifetimePolicyResolver::resolveIdleTimeout($this->pdo, $targetTier->prefix());
        if ($sessionTierId !== $targetTier->tierId() || ($idleTimeout > 0 && ($now - $lastActivity) > $idleTimeout)) {
            foreach (self::CLEARED_CMS_CUSTOMER_KEYS as $key) {
                $this->session->remove($key);
            }
            $this->regenerateActiveSessionId();
            return;
        }
        if (!PassiveSessionRequestMatcher::isPassiveRequest($req)) {
            $this->session->set('last_activity', $now);
        }
    }

    private function resolveRequestTier(ServerRequestInterface $request): AppTier
    {
        $attr = $request->getAttribute('app_tier')
            ?? $request->getAttribute('tier')
            ?? $request->getAttribute('request_tier');
        $resolved = $attr instanceof AppTier ? $attr : null;
        if ($resolved === null && is_string($attr) && $attr !== '') {
            $resolved = AppTier::tryFromProfile($attr);
        }
        $baseAttr = $request->getAttribute('base_path');
        if ($resolved === null && is_string($baseAttr) && $baseAttr !== '') {
            $resolved = AppTier::tryFromProfile(trim($baseAttr, '/'));
        }

        return $resolved ?? (new TierPrefixResolver())->resolveTier($request->getUri()->getPath());
    }
}
