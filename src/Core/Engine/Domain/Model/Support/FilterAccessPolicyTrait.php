<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Trait providing shared permission and ownership evaluation for system and custom filters.
 *
 * @package App\Core\Engine\Domain\Model\Support
 */
trait FilterAccessPolicyTrait
{
    /**
     * Returns true if this is a custom, user-defined filter.
     *
     * @return bool True if custom.
     */
    public function isCustom(): bool
    {
        return !$this->isSystem;
    }

    /**
     * Checks whether the given user has permission to edit this filter.
     *
     * System filters are strictly read-only. Custom filters can be edited by authorized managers,
     * the direct owner, or assigned co-owners.
     *
     * @param int|null $userId    Authenticated user ID.
     * @param bool     $canManage Whether the authenticated actor has manage capability.
     * @return bool True if editing is permitted.
     */
    public function canEdit(?int $userId, bool $canManage = false): bool
    {
        if ($this->isSystem || $userId === null || $userId <= 0) {
            return false;
        }

        return $canManage || $this->owner === $userId || in_array($userId, $this->coOwners, true);
    }

    /**
     * Checks whether the given user has permission to delete this filter.
     *
     * @param int|null $userId    Authenticated user ID.
     * @param bool     $canManage Whether the authenticated actor has manage capability.
     * @return bool True if deletion is permitted.
     */
    public function canDelete(?int $userId, bool $canManage = false): bool
    {
        return $this->canEdit($userId, $canManage);
    }
}
