<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Settings\Domain\Repository\SettingsRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Security\AccountLockouts\Domain\Exception\InactiveAccountCannotBeUnlockedException;
use App\Modules\Panel\Security\AccountLockouts\Domain\Exception\SecurityLockoutException;
use App\Modules\Panel\Security\AccountLockouts\Domain\Exception\UnauthorizedUnlockException;
use App\Modules\Panel\Security\AccountLockouts\Domain\Model\AccountLockout;
use App\Modules\Panel\Security\AccountLockouts\Domain\Model\LockoutType;
use App\Modules\Panel\Security\AccountLockouts\Domain\Repository\AccountLockoutRepositoryInterface;
use App\Modules\Workspace\Start\Users\Domain\Model\AuthAttemptLog;
use App\Modules\Workspace\Start\Users\Domain\Model\AuthFailureReason;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use DateTimeImmutable;

/** Coordinates adaptive lockout evaluation, threshold enforcement, and administrative unlocking. */
final readonly class AccountLockoutManager
{
    private const string KEY_ENABLED = 'auth_lockout_enabled';
    private const string KEY_MAX_ATTEMPTS = 'auth_lockout_max_attempts';
    private const string KEY_MFA_MAX_ATTEMPTS = 'auth_lockout_mfa_max_attempts';
    private const string KEY_WINDOW_SECONDS = 'auth_lockout_window_seconds';
    private const string KEY_DURATION_SECONDS = 'auth_lockout_duration_seconds';
    private const string KEY_IP_THRESHOLD = 'auth_lockout_ip_threshold';
    private const string KEY_SELF_UNLOCK = 'auth_lockout_allow_self_unlock';

    public function __construct(
        private AccountLockoutRepositoryInterface $lockoutRepository,
        private UserRepositoryInterface $userRepository,
        private ?SettingsRepositoryInterface $settingsRepository = null
    ) {
    }

    /**
     * Returns a tier-scoped clone targeting the specified application tier's repositories.
     */
    public function forTier(AppTier $tier): self
    {
        /** @var AccountLockoutRepositoryInterface $scopedLockoutRepo */
        $scopedLockoutRepo = method_exists($this->lockoutRepository, 'forTier')
            ? $this->lockoutRepository->forTier($tier)
            : $this->lockoutRepository;
        /** @var UserRepositoryInterface $scopedUserRepo */
        $scopedUserRepo = method_exists($this->userRepository, 'forTier')
            ? $this->userRepository->forTier($tier)
            : $this->userRepository;
        $hasSettingsTierScope = $this->settingsRepository !== null
            && method_exists($this->settingsRepository, 'forTier');
        /** @var SettingsRepositoryInterface|null $scopedSettingsRepo */
        $scopedSettingsRepo = $hasSettingsTierScope
            ? $this->settingsRepository->forTier($tier)
            : $this->settingsRepository;

        return new self($scopedLockoutRepo, $scopedUserRepo, $scopedSettingsRepo);
    }

    public function isLockoutEnabled(): bool
    {
        if ($this->settingsRepository === null) {
            return true;
        }

        $val = $this->settingsRepository->get(self::KEY_ENABLED, '1');
        return $val === '1' || strtolower($val) === 'true';
    }

    public function getMaxAttempts(): int
    {
        return $this->settingsRepository?->getInt(self::KEY_MAX_ATTEMPTS, 10) ?? 10;
    }

    public function getMfaMaxAttempts(): int
    {
        return $this->settingsRepository?->getInt(self::KEY_MFA_MAX_ATTEMPTS, 10) ?? 10;
    }

    public function getWindowSeconds(): int
    {
        return $this->settingsRepository?->getInt(self::KEY_WINDOW_SECONDS, 900) ?? 900;
    }

    public function getDurationSeconds(): int
    {
        return $this->settingsRepository?->getInt(self::KEY_DURATION_SECONDS, 1800) ?? 1800;
    }

    public function getIpThreshold(): int
    {
        return $this->settingsRepository?->getInt(self::KEY_IP_THRESHOLD, 25) ?? 25;
    }

    public function isSelfUnlockAllowed(): bool
    {
        if ($this->settingsRepository === null) {
            return true;
        }

        $val = $this->settingsRepository->get(self::KEY_SELF_UNLOCK, '1');
        return $val === '1' || strtolower($val) === 'true';
    }

    /**
     * Checks whether an IP address has exceeded the global abuse threshold.
     */
    public function isIpBlocked(string $ipAddress): bool
    {
        if (!$this->isLockoutEnabled()) {
            return false;
        }

        $attempts = $this->lockoutRepository->countFailedAttemptsFromIpInWindow(
            $ipAddress,
            $this->getWindowSeconds()
        );

        return $attempts >= $this->getIpThreshold();
    }

    /** Resolves active lockout for a subject, automatically expiring it if timed out. */
    public function getActiveLockout(
        string $subjectType, int $subjectId, ?DateTimeImmutable $now = null
    ): ?AccountLockout {
        $lockout = $this->lockoutRepository->findActiveLockout($subjectType, $subjectId);
        if ($lockout === null) {
            return null;
        }
        if ($lockout->hasExpired($now)) {
            $lockout->expire();
            $this->lockoutRepository->save($lockout);
            return null;
        }

        return $lockout;
    }

    /** Resolves active lockout by login identifier, expiring it if timed out. */
    public function getActiveLockoutByIdentifier(
        string $loginIdentifier, ?DateTimeImmutable $now = null
    ): ?AccountLockout {
        $lockout = $this->lockoutRepository->findActiveLockoutByIdentifier($loginIdentifier);
        if ($lockout === null) {
            return null;
        }
        if ($lockout->hasExpired($now)) {
            $lockout->expire();
            $this->lockoutRepository->save($lockout);
            return null;
        }

        return $lockout;
    }

    /** Resolves active lockout by login identifier or known subject ID, expiring it if timed out. */
    public function resolveActiveLockout(
        string $loginIdentifier, ?int $knownUserId = null, string $subjectType = 'user', ?DateTimeImmutable $now = null
    ): ?AccountLockout {
        $lockout = $this->getActiveLockoutByIdentifier($loginIdentifier, $now);
        if ($lockout === null && $knownUserId !== null && $knownUserId > 0) {
            $lockout = $this->getActiveLockout($subjectType, $knownUserId, $now);
        }

        return $lockout;
    }

    /** Checks if an account is currently locked (never prolongs an active `locked_until` window). */
    public function checkActiveLockout(
        string $loginIdentifier,
        ?int $knownUserId = null,
        string $subjectType = 'user',
        ?DateTimeImmutable $now = null
    ): ?AccountLockout {
        return $this->isLockoutEnabled()
            ? $this->resolveActiveLockout($loginIdentifier, $knownUserId, $subjectType, $now)
            : null;
    }

    /**
     * Logs a failed current-password verification attempt and evaluates adaptive account lockout (`#188`).
     */
    public function logAndEvaluateFailedPasswordCheck(
        string $loginIdentifier,
        string $ipAddress,
        ?string $userAgent,
        ?int $knownUserId,
        int $actorTierId = 1,
        string $subjectType = 'user',
    ): ?AccountLockout {
        $cleanUa = substr(strip_tags((string) ($userAgent ?: 'Web')), 0, 512);
        $this->userRepository->logAuthAttempt(new AuthAttemptLog(
            userId: $knownUserId,
            status: false,
            failureReason: AuthFailureReason::INVALID_PASSWORD->value,
            ipAddress: $ipAddress,
            userAgent: $cleanUa,
            loginIdentifier: $loginIdentifier !== '' ? $loginIdentifier : null,
            actorTierId: $actorTierId,
            eventType: 'password_check'
        ));

        return $this->recordFailedAttemptAndEvaluate(
            $loginIdentifier, $ipAddress, $cleanUa, $knownUserId, $subjectType
        );
    }

    /** Records a failed password attempt and triggers the account lockout once the threshold is reached. */
    public function recordFailedAttemptAndEvaluate(
        string $loginIdentifier,
        string $ipAddress,
        ?string $userAgent,
        ?int $knownUserId,
        string $subjectType = 'user',
        ?DateTimeImmutable $now = null
    ): ?AccountLockout {
        return $this->evaluateFailedAttempt(
            $loginIdentifier,
            $ipAddress,
            $userAgent,
            $knownUserId,
            $subjectType,
            $now,
            $this->getMaxAttempts()
        )[0];
    }

    /** Records a failed MFA verification attempt and revokes sessions when newly locked. */
    public function recordFailedMfaAttemptAndEvaluate(
        string $loginIdentifier,
        string $ipAddress,
        ?string $userAgent,
        ?int $knownUserId,
        string $subjectType = 'user',
        ?DateTimeImmutable $now = null
    ): ?AccountLockout {
        [$lockout, $triggered] = $this->evaluateFailedAttempt(
            $loginIdentifier,
            $ipAddress,
            $userAgent,
            $knownUserId,
            $subjectType,
            $now,
            $this->getMfaMaxAttempts()
        );
        $subjectId = $triggered ? $lockout?->getSubjectId() : null;
        if ($subjectId !== null && $subjectId > 0) {
            $this->userRepository->revokeAllUserSessions($subjectId, true);
        }

        return $lockout;
    }

    /**
     * @return array{0: ?AccountLockout, 1: bool} The lockout in force (if any) and whether this attempt triggered it.
     *                                            An attempt against a locked account never prolongs the lock.
     */
    private function evaluateFailedAttempt(
        string $loginIdentifier,
        string $ipAddress,
        ?string $userAgent,
        ?int $knownUserId,
        string $subjectType,
        ?DateTimeImmutable $now,
        int $maxAttempts
    ): array {
        if (!$this->isLockoutEnabled()) {
            return [null, false];
        }
        $active = $this->resolveActiveLockout($loginIdentifier, $knownUserId, $subjectType, $now);
        if ($active !== null) {
            return [$active, false];
        }
        $failedCount = $this->lockoutRepository->countFailedAttemptsInWindow(
            $loginIdentifier,
            $this->getWindowSeconds(),
            $knownUserId
        );

        return $failedCount >= $maxAttempts
            ? [$this->triggerLockout(
                $loginIdentifier,
                $ipAddress,
                $userAgent,
                $knownUserId,
                $subjectType,
                $failedCount,
                $now
            ), true]
            : [null, false];
    }

    /**
     * Unlocks an account administratively, strictly enforcing authorization and active account rules.
     */
    public function unlockByAdmin(
        int $lockoutId,
        int $adminUserId,
        bool $isAuthorized = false,
        ?string $note = null,
        ?DateTimeImmutable $now = null,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null
    ): AccountLockout {
        unset($isAuthorized);
        $authorized = $context !== null && $guard !== null && (
            $guard->canAction($context, 'unlock_lockout', 'account_lockouts')
            || $guard->canAction($context, 'bulk_unlock_lockouts', 'account_lockouts')
            || $guard->canAction($context, 'unlock', 'security_lockouts')
            || $guard->canAction($context, 'edit', 'account_lockouts')
            || $guard->canAction($context, 'unlock_account', null)
        );

        if (!$authorized || $adminUserId <= 0) {
            throw new UnauthorizedUnlockException();
        }

        $lockout = $this->lockoutRepository->findById($lockoutId);
        if ($lockout === null) {
            throw new SecurityLockoutException("Lockout record #{$lockoutId} not found.", 404);
        }

        $subjectId = $lockout->getSubjectId();
        if ($subjectId !== null && $subjectId > 0) {
            $user = $this->userRepository->findById($subjectId);
            if ($user === null || !$user->isActive()) {
                throw new InactiveAccountCannotBeUnlockedException();
            }
        }

        $lockout->unlockByAdmin($adminUserId, $note, $now);
        $this->lockoutRepository->save($lockout);

        return $lockout;
    }

    private function triggerLockout(
        string $loginIdentifier,
        string $ipAddress,
        ?string $userAgent,
        ?int $knownUserId,
        string $subjectType,
        int $failedCount,
        ?DateTimeImmutable $now
    ): AccountLockout {
        $subjectId = $knownUserId ?? $this->resolveSubjectId($loginIdentifier);
        $current = $now ?? new DateTimeImmutable();
        $duration = $this->getDurationSeconds();
        $lockedUntil = $current->modify("+{$duration} seconds");
        $failedIps = $this->lockoutRepository->getRecentFailedIps(
            $loginIdentifier,
            $this->getWindowSeconds(),
            $knownUserId
        );
        if (!in_array($ipAddress, $failedIps, true)) {
            $failedIps[] = $ipAddress;
        }

        $lockout = new AccountLockout(
            id:                  null,
            subjectType:         $subjectType,
            subjectId:           $subjectId,
            loginIdentifier:     $loginIdentifier,
            lockoutType:         LockoutType::BRUTE_FORCE,
            failedAttemptsCount: $failedCount,
            sourceIps:           $failedIps,
            lastUserAgent:       $userAgent,
            lockedAt:            $current,
            lockedUntil:         $lockedUntil
        );

        $newId = $this->lockoutRepository->save($lockout);
        $lockout->setId($newId);

        return $lockout;
    }

    private function resolveSubjectId(string $loginIdentifier): ?int
    {
        $user = $this->userRepository->findByEmail($loginIdentifier)
            ?? $this->userRepository->findByUsernameOrEmail($loginIdentifier);
        return $user?->getId();
    }
}
