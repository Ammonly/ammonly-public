<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\BootstrapModuleCatalogConfig;
use App\Core\Module\Application\Service\ModuleAutoRegistrar;
use App\Core\Module\Application\Service\ModuleManifestLoader;
use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;
use Exception;
use PDO;
use PDOException;

/**
 * Reconciles Panel-only `is_configuration = 1` module isolation, orphaned workload
 * section/field rows, workload configuration menus, and Shop navigation nested-set bounds
 * when upgrading `0.0.1` instances to `0.0.2+`.
 */
final readonly class MetadataWorkloadIsolationRepairer
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @param array<string, bool> $existingTables Lowercase map of live tables.
     */
    public function repairTier(string $prefix, string $driver, array $existingTables): int
    {
        $safePrefix = SqlIdentifierValidator::assertIdentifier($prefix, 'table_prefix');
        $cfgMods = array_values(array_filter(
            BootstrapModuleCatalogConfig::getStringList('configuration_modules'),
            static fn(string $n): bool => preg_match('/^[a-z0-9_]+$/', $n) === 1
        ));
        $cfgSql = implode(', ', array_map(static fn(string $n): string => "'{$n}'", $cfgMods));
        $repairs = 0;

        $modTable = $safePrefix . 'core_module_records';
        if ($cfgSql !== '' && isset($existingTables[$modTable])) {
            $qMod = SqlIdentifierValidator::quote($modTable);
            if ($this->hasColumn($modTable, 'is_configuration', $driver)) {
                $skipShopUsers = $safePrefix === 's_' ? ' AND `id` != 125' : '';
                $repairs += $this->execAffected(
                    "UPDATE {$qMod} SET `is_configuration` = 1 "
                    . "WHERE `name` IN ({$cfgSql}) AND `is_configuration` = 0{$skipShopUsers}"
                );
            }
            if ($safePrefix === 'p_') {
                $repairs += $this->seedPanelModulesConfigurationField($driver, $existingTables);
            } else {
                $repairs += $this->pruneWorkloadConfigurationModules($safePrefix, $qMod, $cfgSql, $existingTables);
            }
        }
        $repairs += $this->normalizeLockoutActionsAndTicketPicklists($safePrefix, $existingTables);

        return $repairs + $this->repairWorkloadAndShopMenus($safePrefix, $cfgSql, $existingTables);
    }

    /** @param array<string, bool> $existingTables */
    private function pruneWorkloadConfigurationModules(
        string $prefix,
        string $qMod,
        string $cfgSql,
        array $existingTables,
    ): int {
        $cond = "(`id` IN (16, 98) AND `name` = 'users')";
        if (isset($existingTables['p_core_module_records'])) {
            $tierId = match ($prefix) {
                'h_' => 2,
                'c_' => 3,
                's_' => 4,
                default => 0,
            };
            $cond .= " OR (`name` IN ({$cfgSql}) AND `id` != 125 AND `id` NOT IN "
                . "(SELECT `id` FROM `p_core_module_records` WHERE `tier_id` IN (0, {$tierId}) "
                . 'OR (`tier_id` = 1 AND `is_panel_managed` = 1)))';
        }
        $prunedIds = $this->fetchIntegerIds("SELECT `id` FROM {$qMod} WHERE {$cond}");
        if ($prunedIds === []) {
            return 0;
        }
        $idSql = implode(', ', $prunedIds);
        $repairs = $this->execAffected("DELETE FROM {$qMod} WHERE `id` IN ({$idSql})");
        foreach (['core_section_records', 'core_field_records'] as $sfx) {
            $sub = $prefix . $sfx;
            if (isset($existingTables[$sub])) {
                $qSub = SqlIdentifierValidator::quote($sub);
                $repairs += $this->execAffected("DELETE FROM {$qSub} WHERE `module_id` IN ({$idSql})");
            }
        }

        return $repairs;
    }

    /** @return list<int> */
    private function fetchIntegerIds(string $sql): array
    {
        try {
            $stmt = $this->pdo->query($sql);
            if ($stmt === false) {
                return [];
            }
            $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

            return array_values(array_filter($ids, static fn(int $id): bool => $id > 0));
        } catch (PDOException $e) {
            error_log('MetadataWorkloadIsolationRepairer query error: ' . $e->getMessage());

            return [];
        }
    }

    /** @param array<string, bool> $existingTables */
    private function repairWorkloadAndShopMenus(string $prefix, string $cfgSql, array $existingTables): int
    {
        $menuTable = $prefix . 'core_menu_records';
        if (!isset($existingTables[$menuTable])) {
            return 0;
        }
        $qMenu = SqlIdentifierValidator::quote($menuTable);
        $repairs = 0;
        if ($cfgSql !== '') {
            $whereCfg = $prefix === 'p_'
                ? "`target_tier_id` > 1 AND `module_name` IN ({$cfgSql})"
                : "`module_name` IN ({$cfgSql})";
            $repairs += $this->execAffected("DELETE FROM {$qMenu} WHERE {$whereCfg}");
            $drv = $this->resolveDriverName();
            if ($this->hasColumn($menuTable, 'type', $drv) && $this->hasColumn($menuTable, 'parent_id', $drv)) {
                $tierScope = $prefix === 'p_' ? '`target_tier_id` > 1 AND ' : '';
                $repairs += $this->execAffected(
                    "DELETE FROM {$qMenu} WHERE {$tierScope}`type` = 'group' AND `id` NOT IN "
                    . "(SELECT `pid` FROM (SELECT `parent_id` AS `pid` FROM {$qMenu} "
                    . 'WHERE `parent_id` IS NOT NULL) AS `c`)'
                );
            }
        }
        $repairs += $this->execAffected(
            "UPDATE {$qMenu} SET `icon_class` = 'bi bi-gear' "
            . "WHERE `module_name` = 'group_other' AND `icon_class` = 'bi bi-info-circle'"
        );
        if ($prefix === 's_' || $prefix === 'p_') {
            foreach ([
                "DELETE FROM {$qMenu} WHERE `id` = 4350 AND `target_tier_id` = 4 "
                    . "AND `module_name` = 'shop_appearance_group'",
                "UPDATE {$qMenu} SET `rgt` = 32 WHERE `id` = 4010 AND `target_tier_id` = 4 AND `rgt` = 38",
                "UPDATE {$qMenu} SET `rgt` = 31 WHERE `id` = 4300 AND `target_tier_id` = 4 AND `rgt` = 33",
                "UPDATE {$qMenu} SET `lft` = 27, `rgt` = 28 "
                    . "WHERE `id` = 4320 AND `target_tier_id` = 4 AND `lft` = 29 AND `rgt` = 30",
                "UPDATE {$qMenu} SET `lft` = 29, `rgt` = 30 "
                    . "WHERE `id` = 4330 AND `target_tier_id` = 4 AND `lft` = 31 AND `rgt` = 32",
            ] as $sql) {
                $repairs += $this->execAffected($sql);
            }
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function normalizeLockoutActionsAndTicketPicklists(string $prefix, array $existingTables): int
    {
        $repairs = 0;
        $actTable = $prefix . 'core_action_records';
        $drv = $this->resolveDriverName();
        if (isset($existingTables[$actTable]) && $this->hasColumn($actTable, 'button_class', $drv)) {
            $qAct = SqlIdentifierValidator::quote($actTable);
            $repairs += $this->execAffected(
                "UPDATE {$qAct} SET `button_class` = 'dropdown-item text-success', `sort_order` = 10, "
                . "`confirmation_message` = 'Are you sure you want to unlock this account "
                . "and clear the active lockout?' WHERE `id` = 45 AND `name` = 'unlock_lockout'"
            );
            $repairs += $this->execAffected(
                "UPDATE {$qAct} SET `button_class` = 'btn-outline-success', `sort_order` = 15, "
                . "`confirmation_message` = 'Are you sure you want to unlock all selected account lockouts?' "
                . "WHERE `id` = 46 AND `name` = 'bulk_unlock_lockouts'"
            );
        }
        if ($prefix === 'p_' && isset($existingTables['p_core_picklist_value_records'])) {
            $repairs += $this->execAffected(
                'UPDATE `p_core_picklist_value_records` SET `id` = `id` + 140 '
                . 'WHERE `id` BETWEEN 255 AND 259 AND `picklist_id` = 90'
            );
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function seedPanelModulesConfigurationField(string $driver, array $existingTables): int
    {
        if (
            !isset($existingTables['p_core_field_records'])
            || !$this->hasColumn('p_core_field_records', 'column_expression', $driver)
        ) {
            return 0;
        }
        $verb = $driver === 'sqlite' ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';

        return $this->execAffected(
            "{$verb} `p_core_field_records` (`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, "
            . '`is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`, `is_readonly`, '
            . '`sort_order`, `section_id`, `default_value`, `special_access`, `created_by`, `owner`) VALUES '
            . "(1, 'is_configuration', 'm.is_configuration', 'Configuration Module', 5001, "
            . "1, 1, 0, 0, 0, 0, 49, 101, '0', 1, 1, 1)"
        );
    }

    private function resolveDriverName(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    private function hasColumn(string $tableName, string $column, string $driver): bool
    {
        $qTable = SqlIdentifierValidator::quote($tableName);
        $sql = $driver === 'sqlite' ? "PRAGMA table_info({$qTable})" : "SHOW COLUMNS FROM {$qTable}";
        $stmt = $this->pdo->query($sql);
        if ($stmt === false) {
            return false;
        }
        $key = $driver === 'sqlite' ? 'name' : 'Field';
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row) && isset($row[$key]) && strtolower((string) $row[$key]) === $column) {
                return true;
            }
        }

        return false;
    }

    /**
     * Filters non-seed module metadata SQL files strictly compatible with `$profile`.
     *
     * @param list<string> $metas
     * @return list<string>
     */
    public static function filterCompatibleModuleMetas(
        array $metas,
        string $root,
        string $profile,
        bool $enforceManifest,
    ): array {
        $loader = $enforceManifest ? new ModuleManifestLoader() : null;
        $accepted = [];
        foreach ($metas as $metaFile) {
            if (!is_file($metaFile) || preg_match('/^07_(?:data|seed)/i', basename($metaFile)) === 1) {
                continue;
            }
            if ($loader === null || self::isMetaManifestCompatible($metaFile, $root, $profile, $loader)) {
                $accepted[] = $metaFile;
            }
        }

        return $accepted;
    }

    private static function isMetaManifestCompatible(
        string $metaFile,
        string $root,
        string $profile,
        ModuleManifestLoader $loader,
    ): bool {
        $modDir = dirname($metaFile, 3);
        $manifestFile = $modDir . '/Config/module.php';
        if (!is_file($manifestFile)) {
            return true;
        }
        try {
            $manifest = $loader->loadFromFile($manifestFile);
            if ($manifest instanceof CrudModuleManifestInterface) {
                return ModuleAutoRegistrar::isCompatibleWithProfile($manifest, $modDir, $root, $profile);
            }
        } catch (Exception $e) {
            error_log('MetadataWorkloadIsolationRepairer manifest notice: ' . $e->getMessage());
        }

        return true;
    }

    private function execAffected(string $sql): int
    {
        try {
            $affected = $this->pdo->exec($sql);

            return $affected === false ? 0 : $affected;
        } catch (PDOException $e) {
            error_log('MetadataWorkloadIsolationRepairer SQL error: ' . $e->getMessage());

            return 0;
        }
    }
}
