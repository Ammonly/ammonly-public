<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for atomic structure and user ownership reassignment mutations.
 *
 * @package App\Modules\Panel\Identity\Structure\Domain\Repository
 */
interface StructureReassignmentRepositoryInterface
{
    /**
     * Returns an instance scoped to the specified tier table prefix.
     */
    public function forPrefix(string $prefix): self;

    /**
     * Executes a callback inside an atomic transaction when not already inside one.
     *
     * @param callable(): void $operation
     */
    public function executeInTransaction(callable $operation): void;

    /**
     * Reparents direct child structure units from `$sourceStructureId` to `$targetStructureId`.
     */
    public function reparentChildStructures(int $sourceStructureId, int $targetStructureId): void;

    /**
     * Reassigns co-owner records owned by `$sourceStructureId` to `$targetStructureId` and removes duplicates.
     */
    public function reassignStructureCoOwners(int $sourceStructureId, int $targetStructureId): void;

    /**
     * Reassigns `owner` across all active module tables where `owner_type = 'structure'`.
     */
    public function reassignModuleRecordsFromStructure(int $sourceStructureId, int $targetStructureId): void;

    /**
     * Checks whether the target user exists and is available (`special_access = 1`) when column exists.
     */
    public function isTargetUserAvailable(int $targetUserId): bool;

    /**
     * Counts all records owned by `$userId` across active module tables in the tier.
     */
    public function countUserOwnedRecords(int $userId): int;

    /**
     * Reassigns `owner` from `$sourceUserId` to `$targetUserId` across active module tables.
     */
    public function reassignUserOwnedModuleRecords(int $sourceUserId, int $targetUserId): void;

    /**
     * Reassigns user co-ownership records from `$sourceUserId` to `$targetUserId` and removes duplicates.
     */
    public function reassignUserCoOwners(int $sourceUserId, int $targetUserId): void;

    /**
     * Soft-deletes (`special_access = 3`, `status = 'inactive'`) the source user record when present.
     */
    public function markUserDeleted(int $sourceUserId): void;
}
