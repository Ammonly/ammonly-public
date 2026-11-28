<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;
use PDOException;

/**
 * Places and synchronizes widget relations in core_relation_grid_records during installation.
 *
 * Supports dashboard placement, module grid placement, and catalog-only configurations strictly
 * within the active architectural tier (`p_`/`h_`/`c_`/`s_`).
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class ModuleWidgetPlacementManager
{
    private const string TARGET_DASHBOARD = 'dashboard';
    private const string TARGET_NONE = 'none';
    private const string TARGET_CATALOG_ONLY = 'catalog_only';
    private const string TABLE_RELATION_GRID = 'core_relation_grid_records';

    /**
     * Places the widget onto the target layout (dashboard or module grid) if placement is configured.
     *
     * @param PDO                  $pdo         Active database connection.
     * @param int                  $widgetId    Widget record primary key.
     * @param array<string, mixed> $config      Widget definition and placement options.
     * @param string|null          $tablePrefix Optional table prefix.
     */
    public static function configureDefaultPlacement(
        PDO $pdo,
        int $widgetId,
        array $config,
        ?string $tablePrefix = null
    ): void {
        $targetPlacement = (string) ($config['target_placement'] ?? '');
        if ($targetPlacement === self::TARGET_NONE || $targetPlacement === self::TARGET_CATALOG_ONLY) {
            return;
        }

        $placement = (array) ($config['default_placement'] ?? []);
        $resolved = self::resolvePlacementTarget($pdo, $config, $placement, $targetPlacement, $tablePrefix);
        if ($resolved === null) {
            return;
        }

        self::syncRelationGridRecord(
            $pdo,
            $resolved['moduleId'],
            $widgetId,
            $config,
            $placement,
            $resolved['moduleName'],
            $tablePrefix
        );
    }

    /**
     * Resolves target module ID and name for widget placement.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $placement
     * @return array{moduleId: int, moduleName: string}|null
     */
    private static function resolvePlacementTarget(
        PDO $pdo,
        array $config,
        array $placement,
        string $targetPlacement,
        ?string $tablePrefix = null
    ): ?array {
        if (empty($placement)) {
            return null;
        }

        $placementTarget = (string) ($placement['target'] ?? $targetPlacement);
        $moduleName = (string) ($placement['module_name'] ?? '');

        if ($placementTarget === self::TARGET_DASHBOARD) {
            $moduleName = self::TARGET_DASHBOARD;
        } elseif ($moduleName === '') {
            $moduleName = (string) ($config['source_module'] ?? '');
        }

        if ($moduleName === '') {
            return null;
        }

        $moduleId = self::resolveModuleId($pdo, $moduleName, $tablePrefix);

        return $moduleId !== null ? ['moduleId' => $moduleId, 'moduleName' => $moduleName] : null;
    }

    /**
     * Synchronizes layout position row in core_relation_grid_records.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $placement
     */
    private static function syncRelationGridRecord(
        PDO $pdo,
        int $moduleId,
        int $widgetId,
        array $config,
        array $placement,
        string $moduleName,
        ?string $tablePrefix = null
    ): void {
        $prefix = self::resolveEffectivePrefix($tablePrefix);
        $table = SqlIdentifierValidator::quote($prefix . self::TABLE_RELATION_GRID);
        $checkStmt = $pdo->prepare(
            "SELECT `id` FROM {$table} WHERE `module_id` = :mod_id AND `widget_id` = :w_id"
        );
        $checkStmt->execute([':mod_id' => $moduleId, ':w_id' => $widgetId]);
        $existingRelId = $checkStmt->fetchColumn();

        if ($existingRelId !== false) {
            $updateStmt = $pdo->prepare(
                "UPDATE {$table} SET
                    `width` = :width, `height` = :height, `pos_x` = :pos_x, `pos_y` = :pos_y
                    WHERE `id` = :id"
            );
            $updateStmt->execute([
                ':width'  => (int) ($placement['width'] ?? $config['default_w'] ?? 4),
                ':height' => (int) ($placement['height'] ?? $config['default_h'] ?? 5),
                ':pos_x'  => (int) ($placement['pos_x'] ?? 0),
                ':pos_y'  => (int) ($placement['pos_y'] ?? 0),
                ':id'     => (int) $existingRelId,
            ]);

            return;
        }

        self::insertRelationGridRecord($pdo, $moduleId, $widgetId, $config, $placement, $moduleName, $prefix);
    }

    /**
     * Inserts fresh layout relation row into core_relation_grid_records.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $placement
     */
    private static function insertRelationGridRecord(
        PDO $pdo,
        int $moduleId,
        int $widgetId,
        array $config,
        array $placement,
        string $moduleName,
        string $prefix
    ): void {
        $userId = self::resolveSystemUserId($pdo, $prefix);
        $relName = substr('rel_' . $moduleName . '_' . (string) $config['name'], 0, 64);
        $table = SqlIdentifierValidator::quote($prefix . self::TABLE_RELATION_GRID);
        $insertRelSql = "INSERT INTO {$table} (
            `name`, `label`, `module_id`, `widget_id`,
            `pos_x`, `pos_y`, `width`, `height`, `is_locked`, `widget_params`,
            `is_active`, `sort_order`, `special_access`, `created_by`, `owner`
        ) VALUES (
            :name, :label, :module_id, :widget_id,
            :pos_x, :pos_y, :width, :height, 0, :widget_params,
            1, 10, 1, :created_by, :owner
        )";

        $defaultParams = !empty($config['default_params'])
            ? json_encode($config['default_params'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
            : null;

        $relStmt = $pdo->prepare($insertRelSql);
        $relStmt->execute([
            ':name'          => $relName,
            ':label'         => (string) $config['label'],
            ':module_id'     => $moduleId,
            ':widget_id'     => $widgetId,
            ':pos_x'         => (int) ($placement['pos_x'] ?? 0),
            ':pos_y'         => (int) ($placement['pos_y'] ?? 0),
            ':width'         => (int) ($placement['width'] ?? $config['default_w'] ?? 6),
            ':height'        => (int) ($placement['height'] ?? $config['default_h'] ?? 4),
            ':widget_params' => $defaultParams,
            ':created_by'    => $userId,
            ':owner'         => $userId,
        ]);
    }

    /**
     * Resolves module primary key ID by module system name.
     */
    public static function resolveModuleId(PDO $pdo, string $moduleName, ?string $tablePrefix = null): ?int
    {
        $prefix = self::resolveEffectivePrefix($tablePrefix);
        $table = SqlIdentifierValidator::quote($prefix . 'core_module_records');
        $stmt = $pdo->prepare("SELECT `id` FROM {$table} WHERE `name` = :name LIMIT 1");
        $stmt->execute([':name' => $moduleName]);
        $val = $stmt->fetchColumn();

        return $val !== false ? (int) $val : null;
    }

    /**
     * Resolves and validates the active tier table prefix without cross-tier fallback.
     */
    private static function resolveEffectivePrefix(?string $tablePrefix): string
    {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();

        return SqlIdentifierValidator::assertIdentifier($resolved, 'table_prefix');
    }

    /**
     * Resolves first existing user ID strictly within the active tier to satisfy foreign key constraints.
     */
    public static function resolveSystemUserId(PDO $pdo, ?string $tablePrefix = null): int
    {
        $prefix = self::resolveEffectivePrefix($tablePrefix);
        $tier = AppTier::tryFromPrefix($prefix) ?? (new TierPrefixResolver())->resolveTier();
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $usersTable = $tier->usersTable();

        if (self::tableExistsInSchema($pdo, $driver, $usersTable)) {
            $userId = self::fetchFirstUserIdFromTable($pdo, $usersTable);
            if ($userId !== null) {
                return $userId;
            }
        }

        return 1;
    }

    private static function tableExistsInSchema(PDO $pdo, string $driver, string $tbl): bool
    {
        try {
            if ($driver === 'sqlite') {
                $sql = "SELECT 1 FROM sqlite_master WHERE type IN ('table', 'view') AND name = :tbl";
            } else {
                $sql = 'SELECT 1 FROM information_schema.TABLES '
                    . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl';
            }
            $chk = $pdo->prepare($sql);
            $chk->execute([':tbl' => $tbl]);

            return (bool) $chk->fetchColumn();
        } catch (PDOException $e) {
            error_log('[ModuleWidgetPlacementManager] tableExistsInSchema error: ' . $e->getMessage());

            return false;
        }
    }

    private static function fetchFirstUserIdFromTable(PDO $pdo, string $tbl): ?int
    {
        try {
            $quoted = SqlIdentifierValidator::quote($tbl);
            $stmt = $pdo->query("SELECT `id` FROM {$quoted} ORDER BY `id` ASC LIMIT 1");
            if ($stmt !== false) {
                $val = $stmt->fetchColumn();
                if ($val !== false && (int) $val > 0) {
                    return (int) $val;
                }
            }
        } catch (Exception $e) {
            error_log('[ModuleWidgetPlacementManager] fetchFirstUserIdFromTable error: ' . $e->getMessage());
        }

        return null;
    }
}
