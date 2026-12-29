<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Grid\Widget\Domain\Repository\WidgetAggregationQueryRepositoryInterface;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use Exception;
use PDO;

/**
 * SQL implementation of WidgetAggregationQueryRepositoryInterface for analytical charts and relation joins.
 */
final readonly class SqlWidgetAggregationQueryRepository implements WidgetAggregationQueryRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function executeAggregationQuery(string $sql, array $params): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return (array) $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function resolveMaxFilterSeries(string $tableName, int $defaultCeiling): int
    {
        return RuntimeSettingResolver::getInt(
            'widget.max_filter_series',
            $this->pdo,
            TierRegistry::extractTablePrefix($tableName),
            $defaultCeiling
        );
    }

    public function fetchUsersMetadataRows(string $usersTable, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        try {
            $quotedTable = SqlIdentifierValidator::quote($usersTable);
            $placeholders = implode(',', array_fill(0, count($userIds), '?'));
            $sql = 'SELECT `id`, `avatar_url`, `initials`, `first_name`, `last_name`, `username` '
                . "FROM {$quotedTable} WHERE `id` IN ({$placeholders})";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($userIds);

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Exception $e) {
            error_log('[SqlWidgetAggregationQueryRepository] probe failed: ' . $e->getMessage());

            return [];
        }
    }

    public function hasTableColumn(string $tableName, string $columnName): bool
    {
        return SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, $columnName);
    }

    public function getTableColumns(string $tableName): array
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
    }

    public function fetchLookupLabelMap(string $table, string $labelColumn, array $ids): array
    {
        if ($ids === [] || !SqlTableSchemaHelper::hasColumn($this->pdo, $table, $labelColumn)) {
            return [];
        }

        $quotedTable = SqlIdentifierValidator::quote($table);
        $quotedCol = SqlIdentifierValidator::quote($labelColumn);
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT `id`, {$quotedCol} AS `lbl` FROM {$quotedTable} WHERE `id` IN ({$placeholders})"
        );
        $stmt->execute($ids);
        /** @var list<array{id: int|string, lbl: string}> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['id']] = (string) $row['lbl'];
        }

        return $map;
    }
}
