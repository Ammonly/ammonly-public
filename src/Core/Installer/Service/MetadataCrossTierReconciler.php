<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Compiler\TierApiCompilerService;
use App\Core\Api\Application\Service\EngineModuleTierGuard;
use App\Core\Installer\PostInstall\TierApiMethodsPostInstallHook;
use App\Core\Module\Application\Service\{ModuleAutoRegistrar, ModuleRegistrar};
use App\Core\Sync\Domain\Policy\SharedRecordPolicy;
use App\Core\Tier\Application\Policy\TierDescriptorCompatHelper;
use App\Core\Tier\Domain\{Model\AppTier, Service\TierRegistry};
use Exception;
use PDO;
use PDOException;

/**
 * Reconciles newly registered manifest modules, Panel-managed cross-tier module/section/field
 * rows, and shared/ownership system columns across workload tiers during in-place upgrades.
 */
final readonly class MetadataCrossTierReconciler
{
    public function __construct(
        private PDO $pdo,
        private string $projectRoot,
    ) {
    }

    /**
     * @param array<string, bool> $existingTables Lowercase map of live tables.
     */
    public function reconcile(string $driver, array $existingTables): int
    {
        if ($driver !== 'mysql' || !isset($existingTables['p_core_module_records'])) {
            return 0;
        }
        TierCatalogTableSyncHelper::resetMemoryState();
        TierCatalogTableSyncHelper::preloadMysqlColumns($this->pdo);
        $repairs = 0;

        foreach (TierRegistry::workloadPrefixIdMap($this->projectRoot) as $prefix => $tierId) {
            if (!isset($existingTables[$prefix . 'core_module_records'])) {
                continue;
            }
            $desc = TierRegistry::findById($tierId, $this->projectRoot);
            $tier = AppTier::tryFromTierId($tierId);
            $profile = $desc->name ?? $tier?->profileName() ?? '';
            if ($profile !== '') {
                $repairs += $this->registerMissingWorkloadManifestModules($prefix, $profile, $desc);
            }
            $repairs += $this->syncPanelManagedModulesToWorkload($prefix, $tierId, $existingTables);
        }

        $schemaMap = TierCatalogTableSyncHelper::loadTableColumnsMap($this->pdo, $driver);
        SystemSharedFieldProvisioner::applyCombinedSystemColumns($this->pdo, $schemaMap, $driver);
        $repairs += SystemOwnershipFieldProvisioner::synchronize($this->pdo, $schemaMap);
        $repairs += SystemSharedFieldProvisioner::synchronize($this->pdo, $schemaMap);
        $repairs += $this->normalizeCatalogSharedFlagsAndPicklists($existingTables);

        return $repairs;
    }

    /**
     * @param array<string, array{id: int, name: string, prefix: string, label: string}> $targets
     * @param array<string, bool>                                                        $existingTables
     */
    public function finalizeTierApiCatalogs(
        string $driver,
        array $targets,
        array $existingTables,
        bool $fullClusterSync,
    ): void {
        if ($fullClusterSync && $driver === 'mysql' && isset($existingTables['p_core_module_records'])) {
            $this->rebuildClusterApiCatalogs($targets, $existingTables);

            return;
        }
        foreach ($targets as $profile => $tierConfig) {
            $tier = AppTier::tryFromProfile($profile);
            if ($tier !== null && isset($existingTables[$tierConfig['prefix'] . 'core_api_methods'])) {
                (new TierApiCompilerService($this->pdo, $this->projectRoot))->compileTier($tier);
            }
        }
    }

    /**
     * @param array<string, array{id: int, name: string, prefix: string, label: string}> $targets
     * @param array<string, bool>                                                        $existingTables
     */
    private function rebuildClusterApiCatalogs(array $targets, array $existingTables): void
    {
        $this->truncateAllApiCatalogTables($existingTables);
        if (isset($existingTables['h_core_module_records'])) {
            $this->execAffected(
                "UPDATE `h_core_module_records` SET `has_grid` = 1 WHERE `id` = 2109 AND `name` = 'process_targets'"
            );
        }
        if (isset($existingTables['s_core_module_records'])) {
            $this->execAffected(
                'UPDATE `s_core_module_records` SET `has_nested_set` = 1 '
                . "WHERE `id` = 122 AND `name` = 'shop_categories'"
            );
        }
        $hook = new TierApiMethodsPostInstallHook();
        foreach ($targets as $tierConfig) {
            if (isset($existingTables[$tierConfig['prefix'] . 'core_api_methods'])) {
                $hook->execute($this->pdo, $tierConfig['prefix'], $tierConfig, ['project_root' => $this->projectRoot]);
            }
        }
        TierPhysicalTableSynchronizer::synchronize($this->pdo);
        foreach ($targets as $profile => $tierConfig) {
            $tier = AppTier::tryFromProfile($profile);
            $pfx = $tierConfig['prefix'];
            if ($tier !== null && isset($existingTables[$pfx . 'core_api_methods'])) {
                (new TierApiCompilerService($this->pdo, $this->projectRoot))->compileTier($tier);
                if ($pfx !== 'p_' && isset($existingTables[$pfx . 'core_tier_api_methods'])) {
                    $this->execAffected(
                        "UPDATE `{$pfx}core_api_methods` m INNER JOIN `{$pfx}core_tier_api_methods` tm "
                        . 'ON tm.`api_method_id` = m.`id` SET m.`fields_read_json` = NULL, '
                        . "m.`fields_write_json` = NULL WHERE tm.`is_enabled` = 0 AND m.`method_code` LIKE 'engine.%'"
                    );
                }
            }
        }
    }

    /** @param array<string, bool> $existingTables */
    private function truncateAllApiCatalogTables(array $existingTables): void
    {
        foreach (TierRegistry::prefixes($this->projectRoot) as $pfx) {
            foreach (['core_tier_api_methods', 'core_api_methods'] as $sfx) {
                if (isset($existingTables[$pfx . $sfx])) {
                    $this->execAffected("DELETE FROM `{$pfx}{$sfx}`");
                }
            }
        }
    }

    /** @param array<string, bool> $existingTables */
    private function normalizeCatalogSharedFlagsAndPicklists(array $existingTables): int
    {
        $repairs = 0;
        foreach (TierRegistry::prefixes($this->projectRoot) as $pfx) {
            foreach (['core_module_records', 'core_field_records'] as $sfx) {
                $tbl = $pfx . $sfx;
                if (isset($existingTables[$tbl])) {
                    $repairs += $this->execAffected("UPDATE `{$tbl}` SET `is_shared` = 0 WHERE `is_shared` != 0");
                }
            }
            $fld = $pfx . 'core_field_records';
            if (isset($existingTables[$fld])) {
                $def = SharedRecordPolicy::resolveDefaultForTier($pfx);
                $repairs += $this->execAffected(
                    "UPDATE `{$fld}` SET `default_value` = '{$def}' "
                    . "WHERE `field_key` = 'is_shared' AND (`default_value` IS NULL OR `default_value` != '{$def}')"
                );
            }
        }
        if (isset($existingTables['p_core_picklist_value_records'])) {
            $repairs += $this->execAffected(
                "UPDATE `p_core_picklist_value_records` SET `stage_category` = 'won' "
                . 'WHERE `id` IN (270, 271) AND `picklist_id` = 67'
            );
            $repairs += $this->syncNonCrmWorkloadPicklists($existingTables);
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function syncNonCrmWorkloadPicklists(array $existingTables): int
    {
        $repairs = 0;
        foreach (TierRegistry::workloadPrefixes($this->projectRoot) as $pfx) {
            $pkDst = $pfx . 'core_picklist_records';
            if (isset($existingTables['p_core_picklist_records'], $existingTables[$pkDst])) {
                $pkCols = TierCatalogTableSyncHelper::resolveSharedColumnList(
                    $this->pdo, 'p_core_picklist_records', $pkDst
                );
                if ($pkCols !== '') {
                    $repairs += $this->execAffected(
                        "REPLACE INTO `{$pkDst}` ({$pkCols}) "
                        . 'SELECT ' . $pkCols . ' FROM `p_core_picklist_records` WHERE `id` >= 1280'
                    );
                }
            }
            $dst = $pfx . 'core_picklist_value_records';
            if (!isset($existingTables[$dst])) {
                continue;
            }
            $cols = TierCatalogTableSyncHelper::resolveSharedColumnList(
                $this->pdo, 'p_core_picklist_value_records', $dst
            );
            if ($cols !== '') {
                $repairs += $this->execAffected(
                    "REPLACE INTO `{$dst}` ({$cols}) SELECT {$cols} FROM `p_core_picklist_value_records` "
                    . 'WHERE `picklist_id` IN (182, 1280, 1281, 1285, 1295, 1300, 1305)'
                );
            }
            if ($pfx !== 'c_' && $cols !== '') {
                $repairs += $this->execAffected(
                    "DELETE FROM `{$dst}` WHERE `id` BETWEEN 255 AND 259 AND `picklist_id` = 90"
                );
                $repairs += $this->execAffected(
                    "REPLACE INTO `{$dst}` ({$cols}) SELECT {$cols} FROM `p_core_picklist_value_records` "
                    . 'WHERE `id` BETWEEN 250 AND 275 OR `id` BETWEEN 390 AND 405 OR `id` IN (1190, 1191)'
                );
            }
        }

        return $repairs + $this->alignWorkloadSystemPicklistLabels($existingTables);
    }

    /** @param array<string, bool> $existingTables */
    private function alignWorkloadSystemPicklistLabels(array $existingTables): int
    {
        if (!isset($existingTables['p_core_picklist_records'])) {
            return 0;
        }
        $srcStmt = $this->pdo->query('SELECT `id`, `label`, `description` FROM `p_core_picklist_records`');
        $panelRows = $srcStmt !== false ? $srcStmt->fetchAll(PDO::FETCH_ASSOC) : [];
        if ($panelRows === []) {
            return 0;
        }
        $repairs = 0;
        foreach (TierRegistry::workloadPrefixes($this->projectRoot) as $pfx) {
            $dst = $pfx . 'core_picklist_records';
            if ($pfx !== 'h_' || !isset($existingTables[$dst])) {
                continue;
            }
            $upd = $this->pdo->prepare(
                "UPDATE `{$dst}` SET `label` = :l, `description` = :d "
                . 'WHERE `id` = :id AND `is_system` = 1 '
                . 'AND (`label` != :l2 OR COALESCE(`description`, \'\') != COALESCE(:d2, \'\'))'
            );
            foreach ($panelRows as $row) {
                $upd->execute([
                    ':l'  => $row['label'], ':d'  => $row['description'], ':id' => (int) $row['id'],
                    ':l2' => $row['label'], ':d2' => $row['description'],
                ]);
                $repairs += $upd->rowCount();
            }
        }

        return $repairs;
    }

    private function registerMissingWorkloadManifestModules(string $prefix, string $profile, mixed $desc): int
    {
        $registrar = new ModuleRegistrar($this->pdo, $prefix);
        $synced = 0;

        foreach (ModuleAutoRegistrar::discoverModulePackages($this->projectRoot, $profile) as $pkg) {
            $manifest = $pkg['manifest'];
            if (!TierDescriptorCompatHelper::allowsModule($desc, $manifest->getName(), $this->projectRoot)) {
                continue;
            }
            try {
                $registrar->upsertModuleRecord($manifest, 1);
                $synced++;
            } catch (Exception $e) {
                error_log('MetadataCrossTierReconciler registerModule notice: ' . $e->getMessage());
            }
        }

        return $synced;
    }

    /** @param array<string, bool> $existingTables */
    private function syncPanelManagedModulesToWorkload(string $prefix, int $tierId, array $existingTables): int
    {
        $targetMod = $prefix . 'core_module_records';
        $cols = TierCatalogTableSyncHelper::resolveSharedColumnList($this->pdo, 'p_core_module_records', $targetMod);
        if ($cols === '') {
            return 0;
        }
        $desc = TierRegistry::findById($tierId, $this->projectRoot);
        $resolvedTier = AppTier::tryFromTierId($tierId);
        $tierName = $desc->name ?? $resolvedTier->value ?? 'panel';
        $allowsWorkflows = TierDescriptorCompatHelper::allowsModule($desc, 'workflows', $this->projectRoot);
        $excluded = array_values(array_unique(array_filter(
            array_merge(
                ['users', 'system_users'],
                MetadataCatalogRepairer::PANEL_ONLY_MODULES,
                EngineModuleTierGuard::getControlPlaneOnlyModules($this->pdo),
                EngineModuleTierGuard::getConfigurationModules($this->pdo)
            ),
            static fn(string $n): bool => preg_match('/^[a-z0-9_]+$/', $n) === 1
                && !($allowsWorkflows && $n === 'workflows')
        )));
        $exclSql = implode(', ', array_map(static fn(string $n): string => "'{$n}'", $excluded));
        $allowedNames = array_values(array_filter(
            TierDescriptorCompatHelper::modules($desc, $this->projectRoot),
            static fn(string $n): bool => preg_match('/^[a-z0-9_]+$/', $n) === 1 && !in_array($n, $excluded, true)
        ));
        $inSql = implode(', ', array_map(static fn(string $n): string => "'{$n}'", $allowedNames));
        $allowedClause = $allowedNames !== [] ? " OR `name` IN ({$inSql})" : '';

        $repairs = $this->execAffected(
            "INSERT IGNORE INTO `{$targetMod}` ({$cols}) SELECT {$cols} FROM `p_core_module_records` "
            . "WHERE (`tier_id` = {$tierId}{$allowedClause}) AND `name` NOT IN ({$exclSql}) "
            . "AND `name` NOT IN (SELECT `name` FROM (SELECT `name` FROM `{$targetMod}`) AS `en`) "
            . "AND `route_url` NOT IN (SELECT `route_url` FROM (SELECT `route_url` FROM `{$targetMod}`) AS `er`)"
        );
        $allPrefixes = TierRegistry::prefixes($this->projectRoot);
        foreach (TierCatalogTableSyncHelper::buildDynamicPrefixRewriteQueries(
            $targetMod, 'table_name', $prefix, $allPrefixes, "`tier_id` != {$tierId}"
        ) as $rewriteSql) {
            $repairs += $this->execAffected($rewriteSql);
        }
        $repairs += $this->execAffected(
            "DELETE FROM `{$targetMod}` WHERE `tier_id` != {$tierId} AND (`name` IN "
            . "(SELECT `name` FROM (SELECT `name` FROM `{$targetMod}` WHERE `tier_id` = {$tierId}) AS `dn`) "
            . "OR `route_url` IN (SELECT `route_url` FROM "
            . "(SELECT `route_url` FROM `{$targetMod}` WHERE `tier_id` = {$tierId}) AS `dr`))"
        );
        $repairs += $this->execAffected(
            "UPDATE IGNORE `{$targetMod}` SET `tier_id` = {$tierId}, `tier` = '{$tierName}' "
            . "WHERE `tier_id` != {$tierId}"
        );

        return $repairs + $this->syncAndPruneModuleScopedChildren($prefix, $targetMod, $allPrefixes, $existingTables);
    }

    /**
     * @param list<string>        $allPrefixes
     * @param array<string, bool> $existingTables
     */
    private function syncAndPruneModuleScopedChildren(
        string $prefix,
        string $targetMod,
        array $allPrefixes,
        array $existingTables,
    ): int {
        $repairs = 0;
        foreach (['core_section_records', 'core_field_records'] as $sfx) {
            [$src, $dst] = ['p_' . $sfx, $prefix . $sfx];
            if (!isset($existingTables[$src], $existingTables[$dst])) {
                continue;
            }
            $sCols = TierCatalogTableSyncHelper::resolveSharedColumnList($this->pdo, $src, $dst);
            $aCols = TierCatalogTableSyncHelper::resolveSharedColumnList($this->pdo, $src, $dst, 's');
            if ($sCols !== '' && $aCols !== '') {
                $repairs += $this->execAffected(
                    "INSERT IGNORE INTO `{$dst}` ({$sCols}) SELECT {$aCols} FROM `{$src}` s "
                    . "INNER JOIN `{$targetMod}` m ON m.`id` = s.`module_id`"
                );
            }
            $repairs += $this->execAffected(
                "DELETE FROM `{$dst}` WHERE `module_id` NOT IN (SELECT `id` FROM `{$targetMod}`)"
            );
        }
        if (isset($existingTables[$prefix . 'core_field_records'])) {
            foreach (TierCatalogTableSyncHelper::buildDynamicPrefixRewriteQueries(
                $prefix . 'core_field_records',
                'relation_table',
                $prefix,
                $allPrefixes
            ) as $sql) {
                $repairs += $this->execAffected($sql);
            }
        }
        if (isset($existingTables[$prefix . 'core_relation_mm_records'])) {
            foreach (TierCatalogTableSyncHelper::buildDynamicPrefixRewriteQueries(
                $prefix . 'core_relation_mm_records',
                'intermediate_table',
                $prefix,
                $allPrefixes
            ) as $sql) {
                $repairs += $this->execAffected($sql);
            }
        }

        return $repairs;
    }

    private function execAffected(string $sql): int
    {
        try {
            $affected = $this->pdo->exec($sql);

            return $affected === false ? 0 : $affected;
        } catch (PDOException $e) {
            error_log('MetadataCrossTierReconciler SQL error: ' . $e->getMessage());

            return 0;
        }
    }
}
