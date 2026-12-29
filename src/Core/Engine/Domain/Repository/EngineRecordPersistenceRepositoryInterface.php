<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain contract for low-level engine record CRUD and snapshot persistence operations.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface EngineRecordPersistenceRepositoryInterface
{
    /**
     * Inserts a normalized record row and returns the generated primary key ID.
     *
     * @param array<string, mixed> $rowData
     */
    public function insertRow(string $tableName, array $rowData): int;

    /**
     * Updates changed physical columns by primary key and optionally replicates to a secondary user table.
     *
     * @param array<string, array{old: mixed, new: mixed}> $physicalDiff
     */
    public function updateColumns(
        string $tableName,
        string $primaryKey,
        int $id,
        array $physicalDiff,
        ?string $replicateTable = null,
    ): void;

    /**
     * Updates `updated_at = CURRENT_TIMESTAMP` on the record row.
     */
    public function touchUpdatedAt(string $tableName, string $primaryKey, int $id): void;

    /**
     * Permanently deletes a record row by primary key.
     */
    public function deleteById(string $tableName, string $primaryKey, int $id): void;

    /**
     * Updates a record lifecycle status column (`special_access` or `record_status`) and optionally replicates.
     */
    public function updateStatus(
        string $tableName,
        string $primaryKey,
        string $statusColumn,
        int $id,
        int $newStatus,
        ?string $replicateTable = null,
    ): void;

    /**
     * Fetches a single record snapshot row by primary key and optional security parameters.
     *
     * @param array<string, mixed> $extraParams
     * @return array<string, mixed>|false
     */
    public function fetchSnapshotRow(
        string $sql,
        int $id,
        array $extraParams,
        string $moduleName,
    ): array|false;

    /**
     * Introspects physical table column names for dynamic snapshot projection.
     *
     * @return list<string>
     */
    public function introspectColumnNames(string $tableName): array;
}
