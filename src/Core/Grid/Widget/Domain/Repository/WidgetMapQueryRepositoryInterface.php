<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for map point geo queries, IP-GeoIP joins, and process-rhythm security-scoped row queries.
 */
interface WidgetMapQueryRepositoryInterface
{
    public function isSqliteDriver(): bool;

    public function hasTableColumn(string $tableName, string $columnName): bool;

    public function isTableReadable(string $tableName): bool;

    /**
     * @param array<string, mixed> $bindings
     * @return list<array<string, mixed>>
     */
    public function executeMapPointQuery(string $sql, array $bindings, int $limit): array;

    /**
     * @param list<string> $selectColumns
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function queryScopedModuleRows(
        string $table,
        array $selectColumns,
        string $whereSql,
        array $params,
        int $limit,
    ): array;
}
