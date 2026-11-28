<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Csrf;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * CSRF Token Manager Contract.
 *
 * Defines methods for token generation, acquisition, validation, and renewal.
 *
 * @package App\Core\Security\Csrf
 */
interface CsrfTokenManagerInterface
{
    /**
     * Retrieves or generates current valid CSRF token.
     *
     * @return string Active CSRF token string.
     */
    public function getToken(): string;

    /**
     * Validates submitted token against active session token.
     *
     * @param string|null $token Submitted candidate token.
     * @return bool True if token matches securely, false otherwise.
     */
    public function validateToken(?string $token): bool;

    /**
     * Generates and returns a fresh CSRF token, invalidating the previous one.
     *
     * @return string Newly generated CSRF token.
     */
    public function regenerateToken(): string;
}
