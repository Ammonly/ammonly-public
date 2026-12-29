<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Structure Reassignment Contract Interface.
 *
 * @package App\Modules\Panel\Identity\Structure\Application\Service
 */
interface StructureReassignmentServiceInterface
{
    /**
     * Checks whether a structure node can be safely deleted without reassignment.
     *
     * @param int $structureId Structure node ID.
     * @return array{can_delete: bool, record_count: int, user_count: int, child_count: int}
     */
    public function canDeleteStructure(int $structureId): array;

    /**
     * Reassigns all dependencies of a structure node to target node and deletes the source.
     *
     * @param int $sourceStructureId Source structure node ID to delete.
     * @param int $targetStructureId Target structure node ID to receive dependencies.
     */
    public function reassignAndRemoveStructure(int $sourceStructureId, int $targetStructureId): void;

    /**
     * Checks whether a user can be safely deleted without reassignment.
     *
     * @param int $userId Target user ID.
     * @return array{can_delete: bool, record_count: int}
     */
    public function canDeleteUser(int $userId): array;

    /**
     * Reassigns all records owned by user to target user and removes user assignments.
     *
     * @param int $sourceUserId Source user ID.
     * @param int $targetUserId Target user ID to receive records.
     */
    public function reassignAndRemoveUser(int $sourceUserId, int $targetUserId): void;
}
