<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Universal Record Co-Owner Relational Repository Contract.
 *
 * Manages M:M user co-ownership assignments across all system modules.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface RecordCoOwnerRepositoryInterface
{
    /**
     * Retrieves list of co-owner user IDs for a given module record.
     *
     * @param string $moduleName Module machine name.
     * @param int    $recordId   Target record ID.
     * @return array<int> List of user IDs.
     */
    public function findCoOwnerIds(string $moduleName, int $recordId): array;

    /**
     * Synchronizes co-owner user IDs for a module record (diff insert / delete).
     *
     * @param string     $moduleName Module machine name.
     * @param int        $recordId   Target record ID.
     * @param array<int> $userIds    Desired list of co-owner user IDs.
     */
    public function syncCoOwners(string $moduleName, int $recordId, array $userIds): void;

    /**
     * Synchronizes co-owner structures (organization units) for a module record (diff insert / delete).
     *
     * @param string     $moduleName   Module machine name.
     * @param int        $recordId     Target record ID.
     * @param array<int> $structureIds Desired list of co-owner structure IDs.
     */
    public function syncStructureCoOwners(string $moduleName, int $recordId, array $structureIds): void;

    /**
     * Adds single co-owner to a record.
     *
     * @param string $moduleName Module machine name.
     * @param int    $recordId   Target record ID.
     * @param int    $userId     User ID.
     */
    public function addCoOwner(string $moduleName, int $recordId, int $userId): void;

    /**
     * Removes single co-owner from a record.
     *
     * @param string $moduleName Module machine name.
     * @param int    $recordId   Target record ID.
     * @param int    $userId     User ID.
     */
    public function removeCoOwner(string $moduleName, int $recordId, int $userId): void;

    /**
     * Checks whether given user is a co-owner of the record.
     *
     * @param string $moduleName Module machine name.
     * @param int    $recordId   Target record ID.
     * @param int    $userId     User ID.
     * @return bool True if co-owner.
     */
    public function isCoOwner(string $moduleName, int $recordId, int $userId): bool;

    /**
     * Deletes all co-owner assignments for a deleted record.
     *
     * @param string $moduleName Module machine name.
     * @param int    $recordId   Target record ID.
     */
    public function deleteForRecord(string $moduleName, int $recordId): void;
}
