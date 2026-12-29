<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for analytical widget GROUP BY queries, user metadata resolution, and user relation joins.
 */
interface WidgetAggregationQueryRepositoryInterface
{
    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function executeAggregationQuery(string $sql, array $params): array;

    public function resolveMaxFilterSeries(string $tableName, int $defaultCeiling): int;

    /**
     * @param list<string> $userIds
     * @return list<array<string, mixed>>
     */
    public function fetchUsersMetadataRows(string $usersTable, array $userIds): array;

    public function hasTableColumn(string $tableName, string $columnName): bool;

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getTableColumns(string $tableName): array;

    /**
     * @param list<int> $ids
     * @return array<string, string>
     */
    public function fetchLookupLabelMap(string $table, string $labelColumn, array $ids): array;
}
