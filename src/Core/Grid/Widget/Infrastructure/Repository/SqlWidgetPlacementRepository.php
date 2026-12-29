<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Grid\Widget\Domain\Repository\WidgetPlacementRepositoryInterface;
use PDO;

/**
 * SQL implementation of WidgetPlacementRepositoryInterface managing runtime widget placements.
 */
final readonly class SqlWidgetPlacementRepository implements WidgetPlacementRepositoryInterface
{
    private const string TABLE_WIDGET_RECORDS = 'core_widget_records';
    private const string TABLE_RELATION_GRID = 'core_relation_grid_records';

    public function __construct(
        private PDO $pdo,
        private string $tablePrefix,
    ) {
    }

    public function findActiveCatalogWidgetById(int $catalogWidgetId): ?array
    {
        $widgetTable = $this->quotedWidgetTable();
        $catStmt = $this->pdo->prepare(
            "SELECT `id`, `name`, `label`, `category`, `handler_class`, `default_w`, `default_h`, "
            . "`description`, `default_params` FROM {$widgetTable} "
            . 'WHERE `id` = :id AND `is_active` = 1 AND `special_access` = 1 LIMIT 1'
        );
        $catStmt->execute([':id' => $catalogWidgetId]);
        $row = $catStmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function insertCustomWidgetRecord(array $def, int $width, int $height, int $userId): int
    {
        $widgetTable = $this->quotedWidgetTable();
        $widgetStmt = $this->pdo->prepare(
            "INSERT INTO {$widgetTable} "
            . '(`name`, `label`, `category`, `handler_class`, `default_w`, `default_h`, `min_w`, `max_w`, '
            . '`min_h`, `max_h`, `is_resizable`, `is_movable`, `is_active`, `is_system`, `description`, '
            . '`default_params`, `special_access`, `created_by`, `owner`) '
            . 'VALUES (:name, :label, :category, :handler_class, :default_w, :default_h, 3, 12, 3, 12, '
            . '1, 1, 1, 0, :description, :default_params, 1, :created_by, :owner)'
        );
        $widgetStmt->execute([
            ':name' => (string) $def['unique_widget_name'],
            ':label' => (string) $def['label'],
            ':category' => (string) $def['category'],
            ':handler_class' => (string) $def['handler_class'],
            ':default_w' => $width,
            ':default_h' => $height,
            ':description' => (string) $def['description'],
            ':default_params' => (string) $def['params_json'],
            ':created_by' => $userId,
            ':owner' => $userId,
        ]);

        $widgetId = (int) $this->pdo->lastInsertId();
        if ($widgetId === 0) {
            $checkStmt = $this->pdo->prepare("SELECT `id` FROM {$widgetTable} WHERE `name` = :name");
            $checkStmt->execute([':name' => (string) $def['unique_widget_name']]);
            $widgetId = (int) $checkStmt->fetchColumn();
        }

        return $widgetId;
    }

    public function insertRelationGridRecord(
        string $uniqueName,
        int $moduleId,
        int $widgetId,
        array $placement,
        array $def,
        int $userId,
        ?int $tabId = null,
    ): int {
        $relRawTable = $this->tablePrefix . self::TABLE_RELATION_GRID;
        $relTable = $this->quotedRelationTable();
        $hasTabCol = SqlTableSchemaHelper::hasColumn($this->pdo, $relRawTable, 'tab_id');
        $hasPrivCol = SqlTableSchemaHelper::hasColumn($this->pdo, $relRawTable, 'is_private');
        $hasSharedCol = SqlTableSchemaHelper::hasColumn($this->pdo, $relRawTable, 'is_shared');
        $effectiveTabId = ($hasTabCol && $tabId !== null && $tabId > 0) ? $tabId : null;
        $extraCols = ($hasTabCol ? ', `tab_id`' : '')
            . ($hasPrivCol ? ', `is_private`' : '')
            . ($hasSharedCol ? ', `is_shared`' : '');
        $extraVals = ($hasTabCol ? ', :tab_id' : '')
            . ($hasPrivCol ? ', 1' : '')
            . ($hasSharedCol ? ', 0' : '');
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$relTable} "
            . '(`name`, `label`, `module_id`, `widget_id`, `pos_x`, `pos_y`, `width`, `height`, `is_locked`, '
            . "`widget_params`, `is_active`, `sort_order`, `special_access`, `created_by`, `owner`{$extraCols}) "
            . 'VALUES (:name, :label, :module_id, :widget_id, :pos_x, :pos_y, :width, :height, 0, '
            . ":widget_params, 1, 10, 1, :created_by, :owner{$extraVals})"
        );
        $params = [
            ':name' => $uniqueName,
            ':label' => (string) $def['label'],
            ':module_id' => $moduleId,
            ':widget_id' => $widgetId,
            ':pos_x' => 0,
            ':pos_y' => $placement['pos_y'],
            ':width' => $placement['width'],
            ':height' => $placement['height'],
            ':widget_params' => (string) $def['params_json'],
            ':created_by' => $userId,
            ':owner' => $userId,
        ];
        if ($hasTabCol) {
            $params[':tab_id'] = $effectiveTabId;
        }
        $stmt->execute($params);

        $newRelationId = (int) $this->pdo->lastInsertId();
        if ($newRelationId === 0) {
            $checkStmt = $this->pdo->prepare("SELECT `id` FROM {$relTable} WHERE `name` = :name");
            $checkStmt->execute([':name' => $uniqueName]);
            $newRelationId = (int) $checkStmt->fetchColumn();
        }

        return $newRelationId;
    }

    public function resolveNextGridstackY(int $moduleId): int
    {
        $relTable = $this->quotedRelationTable();
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(MAX(`pos_y` + `height`), 0) AS `max_y` FROM {$relTable} WHERE `module_id` = :module_id"
        );
        $stmt->execute([':module_id' => $moduleId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? (int) ($row['max_y'] ?? 0) : 0;
    }

    public function findPlacementOwnershipRow(int $relationId): ?array
    {
        $relRaw = $this->tablePrefix . self::TABLE_RELATION_GRID;
        $relTable = $this->quotedRelationTable();
        $privCols = (SqlTableSchemaHelper::hasColumn($this->pdo, $relRaw, 'is_private') ? ', `is_private`' : '')
            . (SqlTableSchemaHelper::hasColumn($this->pdo, $relRaw, 'is_shared') ? ', `is_shared`' : '');
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `module_id`, `widget_id`, `owner`, `created_by`{$privCols} "
            . "FROM {$relTable} WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $relationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function deletePlacementAndCustomWidget(int $relationId, int $widgetId): void
    {
        $relTable = $this->quotedRelationTable();
        $widgetTable = $this->quotedWidgetTable();
        $wStmt = $this->pdo->prepare("SELECT `is_system` FROM {$widgetTable} WHERE `id` = :id");
        $wStmt->execute([':id' => $widgetId]);
        $wRow = $wStmt->fetch(PDO::FETCH_ASSOC);
        $isSystem = is_array($wRow) ? (int) ($wRow['is_system'] ?? 1) : 1;

        $this->pdo->prepare("DELETE FROM {$relTable} WHERE `id` = :id")->execute([':id' => $relationId]);
        if ($isSystem === 0) {
            $this->pdo->prepare("DELETE FROM {$widgetTable} WHERE `id` = :id")->execute([':id' => $widgetId]);
        }
    }

    public function hidePlacement(int $relationId): void
    {
        $relTable = $this->quotedRelationTable();
        $this->pdo->prepare("UPDATE {$relTable} SET `is_active` = 0 WHERE `id` = :id")
            ->execute([':id' => $relationId]);
    }

    public function findRestorablePlacementRow(int $relationId): ?array
    {
        $relTable = $this->quotedRelationTable();
        $widgetTable = $this->quotedWidgetTable();
        $relRaw = $this->tablePrefix . self::TABLE_RELATION_GRID;
        $privCols = (SqlTableSchemaHelper::hasColumn($this->pdo, $relRaw, 'is_private') ? ', r.`is_private`' : '')
            . (SqlTableSchemaHelper::hasColumn($this->pdo, $relRaw, 'is_shared') ? ', r.`is_shared`' : '');
        $stmt = $this->pdo->prepare(
            "SELECT r.`id`, r.`name`, r.`label`, r.`module_id`, r.`widget_id`, "
            . "r.`pos_x`, r.`pos_y`, r.`width`, r.`height`, r.`widget_params`, "
            . "r.`created_by`, r.`owner`{$privCols}, "
            . 'w.`name` AS `widget_name`, w.`category`, w.`description`, w.`handler_class` '
            . "FROM {$relTable} r LEFT JOIN {$widgetTable} w ON w.`id` = r.`widget_id` "
            . 'WHERE r.`id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $relationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function activateRestoredPlacement(int $relationId, int $nextY): void
    {
        $relTable = $this->quotedRelationTable();
        $this->pdo->prepare("UPDATE {$relTable} SET `is_active` = 1, `pos_y` = :pos_y WHERE `id` = :id")
            ->execute([':pos_y' => $nextY, ':id' => $relationId]);
    }

    public function fetchHiddenWidgetRows(int $moduleId, int $actorUserId, bool $canViewAll): array
    {
        $rawRelTable = $this->tablePrefix . self::TABLE_RELATION_GRID;
        $relTable = $this->quotedRelationTable();
        $widgetTable = $this->quotedWidgetTable();
        $hasPriv = SqlTableSchemaHelper::hasColumn($this->pdo, $rawRelTable, 'is_private');
        $sql = "SELECT r.`id`, r.`name`, r.`label`, r.`module_id`, r.`widget_id`, "
            . 'r.`pos_x`, r.`pos_y`, r.`width`, r.`height`, r.`widget_params`, r.`created_by`, r.`owner`, '
            . 'w.`name` AS `widget_name`, w.`category`, w.`description`, w.`handler_class` '
            . "FROM {$relTable} r LEFT JOIN {$widgetTable} w ON w.`id` = r.`widget_id` "
            . 'WHERE r.`module_id` = :module_id AND r.`is_active` = 0';

        $params = [':module_id' => $moduleId];
        if (!$canViewAll) {
            $sql .= ' AND r.`owner` = :owner_id_own';
            $params[':owner_id_own'] = $actorUserId;
        } elseif ($hasPriv) {
            $sql .= ' AND (r.`is_private` = 0 OR r.`owner` = :owner_id_priv)';
            $params[':owner_id_priv'] = $actorUserId;
        } else {
            $sql .= ' AND (r.`owner` <= 1 OR r.`owner` = :owner_id_legacy)';
            $params[':owner_id_legacy'] = $actorUserId;
        }
        $sql .= ' ORDER BY r.`id` DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return array_values($rows);
    }

    private function quotedWidgetTable(): string
    {
        return SqlIdentifierValidator::quote($this->tablePrefix . self::TABLE_WIDGET_RECORDS);
    }

    private function quotedRelationTable(): string
    {
        return SqlIdentifierValidator::quote($this->tablePrefix . self::TABLE_RELATION_GRID);
    }
}
