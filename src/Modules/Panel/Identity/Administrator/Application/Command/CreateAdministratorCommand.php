<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Administrator\Application\Command;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Command DTO for creating a new platform administrator.
 *
 * @package App\Modules\Panel\Identity\Administrator\Application\Command
 */
final readonly class CreateAdministratorCommand
{
    /**
     * CreateAdministratorCommand constructor.
     *
     * @param string $username      Unique username.
     * @param string $email         Unique email address.
     * @param string $plainPassword Plaintext initial password.
     * @param string $locale        Preferred UI language ('pl', 'en').
     * @param bool   $isSuperuser   Whether account holds superuser permissions.
     */
    public function __construct(
        public string $username,
        public string $email,
        public string $plainPassword,
        public string $locale = 'en',
        public bool $isSuperuser = false
    ) {
    }
}
