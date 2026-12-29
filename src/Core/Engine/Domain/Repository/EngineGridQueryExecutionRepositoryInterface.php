<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain contract executing pre-validated DataGrid, status-count, navigation, and owner-scope read queries.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface EngineGridQueryExecutionRepositoryInterface
{
    /**
     * Executes a pre-built SELECT statement and returns associative rows.
     *
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchAssocRows(string $sql, array $params = []): array;

    /**
     * Executes a pre-built SELECT statement and returns integer values from the first column.
     *
     * @param array<int|string, mixed> $params
     * @return list<int>
     */
    public function fetchIntColumnList(string $sql, array $params = []): array;

    /**
     * Executes a scalar count or 1-based position query and returns the integer value.
     *
     * @param array<int|string, mixed> $params
     */
    public function fetchIntScalar(string $sql, array $params = []): int;

    /**
     * Probes whether at least one row matches `$whereSql` in `$table` (returns `null` when probe fails).
     *
     * @param list<int|string> $bindings
     */
    public function probeMatchingRowExists(string $table, string $whereSql, array $bindings = []): ?bool;

    /**
     * Probes whether `$columnName` is selectable on `$tableName` (`SELECT col FROM tbl LIMIT 0`).
     */
    public function probeColumnSelectability(string $tableName, string $columnName): bool;
}
