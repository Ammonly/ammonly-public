<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Identity of the user account owning an API key.
 *
 * Requests authenticated with an API key act on behalf of this owner (rule AUTH-03): the key can never
 * grant more privileges than its owner has, and keys of inactive owners are rejected.
 *
 * @package App\Core\Api\Domain\Model
 */
final readonly class ApiKeyOwner
{
    /**
     * ApiKeyOwner constructor.
     *
     * @param int      $id          Owner user identifier.
     * @param string   $username    Owner login name.
     * @param string   $email       Owner e-mail address.
     * @param bool     $isSuperuser Whether the owner holds superuser privileges.
     * @param bool     $isActive    Whether the owner account is active.
     * @param int|null $profileId   Functional profile assigned to the owner.
     */
    public function __construct(
        public int $id,
        public string $username,
        public string $email,
        public bool $isSuperuser,
        public bool $isActive,
        public ?int $profileId = null,
    ) {
    }

    /**
     * Checks whether requests may be executed on behalf of this owner.
     */
    public function canAuthenticate(): bool
    {
        return $this->id > 0 && $this->isActive;
    }
}
