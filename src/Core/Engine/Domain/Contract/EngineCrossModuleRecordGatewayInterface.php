<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pack-availability-safe cross-module record gateway contract.
 *
 * Allows Application services to inspect and update physical module tables across optional module
 * packs without coupling to raw PDO queries or failing when an optional pack table is not installed.
 *
 * @package App\Core\Engine\Domain\Contract
 */
interface EngineCrossModuleRecordGatewayInterface
{
    /**
     * Checks whether the physical table exists in the active tier schema.
     */
    public function hasTable(string $tableName): bool;

    /**
     * Checks whether a specific physical column exists on the given table.
     */
    public function hasColumn(string $tableName, string $columnName): bool;

    /**
     * Checks whether a record exists by primary key (honoring `special_access = 1` when `$requireAvailable` is true).
     */
    public function recordExists(
        string $tableName,
        int $recordId,
        bool $requireAvailable = true,
        string $primaryKey = 'id',
    ): bool;

    /**
     * Reads a single record's security columns plus requested existing physical `$columns`.
     *
     * @param list<string> $columns Additional physical column names to project when present on `$tableName`.
     * @return array<string, mixed>|null Null when table is absent, identifier is invalid, or record is missing.
     */
    public function findRecordById(
        string $tableName,
        int $recordId,
        array $columns = [],
        string $primaryKey = 'id',
    ): ?array;

    /**
     * Reads multiple records in batched `IN (...)` queries keyed by integer primary key.
     *
     * @param array<int|string, int|string> $recordIds
     * @param list<string>                  $columns
     * @return array<int, array<string, mixed>>
     */
    public function findRecordsByIds(
        string $tableName,
        array $recordIds,
        array $columns = [],
        string $primaryKey = 'id',
    ): array;

    /**
     * Queries records matching equality / `IN (...)` / `IS NULL` criteria on existing physical columns.
     *
     * Returns `[]` safely if the table does not exist or any criterion references a non-existent column.
     *
     * @param array<string, int|float|string|bool|list<int|string>|null> $criteria
     * @param list<string>                                               $columns
     * @return list<array<string, mixed>>
     */
    public function findRecordsWhere(
        string $tableName,
        array $criteria,
        array $columns = [],
        int $limit = 100,
        string $orderByColumn = 'id',
        string $orderDirection = 'ASC',
    ): array;

    /**
     * Updates existing physical columns on a single record by primary key.
     *
     * Ignores unknown/uninstalled columns safely and returns `false` when the table is absent or no valid columns
     * remain to update.
     *
     * @param array<string, int|float|string|bool|null> $columnValues
     */
    public function updateRecordColumns(
        string $tableName,
        int $recordId,
        array $columnValues,
        string $primaryKey = 'id',
    ): bool;
}
