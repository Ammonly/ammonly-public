<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Structure Membership Repository Domain Contract.
 *
 * Manages M:N assignments between users and organizational structure nodes.
 *
 * @package App\Modules\Panel\Identity\Structure\Domain\Repository
 */
interface StructureMembershipRepositoryInterface
{
    /**
     * Gets all structure node IDs assigned to a specific user.
     *
     * @param int $userId Target user ID.
     * @return array<int, int> List of structure node IDs.
     */
    public function getUserStructureIds(int $userId): array;

    /**
     * Gets all user IDs assigned to a specific structure node.
     *
     * @param int $structureId Structure node ID.
     * @return array<int, int> List of user IDs.
     */
    public function getStructureUserIds(int $structureId): array;

    /**
     * Gets assigned users details for a structure node (id, full_name, email).
     *
     * @param int $structureId Structure node ID.
     * @return array<int, array<string, mixed>> List of user records.
     */
    public function getStructureUsers(int $structureId): array;

    /**
     * Counts how many users are assigned to a specific structure node.
     *
     * @param int $structureId Structure node ID.
     * @return int Assigned users count.
     */
    public function countUsersInStructure(int $structureId): int;

    /**
     * Assigns a user to a structure node.
     *
     * @param int $userId User ID.
     * @param int $structureId Structure node ID.
     * @return void
     */
    public function assignUser(int $userId, int $structureId): void;

    /**
     * Removes assignment between user and structure node.
     *
     * @param int $userId User ID.
     * @param int $structureId Structure node ID.
     * @return void
     */
    public function removeUser(int $userId, int $structureId): void;

    /**
     * Synchronizes all structure assignments for a given user.
     *
     * @param int $userId User ID.
     * @param array<int, int> $structureIds Target structure IDs list.
     * @return void
     */
    public function syncUserStructures(int $userId, array $structureIds): void;

    /**
     * Synchronizes all user assignments for a given structure node.
     *
     * @param int $structureId Structure node ID.
     * @param array<int, int> $userIds Target user IDs list.
     * @return void
     */
    public function syncStructureUsers(int $structureId, array $userIds): void;
}
