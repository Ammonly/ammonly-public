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
use App\Core\Tier\Domain\Model\AppTier;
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
        $panelPrefix = AppTier::panel()->prefix();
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
                $repairs += $this->execAffected(
                    "UPDATE {$qMod} SET `is_configuration` = 1 "
                    . "WHERE `name` IN ({$cfgSql}) AND `is_configuration` = 0"
                );
            }
            $repairs += $safePrefix === $panelPrefix
                ? $this->seedPanelModulesConfigurationField($driver, $existingTables)
                : $this->pruneWorkloadConfigurationModules($safePrefix, $qMod, $cfgSql, $existingTables);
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
        $panelPrefix = AppTier::panel()->prefix();
        $shopPrefix = AppTier::shop()->prefix();
        $tierDesc = \App\Core\Tier\Domain\Service\TierRegistry::findByPrefix($prefix);
        if ($tierDesc !== null && $tierDesc->hasCapability('control_plane')) {
            return 0;
        }
        $panelOnlySql = implode(
            ', ',
            array_map(static fn(string $n): string => "'{$n}'", MetadataCatalogRepairer::PANEL_ONLY_MODULES)
        );
        $tierId = $tierDesc !== null ? $tierDesc->id : 0;
        $cond = ($tierId > 0 ? "(`name` = 'users' AND `tier_id` != {$tierId}) OR " : '')
            . "`name` IN ({$panelOnlySql})";
        if (isset($existingTables[AppTier::panel()->coreTable('module_records')])) {
            $extraAllowed = $prefix === $shopPrefix ? ['shop_shipping_methods', 'shop_payment_methods'] : [];
            $sysWorkload = BootstrapModuleCatalogConfig::getStringList('workload_system_modules');
            $allowedNames = array_values(array_unique(array_filter(
                ['users', ...$extraAllowed, ...$sysWorkload,
                    ...\App\Core\Tier\Application\Policy\TierDescriptorCompatHelper::modules($tierDesc)],
                static fn(string $n): bool => preg_match('/^[a-z0-9_]+$/', $n) === 1
                    && !in_array($n, MetadataCatalogRepairer::PANEL_ONLY_MODULES, true)
            )));
            $keepSql = implode(', ', array_map(static fn(string $n): string => "'{$n}'", $allowedNames));
            $keepAllowed = $keepSql !== '' ? " AND `name` NOT IN ({$keepSql})" : '';
            $cond .= " OR (`name` IN ({$cfgSql}) AND `id` != 125{$keepAllowed} AND `id` NOT IN "
                . "(SELECT `id` FROM `{$panelPrefix}core_module_records` WHERE `tier_id` = {$tierId}))";
            if (count($allowedNames) > 1) {
                $cond .= " OR (`name` IN (SELECT `name` FROM `{$panelPrefix}core_module_records`){$keepAllowed})";
            }
        }
        $prunedIds = $this->fetchIntegerIds("SELECT `id` FROM {$qMod} WHERE {$cond}");
        $isMysql = $this->resolveDriverName() === 'mysql';
        if ($prunedIds === [] && !$isMysql) {
            return 0;
        }
        $idSql = implode(', ', $prunedIds);
        $repairs = $prunedIds !== [] ? $this->execAffected("DELETE FROM {$qMod} WHERE `id` IN ({$idSql})") : 0;

        return $repairs + $this->pruneOrphanSectionsAndFields($prefix, $qMod, $idSql, $isMysql, $existingTables);
    }

    /** @param array<string, bool> $existingTables */
    private function pruneOrphanSectionsAndFields(
        string $prefix, string $qMod, string $idSql, bool $isMysql, array $existingTables,
    ): int {
        $cond = $isMysql ? "`module_id` NOT IN (SELECT `id` FROM {$qMod})" : "`module_id` IN ({$idSql})";
        $repairs = 0;
        foreach (['core_section_records', 'core_field_records'] as $sfx) {
            if (isset($existingTables[$prefix . $sfx])) {
                $qSub = SqlIdentifierValidator::quote($prefix . $sfx);
                $repairs += $this->execAffected("DELETE FROM {$qSub} WHERE {$cond}");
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
            $tierDesc = \App\Core\Tier\Domain\Service\TierRegistry::findByPrefix($prefix);
            $keepWf = ($tierDesc !== null && !$tierDesc->hasCapability('control_plane')
                && \App\Core\Tier\Application\Policy\TierDescriptorCompatHelper::allowsModule($tierDesc, 'workflows'))
                ? " AND `module_name` != 'workflows'"
                : '';
            $panelOnlySql = implode(
                ', ',
                array_map(static fn(string $n): string => "'{$n}'", MetadataCatalogRepairer::PANEL_ONLY_MODULES)
            );
            $whereCfg = $prefix === AppTier::panel()->prefix()
                ? "`target_tier_id` > 1 AND (`module_name` IN ({$panelOnlySql}) "
                    . "OR (`module_name` IN ({$cfgSql}){$keepWf}))"
                : "(`module_name` IN ({$panelOnlySql}) OR (`module_name` IN ({$cfgSql}){$keepWf}))";
            $repairs += $this->execAffected("DELETE FROM {$qMenu} WHERE {$whereCfg}");
            $drv = $this->resolveDriverName();
            if ($this->hasColumn($menuTable, 'type', $drv) && $this->hasColumn($menuTable, 'parent_id', $drv)) {
                $tierScope = $prefix === AppTier::panel()->prefix() ? '`target_tier_id` > 1 AND ' : '';
                $repairs += $this->execAffected(
                    "DELETE FROM {$qMenu} WHERE {$tierScope}`type` = 'group' AND `id` NOT IN "
                    . "(SELECT `pid` FROM (SELECT `parent_id` AS `pid` FROM {$qMenu} "
                    . 'WHERE `parent_id` IS NOT NULL) AS `c`)'
                );
            }
        }
        return $repairs
            + $this->repairHelpdeskAndShopMenuEntries($prefix, $qMenu)
            + $this->repairShopAppearanceMenuTree($prefix, $qMenu);
    }

    private function repairHelpdeskAndShopMenuEntries(string $prefix, string $qMenu): int
    {
        $repairs = 0;
        if ($prefix === AppTier::panel()->prefix() || $prefix === AppTier::helpdesk()->prefix()) {
            $hScope = $prefix === AppTier::panel()->prefix() ? '`target_tier_id` = 2 AND ' : '';
            $repairs += $this->execAffected("DELETE FROM {$qMenu} WHERE {$hScope}`module_name` = 'maps'");
        }
        if ($prefix === AppTier::panel()->prefix() || $prefix === AppTier::shop()->prefix()) {
            $sScope = $prefix === AppTier::panel()->prefix() ? '`target_tier_id` = 4 AND ' : '';
            $repairs += $this->execAffected(
                "UPDATE {$qMenu} SET `module_name` = 'group_system', `label` = 'System', "
                . "`icon_class` = 'bi bi-boxes', `sort_order` = 400 "
                . "WHERE {$sScope}`module_name` = 'group_other' AND `label` = 'Other'"
            );
        }

        return $repairs
            + $this->execAffected(
                "UPDATE {$qMenu} SET `label` = 'Virtual Desk' "
                . "WHERE `module_name` = 'group_desktop' AND `label` = 'Workspace'"
            )
            + $this->execAffected(
                "UPDATE {$qMenu} SET `icon_class` = 'bi bi-gear' "
                . "WHERE `module_name` = 'group_other' AND `icon_class` = 'bi bi-info-circle'"
            );
    }

    private function repairShopAppearanceMenuTree(string $prefix, string $qMenu): int
    {
        if ($prefix !== AppTier::shop()->prefix() && $prefix !== AppTier::panel()->prefix()) {
            return 0;
        }
        $repairs = 0;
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

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function normalizeLockoutActionsAndTicketPicklists(string $prefix, array $existingTables): int
    {
        $panelPrefix = AppTier::panel()->prefix();
        $panelCorePicklistValueRecordsTable = AppTier::panel()->coreTable('picklist_value_records');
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
        if ($prefix === $panelPrefix && isset($existingTables[$panelCorePicklistValueRecordsTable])) {
            $repairs += $this->execAffected(
                "UPDATE `{$panelPrefix}core_picklist_value_records` SET `id` = `id` + 140 "
                . 'WHERE `id` BETWEEN 255 AND 259 AND `picklist_id` = 90'
            );
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function seedPanelModulesConfigurationField(string $driver, array $existingTables): int
    {
        $panelPrefix = AppTier::panel()->prefix();
        if (
            !isset($existingTables[AppTier::panel()->coreTable('field_records')])
            || !$this->hasColumn(AppTier::panel()->coreTable('field_records'), 'column_expression', $driver)
        ) {
            return 0;
        }
        $verb = $driver === 'sqlite' ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';

        return $this->execAffected(
            "{$verb} `{$panelPrefix}core_field_records` (`module_id`, `field_key`, `column_expression`, `label`, "
                . "`uitype_id`, "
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

    /** Assigns canonical view template IDs and target types across a tier's `core_menu_records` table. */
    public static function assignDefaultMenuTemplates(PDO $pdo, string $tbl): void
    {
        $modViews4 = "'system_menu', 'system_structure', 'structure', 'system_profiles', 'profiles', "
            . "'system_access', 'access', 'system_sharing'";
        $unassigned = "(`target_type` IS NULL OR `target_type` = '' OR `target_type` = 'view')";
        TierCatalogTableSyncHelper::execBatch($pdo, [
            "UPDATE `{$tbl}` SET `target_type` = `type`, `template_id` = NULL "
                . "WHERE `type` IN ('header', 'group', 'divider')",
            "UPDATE `{$tbl}` SET `target_type` = 'module_view', `template_id` = COALESCE(`template_id`, 5) "
                . "WHERE `type` = 'view' AND {$unassigned} AND `module_name` IN ('dashboard', 'shop_catalog')",
            "UPDATE `{$tbl}` SET `target_type` = 'module_view', `template_id` = COALESCE(`template_id`, 4) "
                . "WHERE `type` = 'view' AND {$unassigned} AND `module_name` IN ({$modViews4})",
            "UPDATE `{$tbl}` SET `target_type` = 'category_view', `template_id` = COALESCE(`template_id`, 6) "
                . "WHERE `type` = 'view' AND {$unassigned} AND `module_name` = 'categories'",
            "UPDATE `{$tbl}` SET `target_type` = 'shop_categories' "
                . "WHERE `type` = 'view' AND {$unassigned} AND `module_name` = 'shop_categories'",
            "UPDATE `{$tbl}` SET `target_type` = 'page_view', `template_id` = COALESCE(`template_id`, 7) "
                . "WHERE `type` = 'view' AND {$unassigned} AND `module_name` IN ('shop_pages', 'pages')",
            "UPDATE `{$tbl}` SET `target_type` = 'custom_url', `template_id` = COALESCE(`template_id`, 7) "
                . "WHERE `type` = 'link'",
            "UPDATE `{$tbl}` SET `target_type` = COALESCE(NULLIF(`target_type`, ''), 'module_view'), "
                . "`template_id` = COALESCE(`template_id`, 1) WHERE `type` = 'view'",
        ]);
    }
}
