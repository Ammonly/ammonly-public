<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\StepUp;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Session\SessionInterface;

/**
 * Re-Authentication (Step-Up) Service Interface.
 *
 * Enforces NIST SP 800-63B §7.2 and OWASP ASVS v5 V3.7.1 requiring users to re-authenticate
 * before executing sensitive administrative or security-critical transactions.
 *
 * @package App\Core\Security\StepUp
 */
interface ReAuthenticationServiceInterface
{
    /** @var int Default maximum authentication freshness threshold in seconds (10 minutes). */
    public const int DEFAULT_FRESHNESS_WINDOW = 600;

    /** @var int Default maximum MFA-only step-up freshness threshold in seconds (5 minutes). */
    public const int DEFAULT_MFA_STEPUP_WINDOW = 300;

    /**
     * Checks if the active session has recently authenticated within the freshness window.
     *
     * @param SessionInterface $session Active session instance.
     * @param int              $maxAgeSeconds Maximum permitted age in seconds.
     * @return bool True if session is fresh, false otherwise.
     */
    public function hasFreshAuth(SessionInterface $session, int $maxAgeSeconds = self::DEFAULT_FRESHNESS_WINDOW): bool;

    /**
     * Checks whether the session holds a fresh MFA-only step-up verification within the freshness window.
     *
     * @param SessionInterface $session       Active session instance.
     * @param int              $maxAgeSeconds Maximum permitted age in seconds.
     * @return bool True if session has fresh MFA verification, false otherwise.
     */
    public function hasFreshMfa(
        SessionInterface $session,
        int $maxAgeSeconds = self::DEFAULT_MFA_STEPUP_WINDOW
    ): bool;

    /**
     * Checks whether the user currently has at least one active enrolled MFA factor.
     *
     * @param int $userId User identifier.
     * @return bool True if user has active MFA enrollment, false otherwise.
     */
    public function hasActiveMfaForUser(int $userId): bool;

    /**
     * Marks the active session as freshly authenticated with the current timestamp.
     *
     * @param SessionInterface $session Active session instance.
     * @return void
     */
    public function markFreshAuth(SessionInterface $session): void;

    /**
     * Verifies user password and updates freshness timestamp if correct.
     *
     * @param int              $userId   User identifier.
     * @param string           $password Plaintext candidate password.
     * @param SessionInterface $session  Active session instance.
     * @return bool True if password is valid and freshness was updated, false otherwise.
     */
    public function verifyAndRefresh(int $userId, string $password, SessionInterface $session): bool;

    /**
     * Verifies user MFA code (TOTP or recovery code) and updates freshness timestamp if correct.
     *
     * @param int              $userId   User identifier.
     * @param string           $mfaCode  TOTP code or recovery code.
     * @param SessionInterface $session  Active session instance.
     * @return bool True if MFA code is valid and freshness was updated, false otherwise.
     */
    public function verifyMfaAndRefresh(int $userId, string $mfaCode, SessionInterface $session): bool;

    /**
     * Step-up elevation verifying MFA when a non-empty MFA code is provided (failing closed without
     * password fallback on MFA failure), or verifying password when no MFA code is supplied.
     *
     * @param int              $userId   User identifier.
     * @param SessionInterface $session  Active session instance.
     * @param string|null      $password Candidate password.
     * @param string|null      $mfaCode  Candidate MFA code.
     * @return bool True if elevated successfully, false otherwise.
     */
    public function verifyStepUp(
        int $userId,
        SessionInterface $session,
        ?string $password = null,
        ?string $mfaCode = null
    ): bool;

    /**
     * Checks remaining freshness seconds for active session.
     *
     * @param SessionInterface $session       Active session.
     * @param int              $maxAgeSeconds Maximum permitted age in seconds.
     * @return int Remaining seconds, 0 if expired or not authenticated.
     */
    public function getRemainingFreshSeconds(
        SessionInterface $session,
        int $maxAgeSeconds = self::DEFAULT_FRESHNESS_WINDOW
    ): int;

    /**
     * Drops sudo / elevated authentication state from session.
     *
     * @param SessionInterface $session Active session.
     * @return void
     */
    public function dropFreshAuth(SessionInterface $session): void;
}

