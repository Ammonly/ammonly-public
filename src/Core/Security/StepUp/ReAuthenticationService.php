<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\StepUp;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\User\Application\Service\UserMfaDeviceServiceInterface;
use App\Modules\User\Domain\Repository\UserRepositoryInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Standard Re-Authentication and Declarative MFA Step-Up Service.
 *
 * Tracks general step-up freshness (`_ammonly_auth_timestamp`) alongside strict 5-minute MFA step-up
 * freshness (`_ammonly_mfa_stepup_timestamp`) that can ONLY be satisfied by a valid MFA factor.
 *
 * @package App\Core\Security\StepUp
 */
final readonly class ReAuthenticationService implements ReAuthenticationServiceInterface
{
    public const string SESSION_AUTH_TIME_KEY = '_ammonly_auth_timestamp';
    public const string SESSION_MFA_STEPUP_TIME_KEY = '_ammonly_mfa_stepup_timestamp';

    public function __construct(
        private UserRepositoryInterface $userRepository,
        private ?UserMfaDeviceServiceInterface $mfaDeviceService = null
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
        if (trim($password) === '') {
            return false;
        }

        $user = $this->userRepository->findById($userId);
        if ($user === null || !$user->isActive() || !$user->verifyPassword($password)) {
            return false;
        }

        $this->markFreshAuth($session);
        return true;
    }

    /** {@inheritdoc} */
    public function verifyMfaAndRefresh(int $userId, string $mfaCode, SessionInterface $session): bool
    {
        $cleanCode = trim($mfaCode);
        if ($cleanCode === '' || $this->mfaDeviceService === null) {
            return false;
        }

        $user = $this->userRepository->findById($userId);
        if ($user === null || !$user->isActive() || !$this->mfaDeviceService->verifyUserMfa($userId, $cleanCode)) {
            return false;
        }

        $this->markFreshMfa($session);
        return true;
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
        if ($mfaCode !== null && trim($mfaCode) !== '') {
            return $this->verifyMfaAndRefresh($userId, $mfaCode, $session) ? 'mfa' : null;
        }

        if ($password !== null && trim($password) !== '') {
            return $this->verifyAndRefresh($userId, $password, $session) ? 'password' : null;
        }

        return null;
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
