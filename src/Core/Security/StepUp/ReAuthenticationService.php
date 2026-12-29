<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\StepUp;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Security\AccountLockouts\Application\Service\AccountLockoutManager;
use App\Modules\Workspace\Start\Users\Application\Service\UserMfaDeviceServiceInterface;
use App\Modules\Workspace\Start\Users\Domain\Model\AuthAttemptLog;
use App\Modules\Workspace\Start\Users\Domain\Model\AuthFailureReason;
use App\Modules\Workspace\Start\Users\Domain\Model\User;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Standard Re-Authentication and Declarative MFA Step-Up Service.
 *
 * Tracks general step-up freshness (`_ammonly_auth_timestamp`) alongside strict 5-minute MFA step-up
 * freshness (`_ammonly_mfa_stepup_timestamp`) that can ONLY be satisfied by a valid MFA factor.
 * Enforces active account lockout checks, records failed step-up attempts, and revokes sessions
 * when a step-up lockout threshold is newly triggered.
 *
 * @package App\Core\Security\StepUp
 */
final readonly class ReAuthenticationService implements ReAuthenticationServiceInterface
{
    public const string SESSION_AUTH_TIME_KEY = '_ammonly_auth_timestamp';
    public const string SESSION_MFA_STEPUP_TIME_KEY = '_ammonly_mfa_stepup_timestamp';

    public function __construct(
        private UserRepositoryInterface $userRepository,
        private ?UserMfaDeviceServiceInterface $mfaDeviceService = null,
        private ?AccountLockoutManager $lockoutManager = null,
    ) {
    }

    /** {@inheritdoc} */
    public function hasFreshAuth(SessionInterface $session, int $maxAgeSeconds = self::DEFAULT_FRESHNESS_WINDOW): bool
    {
        $timestamp = (int) ($session->get(self::SESSION_AUTH_TIME_KEY) ?? 0);
        if ($timestamp <= 0) {
            return false;
        }

        return (time() - $timestamp) <= max(1, $maxAgeSeconds);
    }

    /**
     * Checks whether the session holds a fresh MFA step-up verification within the 5-minute window.
     */
    public function hasFreshMfa(SessionInterface $session, int $maxAgeSeconds = self::DEFAULT_MFA_STEPUP_WINDOW): bool
    {
        $timestamp = (int) ($session->get(self::SESSION_MFA_STEPUP_TIME_KEY) ?? 0);
        if ($timestamp <= 0) {
            return false;
        }

        return (time() - $timestamp) <= max(1, $maxAgeSeconds);
    }

    /**
     * Checks whether the user currently has at least one active enrolled MFA factor.
     */
    public function hasActiveMfaForUser(int $userId): bool
    {
        if ($userId <= 0 || $this->mfaDeviceService === null) {
            return false;
        }

        return $this->mfaDeviceService->hasActiveMfa($userId);
    }

    /** {@inheritdoc} */
    public function markFreshAuth(SessionInterface $session): void
    {
        $session->set(self::SESSION_AUTH_TIME_KEY, time());
    }

    public function markFreshMfa(SessionInterface $session): void
    {
        $now = time();
        $session->set(self::SESSION_AUTH_TIME_KEY, $now);
        $session->set(self::SESSION_MFA_STEPUP_TIME_KEY, $now);
    }

    /** {@inheritdoc} */
    public function verifyAndRefresh(int $userId, string $password, SessionInterface $session): bool
    {
        return $this->verifyPasswordWithMeta($userId, $password, $session, $this->resolveSessionMeta($session));
    }

    /** {@inheritdoc} */
    public function verifyMfaAndRefresh(int $userId, string $mfaCode, SessionInterface $session): bool
    {
        return $this->verifyMfaWithMeta($userId, $mfaCode, $session, $this->resolveSessionMeta($session));
    }

    /** {@inheritdoc} */
    public function verifyStepUp(
        int $userId,
        SessionInterface $session,
        ?string $password = null,
        ?string $mfaCode = null
    ): bool {
        return $this->verifyStepUpFactor($userId, $session, $password, $mfaCode) !== null;
    }

    /**
     * Verifies step-up credentials using request-derived actor tier, client IP, and User-Agent metadata.
     */
    public function verifyStepUpForRequest(
        int $userId,
        SessionInterface $session,
        ServerRequestInterface $request,
        ?string $password = null,
        ?string $mfaCode = null
    ): bool {
        $meta = $this->resolveRequestMeta($session, $request);

        return $this->verifyStepUpFactorWithMeta($userId, $session, $meta, $password, $mfaCode) !== null;
    }

    /**
     * Verifies step-up credentials using explicit actor tier and IP metadata (for non-PSR-7 policy checks).
     */
    public function verifyStepUpWithContext(
        int $userId,
        SessionInterface $session,
        int $actorTierId,
        string $ipAddress,
        ?string $password = null,
        ?string $mfaCode = null
    ): bool {
        $meta = [
            'tier_id' => $actorTierId > 0 ? $actorTierId : $this->resolveTierIdFromSession($session),
            'ip'      => $this->normalizeIp($ipAddress),
            'ua'      => $this->resolveServerUserAgent(),
        ];

        return $this->verifyStepUpFactorWithMeta($userId, $session, $meta, $password, $mfaCode) !== null;
    }

    /**
     * Verifies step-up credentials and returns the actual verified factor ('mfa' or 'password'), or null.
     *
     * Fails closed when a non-empty MFA code is supplied and invalid — never falls back to password.
     */
    public function verifyStepUpFactor(
        int $userId,
        SessionInterface $session,
        ?string $password = null,
        ?string $mfaCode = null
    ): ?string {
        $meta = $this->resolveSessionMeta($session);

        return $this->verifyStepUpFactorWithMeta($userId, $session, $meta, $password, $mfaCode);
    }

    /** @param array{tier_id: int, ip: string, ua: string} $meta */
    private function verifyStepUpFactorWithMeta(
        int $userId,
        SessionInterface $session,
        array $meta,
        ?string $password,
        ?string $mfaCode
    ): ?string {
        if ($mfaCode !== null && trim($mfaCode) !== '') {
            return $this->verifyMfaWithMeta($userId, $mfaCode, $session, $meta) ? 'mfa' : null;
        }
        if ($password !== null && trim($password) !== '') {
            return $this->verifyPasswordWithMeta($userId, $password, $session, $meta) ? 'password' : null;
        }

        return null;
    }

    /** @param array{tier_id: int, ip: string, ua: string} $meta */
    private function verifyPasswordWithMeta(
        int $userId,
        string $password,
        SessionInterface $session,
        array $meta
    ): bool {
        $user = trim($password) !== '' ? $this->resolveUnlockedActiveUser($userId, $session) : null;
        if ($user === null) {
            return false;
        }
        if ($user->verifyPassword($password)) {
            $this->markFreshAuth($session);
            return true;
        }

        $this->recordFailedPasswordStepUp($user, $userId, $session, $meta);
        return false;
    }

    /** @param array{tier_id: int, ip: string, ua: string} $meta */
    private function verifyMfaWithMeta(
        int $userId,
        string $mfaCode,
        SessionInterface $session,
        array $meta
    ): bool {
        $cleanCode = trim($mfaCode);
        $user = ($cleanCode !== '' && $this->mfaDeviceService !== null)
            ? $this->resolveUnlockedActiveUser($userId, $session)
            : null;
        if ($user === null || $this->mfaDeviceService === null) {
            return false;
        }
        if ($this->mfaDeviceService->verifyUserMfa($userId, $cleanCode)) {
            $this->markFreshMfa($session);
            return true;
        }

        $this->recordFailedMfaStepUp($user, $userId, $session, $meta);
        return false;
    }

    private function resolveUnlockedActiveUser(int $userId, SessionInterface $session): ?User
    {
        $user = $this->userRepository->findById($userId);
        if ($user === null || !$user->isActive()) {
            return null;
        }
        if ($this->lockoutManager?->checkActiveLockout($user->getUsername(), $userId) !== null) {
            $this->dropFreshAuth($session);
            return null;
        }

        return $user;
    }

    /** @param array{tier_id: int, ip: string, ua: string} $meta */
    private function recordFailedPasswordStepUp(User $user, int $userId, SessionInterface $session, array $meta): void
    {
        if ($this->lockoutManager === null) {
            return;
        }
        $lockout = $this->lockoutManager->logAndEvaluateFailedPasswordCheck(
            $user->getUsername(), $meta['ip'], $meta['ua'], $userId, $meta['tier_id']
        );
        if ($lockout !== null) {
            $this->userRepository->revokeAllUserSessions($userId, true);
            $this->dropFreshAuth($session);
        }
    }

    /** @param array{tier_id: int, ip: string, ua: string} $meta */
    private function recordFailedMfaStepUp(User $user, int $userId, SessionInterface $session, array $meta): void
    {
        if ($this->lockoutManager === null) {
            return;
        }
        $identifier = $user->getUsername();
        $this->userRepository->logAuthAttempt(new AuthAttemptLog(
            userId: $userId, status: false, failureReason: AuthFailureReason::INVALID_MFA->value,
            ipAddress: $meta['ip'], userAgent: $meta['ua'],
            loginIdentifier: $identifier !== '' ? $identifier : null,
            actorTierId: $meta['tier_id'], eventType: 'mfa_stepup', mfaUsed: true
        ));
        $lockout = $this->lockoutManager->recordFailedMfaAttemptAndEvaluate(
            $identifier, $meta['ip'], $meta['ua'], $userId
        );
        if ($lockout !== null) {
            $this->userRepository->revokeAllUserSessions($userId, true);
            $this->dropFreshAuth($session);
        }
    }

    /** @return array{tier_id: int, ip: string, ua: string} */
    private function resolveSessionMeta(SessionInterface $session): array
    {
        return [
            'tier_id' => $this->resolveTierIdFromSession($session),
            'ip'      => ClientIpResolver::fromEnvironment()->resolveServerParams($_SERVER),
            'ua'      => $this->resolveServerUserAgent(),
        ];
    }

    /** @return array{tier_id: int, ip: string, ua: string} */
    private function resolveRequestMeta(SessionInterface $session, ServerRequestInterface $request): array
    {
        $rawUa = $request->getHeaderLine('User-Agent');

        return [
            'tier_id' => $this->resolveTierIdFromRequest($session, $request),
            'ip'      => ClientIpResolver::fromEnvironment()->resolve($request),
            'ua'      => substr(strip_tags($rawUa !== '' ? $rawUa : 'Web'), 0, 512),
        ];
    }

    private function resolveTierIdFromRequest(SessionInterface $session, ServerRequestInterface $request): int
    {
        $attr = $request->getAttribute('app_tier')
            ?? $request->getAttribute('tier')
            ?? $request->getAttribute('request_tier');
        $tier = null;
        if ($attr instanceof AppTier) {
            $tier = $attr;
        } elseif (is_string($attr) && $attr !== '') {
            $tier = AppTier::tryFromProfile($attr);
        }

        return $tier?->tierId() ?? $this->resolveTierIdFromSession($session, $request->getUri()->getPath());
    }

    private function resolveTierIdFromSession(SessionInterface $session, string $fallbackPath = ''): int
    {
        $rawTierId = $session->get('auth_tier_id');
        if (is_numeric($rawTierId) && (int) $rawTierId > 0) {
            return (int) $rawTierId;
        }
        $rawTierName = $session->get('auth_tier_name');
        $parsed = is_string($rawTierName) && $rawTierName !== '' ? AppTier::tryFromProfile($rawTierName) : null;

        return $parsed?->tierId() ?? (new TierPrefixResolver())->resolveTier($fallbackPath)->tierId();
    }

    private function normalizeIp(string $ip): string
    {
        $trimmed = trim($ip);

        return filter_var($trimmed, FILTER_VALIDATE_IP) !== false ? $trimmed : '127.0.0.1';
    }

    private function resolveServerUserAgent(): string
    {
        $raw = (string) ($_SERVER['HTTP_USER_AGENT'] ?? 'Web');

        return substr(strip_tags($raw !== '' ? $raw : 'Web'), 0, 512);
    }

    /** {@inheritdoc} */
    public function getRemainingFreshSeconds(
        SessionInterface $session,
        int $maxAgeSeconds = self::DEFAULT_FRESHNESS_WINDOW
    ): int {
        $timestamp = (int) ($session->get(self::SESSION_AUTH_TIME_KEY) ?? 0);
        if ($timestamp <= 0) {
            return 0;
        }

        return max(0, $maxAgeSeconds - (time() - $timestamp));
    }

    /** {@inheritdoc} */
    public function dropFreshAuth(SessionInterface $session): void
    {
        $session->remove(self::SESSION_AUTH_TIME_KEY);
        $session->remove(self::SESSION_MFA_STEPUP_TIME_KEY);
    }
}
