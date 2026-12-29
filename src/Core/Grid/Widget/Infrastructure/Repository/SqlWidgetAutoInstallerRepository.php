<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Grid\Widget\Domain\Repository\WidgetAutoInstallerRepositoryInterface;
use Exception;
use PDO;
use PDOException;

/**
 * SQL implementation of WidgetAutoInstallerRepositoryInterface using SqlTableSchemaHelper for schema checks.
 */
final readonly class SqlWidgetAutoInstallerRepository implements WidgetAutoInstallerRepositoryInterface
{
    private const string TABLE_RELATION_GRID = 'core_relation_grid_records';
    private const string TABLE_WIDGET_RECORDS = 'core_widget_records';
    private const string TABLE_MODULE_RECORDS = 'core_module_records';

    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function detectAvailableWidgetTablePrefix(string $tierPrefix, string $panelPrefix): string
    {
        try {
            $stmt = $this->pdo->query("SELECT 1 FROM `{$tierPrefix}" . self::TABLE_WIDGET_RECORDS . '` LIMIT 1');
            if ($stmt !== false) {
                return $tierPrefix;
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        try {
            $stmt = $this->pdo->query("SELECT 1 FROM `{$panelPrefix}" . self::TABLE_WIDGET_RECORDS . '` LIMIT 1');
            if ($stmt !== false) {
                return $panelPrefix;
            }
        } catch (PDOException $e) {
            error_log($e->getMessage());
        }

        return $tierPrefix;
    }

    public function findModuleAvailabilityRow(string $prefix, string $sourceModule): ?array
    {
        $table = $prefix . self::TABLE_MODULE_RECORDS;
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $pmSelect = isset($cols['is_panel_managed']) ? ', `is_panel_managed`' : '';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `is_active`, `allowed_hosts`{$pmSelect} FROM `{$table}` WHERE `name` = :name LIMIT 1"
        );
        $stmt->execute([':name' => $sourceModule]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function isModuleRecordPresent(string $prefix, string $sourceModule): bool
    {
        $table = $prefix . self::TABLE_MODULE_RECORDS;
        try {
            $stmt = $this->pdo->prepare("SELECT `id` FROM `{$table}` WHERE `name` = :name LIMIT 1");
            $stmt->execute([':name' => $sourceModule]);

            return $stmt->fetchColumn() !== false;
        } catch (Exception $e) {
            error_log('[SqlWidgetAutoInstallerRepository] Module presence check error: ' . $e->getMessage());

            return false;
        }
    }

    public function upsertWidgetCatalogRecord(string $prefix, array $config, int $systemUserId): int
    {
        $table = $prefix . self::TABLE_WIDGET_RECORDS;
        $idStmt = $this->pdo->prepare("SELECT `id` FROM `{$table}` WHERE `name` = :name LIMIT 1");
        $idStmt->execute([':name' => (string) $config['name']]);
        $existingId = $idStmt->fetchColumn();

        $defaultParams = (array) ($config['default_params'] ?? []);
        $sourceModule = (string) ($config['source_module'] ?? '');
        if ($sourceModule !== '' && empty($defaultParams['source_module'])) {
            $defaultParams['source_module'] = $sourceModule;
        }

        $params = [
            ':label' => (string) $config['label'],
            ':category' => (string) ($config['category'] ?? 'chart'),
            ':handler_class' => !empty($config['handler_class']) ? (string) $config['handler_class'] : null,
            ':default_w' => (int) ($config['default_w'] ?? 6),
            ':default_h' => (int) ($config['default_h'] ?? 4),
            ':min_w' => (int) ($config['min_w'] ?? 3),
            ':max_w' => (int) ($config['max_w'] ?? 12),
            ':min_h' => (int) ($config['min_h'] ?? 3),
            ':max_h' => (int) ($config['max_h'] ?? 12),
            ':is_resizable' => (int) ($config['is_resizable'] ?? 1),
            ':is_movable' => (int) ($config['is_movable'] ?? 1),
            ':is_active' => (int) ($config['is_active'] ?? 1),
            ':is_system' => (int) ($config['is_system'] ?? 1),
            ':description' => (string) ($config['description'] ?? ''),
            ':default_params' => !empty($defaultParams)
                ? json_encode($defaultParams, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
                : null,
        ];

        $tableCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $hasTargetTier = isset($tableCols['target_tier']);
        if ($hasTargetTier) {
            $params[':target_tier'] = (string) ($config['target_tier'] ?? 'all');
        }

        if ($existingId !== false && (int) $existingId > 0) {
            $tierSetSql = $hasTargetTier ? ', `target_tier` = :target_tier' : '';
            $sql = "UPDATE `{$table}` SET "
                . '`label` = :label, `category` = :category, `handler_class` = :handler_class, '
                . '`default_w` = :default_w, `default_h` = :default_h, `min_w` = :min_w, `max_w` = :max_w, '
                . '`min_h` = :min_h, `max_h` = :max_h, `is_resizable` = :is_resizable, '
                . '`is_movable` = :is_movable, `is_active` = :is_active, `is_system` = :is_system, '
                . "`description` = :description, `default_params` = :default_params{$tierSetSql} WHERE `id` = :id";
            $params[':id'] = (int) $existingId;
            $this->pdo->prepare($sql)->execute($params);

            return (int) $existingId;
        }

        $tierColSql = $hasTargetTier ? ', `target_tier`' : '';
        $tierValSql = $hasTargetTier ? ', :target_tier' : '';
        $sql = "INSERT INTO `{$table}` ("
            . '`name`, `label`, `category`, `handler_class`, `default_w`, `default_h`, '
            . '`min_w`, `max_w`, `min_h`, `max_h`, `is_resizable`, `is_movable`, '
            . "`is_active`, `is_system`, `description`, `default_params`{$tierColSql}, "
            . '`special_access`, `created_by`, `owner`) VALUES ('
            . ':name, :label, :category, :handler_class, :default_w, :default_h, '
            . ':min_w, :max_w, :min_h, :max_h, :is_resizable, :is_movable, '
            . ":is_active, :is_system, :description, :default_params{$tierValSql}, "
            . '1, :created_by, :owner)';
        $params[':name'] = (string) $config['name'];
        $params[':created_by'] = $systemUserId;
        $params[':owner'] = $systemUserId;
        $this->pdo->prepare($sql)->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    public function findModuleIdByName(string $prefix, string $moduleName): ?int
    {
        $table = SqlIdentifierValidator::quote($prefix . self::TABLE_MODULE_RECORDS);
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$table} WHERE `name` = :name LIMIT 1");
        $stmt->execute([':name' => $moduleName]);
        $val = $stmt->fetchColumn();

        return $val !== false ? (int) $val : null;
    }

    public function findFirstTierUserId(string $usersTable): ?int
    {
        if (
            !SqlIdentifierValidator::isValid($usersTable)
            || !SqlTableSchemaHelper::tableExists($this->pdo, $usersTable)
        ) {
            return null;
        }
        try {
            $quoted = SqlIdentifierValidator::quote($usersTable);
            $stmt = $this->pdo->query("SELECT `id` FROM {$quoted} ORDER BY `id` ASC LIMIT 1");
            if ($stmt !== false) {
                $val = $stmt->fetchColumn();
                if ($val !== false && (int) $val > 0) {
                    return (int) $val;
                }
            }
        } catch (Exception $e) {
            error_log('[SqlWidgetAutoInstallerRepository] findFirstTierUserId error: ' . $e->getMessage());
        }

        return null;
    }

    public function upsertDefaultPlacementRelation(
        string $prefix,
        int $moduleId,
        int $widgetId,
        string $moduleName,
        array $config,
        array $placement,
        int $systemUserId,
    ): void {
        $table = SqlIdentifierValidator::quote($prefix . self::TABLE_RELATION_GRID);
        $checkStmt = $this->pdo->prepare(
            "SELECT `id` FROM {$table} WHERE `module_id` = :mod_id AND `widget_id` = :w_id"
        );
        $checkStmt->execute([':mod_id' => $moduleId, ':w_id' => $widgetId]);
        $existingRelId = $checkStmt->fetchColumn();

        if ($existingRelId !== false) {
            $this->pdo->prepare(
                "UPDATE {$table} SET `width` = :width, `height` = :height, `pos_x` = :pos_x, `pos_y` = :pos_y "
                . 'WHERE `id` = :id'
            )->execute([
                ':width' => (int) ($placement['width'] ?? $config['default_w'] ?? 4),
                ':height' => (int) ($placement['height'] ?? $config['default_h'] ?? 5),
                ':pos_x' => (int) ($placement['pos_x'] ?? 0),
                ':pos_y' => (int) ($placement['pos_y'] ?? 0),
                ':id' => (int) $existingRelId,
            ]);

            return;
        }

        $relName = substr('rel_' . $moduleName . '_' . (string) $config['name'], 0, 64);
        $defaultParams = !empty($config['default_params'])
            ? json_encode($config['default_params'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
            : null;
        $this->pdo->prepare(
            "INSERT INTO {$table} (`name`, `label`, `module_id`, `widget_id`, `pos_x`, `pos_y`, `width`, `height`, "
            . '`is_locked`, `widget_params`, `is_active`, `sort_order`, `special_access`, `created_by`, `owner`) '
            . 'VALUES (:name, :label, :module_id, :widget_id, :pos_x, :pos_y, :width, :height, 0, :widget_params, '
            . '1, 10, 1, :created_by, :owner)'
        )->execute([
            ':name' => $relName,
            ':label' => (string) $config['label'],
            ':module_id' => $moduleId,
            ':widget_id' => $widgetId,
            ':pos_x' => (int) ($placement['pos_x'] ?? 0),
            ':pos_y' => (int) ($placement['pos_y'] ?? 0),
            ':width' => (int) ($placement['width'] ?? $config['default_w'] ?? 6),
            ':height' => (int) ($placement['height'] ?? $config['default_h'] ?? 4),
            ':widget_params' => $defaultParams,
            ':created_by' => $systemUserId,
            ':owner' => $systemUserId,
        ]);
    }
}
