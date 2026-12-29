<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Grid\Widget\Domain\Repository\GridTabsRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL implementation of GridTabsRepositoryInterface managing `*_core_grid_tab_records` and tab placements.
 */
final readonly class SqlGridTabsRepository implements GridTabsRepositoryInterface
{
    private const string TABLE_TABS = 'core_grid_tab_records';
    private const string TABLE_REL_GRID = 'core_relation_grid_records';
    private const string SQL_COL_IS_SHARED = ', `is_shared`';

    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function hasTabsStorage(string $tablePrefix): bool
    {
        return SqlTableSchemaHelper::hasColumn($this->pdo, $tablePrefix . self::TABLE_TABS, 'module_id');
    }

    public function hasRelationTabColumn(string $tablePrefix): bool
    {
        return SqlTableSchemaHelper::hasColumn($this->pdo, $tablePrefix . self::TABLE_REL_GRID, 'tab_id');
    }

    public function findActiveGridTabById(string $tablePrefix, int $tabId): ?array
    {
        $tabsTable = $tablePrefix . self::TABLE_TABS;
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tabsTable);
        if (!isset($cols['module_id'])) {
            return null;
        }
        $wanted = [
            'id', 'module_id', 'name', 'label', 'icon_class',
            'is_default', 'owner', 'created_by', 'is_shared', 'special_access',
        ];
        $present = array_values(array_filter($wanted, static fn(string $c): bool => isset($cols[$c])));
        $selectCols = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $present));
        $quoted = SqlIdentifierValidator::quote($tabsTable);
        $stmt = $this->pdo->prepare(
            "SELECT {$selectCols} FROM {$quoted} WHERE `id` = :id AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':id' => $tabId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function insertGridTab(string $tablePrefix, array $spec): array
    {
        $tabsTable = $tablePrefix . self::TABLE_TABS;
        $quoted = SqlIdentifierValidator::quote($tabsTable);
        $sortStmt = $this->pdo->prepare(
            "SELECT COALESCE(MAX(`sort_order`), 0) + 10 FROM {$quoted} WHERE `module_id` = :mid AND `owner` = :uid"
        );
        $sortStmt->execute([':mid' => $spec['module_id'], ':uid' => $spec['actor_user_id']]);
        $nextSort = max(10, (int) $sortStmt->fetchColumn());

        $hasSharedCol = SqlTableSchemaHelper::hasColumn($this->pdo, $tabsTable, 'is_shared');
        $sharedCol = $hasSharedCol ? self::SQL_COL_IS_SHARED : '';
        $sharedVal = $hasSharedCol ? ', :is_shared' : '';
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$quoted} (`module_id`, `name`, `label`, `icon_class`, `is_default`, `sort_order`, "
            . "`special_access`, `created_by`, `owner`{$sharedCol}) "
            . "VALUES (:mid, :name, :label, :icon, 0, :sort_order, 1, :uid, :owner{$sharedVal})"
        );
        $params = [
            ':mid' => $spec['module_id'],
            ':name' => $spec['slug'],
            ':label' => $spec['label'],
            ':icon' => $spec['icon_class'],
            ':sort_order' => $nextSort,
            ':uid' => $spec['actor_user_id'],
            ':owner' => $spec['actor_user_id'],
        ];
        if ($hasSharedCol) {
            $params[':is_shared'] = $spec['can_share'];
        }
        $stmt->execute($params);

        return [
            'id' => (int) $this->pdo->lastInsertId(),
            'sort_order' => $nextSort,
            'is_shared' => (bool) ($hasSharedCol ? $spec['can_share'] : 0),
        ];
    }

    public function updateGridTab(string $tablePrefix, int $tabId, string $label, string $iconClass): void
    {
        $quoted = SqlIdentifierValidator::quote($tablePrefix . self::TABLE_TABS);
        $stmt = $this->pdo->prepare("UPDATE {$quoted} SET `label` = :label, `icon_class` = :icon WHERE `id` = :id");
        $stmt->execute([':label' => $label, ':icon' => $iconClass, ':id' => $tabId]);
    }

    public function deleteGridTabAndUnassignWidgets(string $tablePrefix, int $tabId): void
    {
        $relTable = $tablePrefix . self::TABLE_REL_GRID;
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $relTable, 'tab_id')) {
            $quotedRel = SqlIdentifierValidator::quote($relTable);
            $this->pdo->prepare("UPDATE {$quotedRel} SET `tab_id` = NULL WHERE `tab_id` = :tid")
                ->execute([':tid' => $tabId]);
        }
        $quotedTabs = SqlIdentifierValidator::quote($tablePrefix . self::TABLE_TABS);
        $this->pdo->prepare("DELETE FROM {$quotedTabs} WHERE `id` = :id")->execute([':id' => $tabId]);
    }

    public function findRelationOwnershipRow(string $tablePrefix, int $relationId): ?array
    {
        $relTable = $tablePrefix . self::TABLE_REL_GRID;
        $quotedRel = SqlIdentifierValidator::quote($relTable);
        $privCols = (SqlTableSchemaHelper::hasColumn($this->pdo, $relTable, 'is_private') ? ', `is_private`' : '')
            . (SqlTableSchemaHelper::hasColumn($this->pdo, $relTable, 'is_shared') ? self::SQL_COL_IS_SHARED : '');
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `module_id`, `owner`, `created_by`{$privCols} FROM {$quotedRel} WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $relationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function assignRelationToTab(string $tablePrefix, int $relationId, ?int $targetTabId): void
    {
        $quotedRel = SqlIdentifierValidator::quote($tablePrefix . self::TABLE_REL_GRID);
        $this->pdo->prepare("UPDATE {$quotedRel} SET `tab_id` = :tid WHERE `id` = :id")
            ->execute([':tid' => $targetTabId, ':id' => $relationId]);
    }

    public function fetchAccessibleCustomTabRows(string $tablePrefix, int $moduleId, int $actorUserId): array
    {
        $tabsTable = $tablePrefix . self::TABLE_TABS;
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $tabsTable, 'module_id')) {
            return [];
        }
        try {
            $relTable = $tablePrefix . self::TABLE_REL_GRID;
            $hasRelTabId = SqlTableSchemaHelper::hasColumn($this->pdo, $relTable, 'tab_id');
            $visSql = $hasRelTabId ? $this->buildVisiblePlacementSqlClause($relTable, 'rg', ':uid_vis') : '';
            $qtTabs = SqlIdentifierValidator::quote($tabsTable);
            $qtRel = SqlIdentifierValidator::quote($relTable);
            $coSelect = ', ' . (new CoOwnerSnapshotColumn())->selectOrNull($this->pdo, $tabsTable, '`t`');
            $countExpr = $hasRelTabId
                ? "(SELECT COUNT(*) FROM {$qtRel} rg
                    WHERE rg.`tab_id` = t.`id` AND rg.`module_id` = t.`module_id` AND rg.`is_active` = 1{$visSql})"
                : '0';
            $sql = "SELECT t.`id`, t.`name`, t.`label`, t.`icon_class`, t.`owner`, t.`is_shared`, t.`is_default`"
                . "{$coSelect}, {$countExpr} AS `widget_count`
                   FROM {$qtTabs} t
                   WHERE t.`module_id` = :mid AND t.`special_access` = 1
                     AND (t.`owner` = :uid OR t.`is_shared` = 1 OR t.`is_default` = 1)
                   ORDER BY t.`sort_order` ASC, t.`id` ASC";
            $stmt = $this->pdo->prepare($sql);
            $bind = [':mid' => $moduleId, ':uid' => $actorUserId];
            if ($visSql !== '') {
                $bind[':uid_vis'] = $actorUserId;
            }
            $rows = [];
            if ($stmt !== false && $stmt->execute($bind)) {
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            }
        } catch (Exception $e) {
            error_log('[SqlGridTabsRepository] Error fetching custom tabs: ' . $e->getMessage());
            $rows = [];
        }

        /** @var list<array<string, mixed>> $rows */
        return $rows;
    }

    public function countPrimaryActiveWidgets(string $tablePrefix, int $moduleId, int $actorUserId): int
    {
        if ($moduleId <= 0) {
            return 0;
        }
        try {
            $relTable = $tablePrefix . self::TABLE_REL_GRID;
            $qtRel = SqlIdentifierValidator::quote($relTable);
            $tabClause = SqlTableSchemaHelper::hasColumn($this->pdo, $relTable, 'tab_id')
                ? ' AND (rg.`tab_id` IS NULL OR rg.`tab_id` = 0)'
                : '';
            $visSql = $this->buildVisiblePlacementSqlClause($relTable, 'rg');
            $stmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM {$qtRel} rg WHERE rg.`module_id` = :mod_id AND rg.`is_active` = 1"
                . "{$tabClause}{$visSql}"
            );
            $params = $visSql !== '' ? [':mod_id' => $moduleId, ':uid' => $actorUserId] : [':mod_id' => $moduleId];

            return ($stmt !== false && $stmt->execute($params)) ? (int) $stmt->fetchColumn() : 0;
        } catch (Exception $e) {
            error_log('[SqlGridTabsRepository] Error counting widgets: ' . $e->getMessage());

            return 0;
        }
    }

    private function buildVisiblePlacementSqlClause(string $relTable, string $alias, string $uidParam = ':uid'): string
    {
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $relTable, 'is_private')) {
            return " AND ({$alias}.`is_private` = 0 OR {$alias}.`owner` = {$uidParam})";
        }

        return SqlTableSchemaHelper::hasColumn($this->pdo, $relTable, 'owner')
            ? " AND ({$alias}.`owner` <= 1 OR {$alias}.`owner` = {$uidParam})"
            : '';
    }
}
