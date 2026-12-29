<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Domain\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain contract for password validation without framework binding.
 *
 * @package App\Modules\Workspace\Start\Users\User\Domain\Security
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
