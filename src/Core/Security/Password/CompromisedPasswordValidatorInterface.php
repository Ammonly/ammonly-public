<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Password;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Compromised Password Validator Interface.
 *
 * Enforces NIST SP 800-63B §5.1.1.2 and OWASP ASVS v5 V2.1.7 controls requiring passwords
 * to be verified against lists of breached credentials.
 *
 * @package App\Core\Security\Password
 */
interface CompromisedPasswordValidatorInterface
{
    /**
     * Checks whether the given plain password appears in a list of compromised passwords.
     *
     * @param string $password Plaintext password candidate.
     * @return bool True if password is known to be compromised, false otherwise.
     */
    public function isCompromised(string $password): bool;
}
