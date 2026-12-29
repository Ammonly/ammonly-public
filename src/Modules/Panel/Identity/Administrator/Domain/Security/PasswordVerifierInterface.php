<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Administrator\Domain\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain contract for password validation without framework binding.
 *
 * @package App\Modules\Panel\Identity\Administrator\Domain\Security
 */
interface PasswordVerifierInterface
{
    /**
     * Validates plain password against hashed value.
     *
     * @param string $plainPassword Plaintext password.
     * @param string $hash          Hashed password string.
     * @return bool True if valid.
     */
    public function validate(string $plainPassword, string $hash): bool;
}
