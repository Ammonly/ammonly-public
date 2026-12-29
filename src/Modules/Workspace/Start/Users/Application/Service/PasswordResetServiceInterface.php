<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Interface for OWASP ASVS & NIST SP 800-63B Compliant Password Reset Service.
 *
 * Enforces anti-enumeration semantics, cryptographically secure 256-bit token hashes,
 * strict 15-minute NTP-adjusted expiration windows, session termination, and multi-language emails.
 *
 * @package App\Modules\Workspace\Start\Users\Application\Service
 */
interface PasswordResetServiceInterface
{
    /**
     * Initiates password reset request for given username or email.
     *
     * Always returns success message to prevent user enumeration attacks.
     *
     * @param string $loginOrEmail User login identifier or registered email.
     * @param string $ipAddress Client IP address.
     * @param string $userAgent Client user agent string.
     * @param string $appBaseUrl Application base URL for link construction.
     * @param string $requestLocale Active user interface locale code (e.g. 'pl', 'en').
     * @return array{success: bool, message: string} Outcome response.
     */
    public function requestPasswordReset(
        string $loginOrEmail,
        string $ipAddress,
        string $userAgent,
        string $appBaseUrl,
        string $requestLocale = 'pl'
    ): array;

    /**
     * Validates cryptographic raw token against database hash and NTP expiration.
     *
     * @param string $rawToken Plaintext token from URL query parameter.
     * @return array{valid: bool, user_id?: int, email?: string, username?: string, error?: string} Validation outcome.
     */
    public function validateToken(string $rawToken): array;

    /**
     * Consumes valid token and securely updates user password.
     *
     * Enforces NIST password strength rules, marks token used, revokes active sessions,
     * and sends confirmation notification in user's preferred language.
     *
     * @param string $rawToken Plaintext token.
     * @param string $newPassword New password chosen by user.
     * @param string $ipAddress Client IP address.
     * @param string $userAgent Client user agent string.
     * @return array{success: bool, message: string} Operation result.
     */
    public function completePasswordReset(
        string $rawToken,
        string $newPassword,
        string $ipAddress,
        string $userAgent
    ): array;
}
