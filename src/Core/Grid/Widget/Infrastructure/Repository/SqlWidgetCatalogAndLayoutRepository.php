<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Grid\Widget\Domain\Repository\WidgetCatalogAndLayoutRepositoryInterface;
use App\Core\Tier\Application\Service\LocalHostingTierResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * SQL implementation of WidgetCatalogAndLayoutRepositoryInterface for catalog, batch filters, and layout state.
 */
final readonly class SqlWidgetCatalogAndLayoutRepository implements WidgetCatalogAndLayoutRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function updateDatabasePositions(string $tablePrefix, array $items): void
    {
        $table = SqlIdentifierValidator::quote($tablePrefix . 'core_relation_grid_records');
        $stmt = $this->pdo->prepare(
            "UPDATE {$table} SET `pos_x` = :pos_x, `pos_y` = :pos_y, `width` = :width, `height` = :height "
            . 'WHERE `id` = :id'
        );
        foreach ($items as $item) {
            if (isset($item['relation_id'], $item['x'], $item['y'], $item['w'], $item['h'])) {
                $stmt->execute([
                    ':id' => (int) $item['relation_id'],
                    ':pos_x' => (int) $item['x'],
                    ':pos_y' => (int) $item['y'],
                    ':width' => (int) $item['w'],
                    ':height' => (int) $item['h'],
                ]);
            }
        }
    }

    public function fetchActiveCatalogWidgetRows(string $tablePrefix): array
    {
        $widgetTable = $tablePrefix . 'core_widget_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $widgetTable);
        $extraCols = (isset($cols['target_tier']) ? ', `target_tier`' : '')
            . (isset($cols['allowed_modules']) ? ', `allowed_modules`' : '');
        $sql = 'SELECT `id`, `name`, `label`, `category`, `handler_class`, `default_w`, `default_h`, '
            . "`min_w`, `max_w`, `min_h`, `max_h`, `description`, `default_params`{$extraCols} "
            . "FROM `{$widgetTable}` WHERE `is_active` = 1 AND `special_access` = 1 ORDER BY `id` ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function fetchPlacedWidgetIdsForModule(string $tablePrefix, int $moduleId): array
    {
        $sql = "SELECT DISTINCT r.`widget_id` FROM `{$tablePrefix}core_relation_grid_records` r "
            . 'WHERE r.`module_id` = :mod_id';
        $relStmt = $this->pdo->prepare($sql);
        $relStmt->execute([':mod_id' => $moduleId]);
        /** @var list<int|string> $relRows */
        $relRows = $relStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

        return array_map('intval', $relRows);
    }

    public function fetchModuleFilterRowsBatch(string $tablePrefix, array $moduleIds): ?array
    {
        $safePrefix = SqlIdentifierValidator::assertIdentifier($tablePrefix, 'table_prefix');
        $filterTable = $safePrefix . 'core_filter_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $filterTable);
        if (!isset($cols['id'], $cols['module_id'], $cols['name'])) {
            return null;
        }
        $rows = [];
        if ($moduleIds !== []) {
            $rows = $this->executeFilterBatchQuery($filterTable, $cols, $moduleIds);
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $cols
     * @param list<int> $moduleIds
     * @return list<array<string, mixed>>
     */
    private function executeFilterBatchQuery(string $filterTable, array $cols, array $moduleIds): array
    {
        $safeTable = SqlIdentifierValidator::quote($filterTable);
        $selectCols = $this->buildSafeFilterSelectCols($filterTable, $safeTable, $cols);
        $placeholders = implode(', ', array_fill(0, count($moduleIds), '?'));
        $whereParts = ["`module_id` IN ({$placeholders})"];
        if (isset($cols['special_access'])) {
            $whereParts[] = '`special_access` = 1';
        }
        $orderParts = [];
        if (isset($cols['is_default'])) {
            $orderParts[] = '`is_default` DESC';
        }
        if (isset($cols['is_system'])) {
            $orderParts[] = '`is_system` DESC';
        }
        $orderParts[] = isset($cols['label']) ? '`label` ASC' : '`id` ASC';

        try {
            $sql = sprintf(
                'SELECT %s FROM %s WHERE %s ORDER BY %s',
                $selectCols,
                $safeTable,
                implode(' AND ', $whereParts),
                implode(', ', $orderParts)
            );
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($moduleIds);

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Exception $e) {
            error_log('[SqlWidgetCatalogAndLayoutRepository] Batch filter query failed: ' . $e->getMessage());

            return [];
        }
    }

    public function findRelationWidgetRow(string $tablePrefix, int $relationId): ?array
    {
        $relTable = $tablePrefix . 'core_relation_grid_records';
        $widgetTable = $tablePrefix . 'core_widget_records';
        $relExtra = '';
        foreach (['owner', 'is_private', 'is_shared', 'shared_with', 'special_access'] as $col) {
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $relTable, $col)) {
                $relExtra .= ", r.`{$col}`";
            }
        }
        $wSysCol = SqlTableSchemaHelper::hasColumn($this->pdo, $widgetTable, 'is_system') ? ', w.`is_system`' : '';
        $stmt = $this->pdo->prepare(
            "SELECT r.`id`, r.`widget_params`{$relExtra}, w.`category`, w.`name` AS `widget_name`, "
            . "w.`handler_class`{$wSysCol} "
            . "FROM `{$relTable}` r LEFT JOIN `{$widgetTable}` w ON w.`id` = r.`widget_id` "
            . 'WHERE r.`id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $relationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findUserLayoutPreferenceOverride(
        string $tablePrefix,
        int $actorTierId,
        int $actorUserId,
        int $relationId,
    ): ?array {
        if ($actorUserId <= 0) {
            return null;
        }
        try {
            $actorTier = AppTier::tryFromTierId($actorTierId);
            $dataTier = AppTier::tryFromPrefix($tablePrefix);
            $isCrossTier = $actorTier !== null && $dataTier !== null && $actorTier !== $dataTier
                && LocalHostingTierResolver::isLocallyHosted(
                    $actorTier,
                    $this->pdo,
                    'core_user_preference_records'
                );
            $prefTable = ($isCrossTier ? $actorTier->prefix() : $tablePrefix) . 'core_user_preference_records';
            $sql = "SELECT `preference_value` FROM `{$prefTable}` "
                . "WHERE `user_id` = :user_id AND `preference_key` IN ('grid_widgets_layout', 'grid_layout') ";
            $bindings = [':user_id' => $actorUserId];
            if ($isCrossTier && isset(SqlTableSchemaHelper::getTableColumns($this->pdo, $prefTable)['module_name'])) {
                $sql .= 'AND `module_name` LIKE :tier_mod_prefix ';
                $bindings[':tier_mod_prefix'] = $dataTier->value . ':%';
            }
            $sql .= 'ORDER BY `id` DESC LIMIT 1';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($bindings);
            $prefRow = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($prefRow) && !empty($prefRow['preference_value'])) {
                $prefVal = json_decode((string) $prefRow['preference_value'], true);
                $override = is_array($prefVal) ? ($prefVal['widget_params'][$relationId] ?? null) : null;

                return is_array($override) ? $override : null;
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return null;
    }

    /**
     * @param array<string, mixed> $cols
     */
    private function buildSafeFilterSelectCols(string $filterTable, string $safeTable, array $cols): string
    {
        $wanted = [
            'id', 'module_id', 'name', 'label', 'is_default', 'is_system',
            'scope', 'owner', 'created_by', 'special_access',
        ];
        $present = array_values(array_filter($wanted, static fn(string $c): bool => isset($cols[$c])));
        $exprs = array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $present);
        $exprs[] = (new CoOwnerSnapshotColumn())->selectOrNull($this->pdo, $filterTable, $safeTable);

        return implode(', ', $exprs);
    }
}
