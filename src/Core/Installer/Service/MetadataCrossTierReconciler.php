<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\{Application\Compiler\TierApiCompilerService, Application\Service\EngineModuleTierGuard};
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\BootstrapModuleCatalogConfig;
use App\Core\Installer\PostInstall\TierApiMethodsPostInstallHook;
use App\Core\Module\Application\Service\{ModuleAutoRegistrar, ModuleRegistrar};
use App\Core\Sync\Domain\Policy\SharedRecordPolicy;
use App\Core\Tier\{Application\Policy\TierDescriptorCompatHelper, Domain\Model\AppTier, Domain\Service\TierRegistry};
use Exception;
use PDO;
use PDOException;

/** Reconciles workload manifest modules, Panel-managed catalogs, and shared/scope columns on upgrades. */
final readonly class MetadataCrossTierReconciler
{
    public function __construct(private PDO $pdo, private string $projectRoot) {}

    /** @param array<string, bool> $existingTables Lowercase map of live tables. */
    public function reconcile(string $driver, array $existingTables): int
    {
        if ($driver !== 'mysql' || $existingTables === []) { return 0; }
        $hasPanel = isset($existingTables[AppTier::panel()->coreTable('module_records')]);
        TierCatalogTableSyncHelper::resetMemoryState();
        TierCatalogTableSyncHelper::preloadMysqlColumns($this->pdo);
        $repairs = 0;
        foreach (TierRegistry::workloadPrefixIdMap($this->projectRoot) as $prefix => $tierId) {
            if (!isset($existingTables[$prefix . 'core_module_records'])) { continue; }
            $desc = TierRegistry::findById($tierId, $this->projectRoot);
            $profile = $desc->name ?? AppTier::tryFromTierId($tierId)?->profileName() ?? '';
            if ($profile !== '') {
                $repairs += $this->registerMissingWorkloadManifestModules($prefix, $profile, $desc, $hasPanel);
            }
            $repairs += $hasPanel
                ? $this->syncPanelManagedModulesToWorkload($prefix, $tierId, $existingTables)
                : $this->normalizeIsolatedWorkloadCatalog($prefix, $tierId, $profile, $existingTables);
        }

        $schemaMap = TierCatalogTableSyncHelper::loadTableColumnsMap($this->pdo, $driver);
        SystemSharedFieldProvisioner::applyCombinedSystemColumns($this->pdo, $schemaMap, $driver);
        $repairs += SystemOwnershipFieldProvisioner::synchronize($this->pdo, $schemaMap);
        $repairs += SystemSharedFieldProvisioner::synchronize($this->pdo, $schemaMap);
        $repairs += (new RecordScopeIndexProvisioner($this->pdo))
            ->synchronize(TierCatalogTableSyncHelper::loadTableColumnsMap($this->pdo, $driver));
        $repairs += $this->normalizeCatalogSharedFlagsAndPicklists($existingTables);
        LogModuleOwnershipFieldPruner::prune($this->pdo, $this->projectRoot, $existingTables);

        return $repairs;
    }

    /** @param array<string, array{id: int, name: string, prefix: string, label: string}> $targets */
    public function finalizeTierApiCatalogs(
        string $driver, array $targets, array $existingTables, bool $fullClusterSync,
    ): void {
        $panelMod = AppTier::panel()->coreTable('module_records');
        if ($fullClusterSync && $driver === 'mysql' && isset($existingTables[$panelMod])) {
            $this->rebuildClusterApiCatalogs($targets, $existingTables);
            return;
        }
        $hook = new TierApiMethodsPostInstallHook();
        foreach ($targets as $profile => $tierConfig) {
            $tier = AppTier::tryFromProfile($profile);
            $pfx = $tierConfig['prefix'];
            if ($tier === null || !isset($existingTables[$pfx . 'core_api_methods'])) {
                continue;
            }
            if ($driver === 'mysql') {
                $this->resetTierApiTables($pfx, $existingTables);
                $hook->execute($this->pdo, $pfx, $tierConfig, ['project_root' => $this->projectRoot]);
            }
            $this->compileAndTrimTierApi($tier, $pfx, $driver === 'mysql', $existingTables);
        }
    }

    /** @param array<string, array{id: int, name: string, prefix: string, label: string}> $targets */
    private function rebuildClusterApiCatalogs(array $targets, array $existingTables): void
    {
        foreach (TierRegistry::prefixes($this->projectRoot) as $pfx) {
            $this->resetTierApiTables($pfx, $existingTables);
        }
        $hdMod = AppTier::helpdesk()->coreTable('module_records');
        if (isset($existingTables[$hdMod])) {
            $sql = "UPDATE `{$hdMod}` SET `has_grid` = 1 WHERE `id` = 2109 AND `name` = 'process_targets'";
            $this->execAffected($sql);
        }
        $shopMod = AppTier::shop()->coreTable('module_records');
        if (isset($existingTables[$shopMod])) {
            $sql = "UPDATE `{$shopMod}` SET `has_nested_set` = 1 WHERE `id` = 122 AND `name` = 'shop_categories'";
            $this->execAffected($sql);
        }
        $hook = new TierApiMethodsPostInstallHook();
        foreach ($targets as $tierConfig) {
            if (isset($existingTables[$tierConfig['prefix'] . 'core_api_methods'])) {
                $hook->execute($this->pdo, $tierConfig['prefix'], $tierConfig, ['project_root' => $this->projectRoot]);
            }
        }
        TierPhysicalTableSynchronizer::synchronize($this->pdo);
        LogModuleOwnershipFieldPruner::prune($this->pdo, $this->projectRoot, $existingTables);
        foreach ($targets as $profile => $tierConfig) {
            $tier = AppTier::tryFromProfile($profile);
            if ($tier !== null && isset($existingTables[$tierConfig['prefix'] . 'core_api_methods'])) {
                $this->compileAndTrimTierApi($tier, $tierConfig['prefix'], true, $existingTables);
            }
        }
    }

    /** @param array<string, bool> $existingTables */
    private function compileAndTrimTierApi(AppTier $tier, string $pfx, bool $isMysql, array $existingTables): void
    {
        (new TierApiCompilerService($this->pdo, $this->projectRoot))->compileTier($tier);
        if ($isMysql && !$tier->isControlPlane() && isset($existingTables[$pfx . 'core_tier_api_methods'])) {
            $this->execAffected(
                "UPDATE `{$pfx}core_api_methods` m INNER JOIN `{$pfx}core_tier_api_methods` tm "
                . 'ON tm.`api_method_id` = m.`id` SET m.`fields_read_json` = NULL, '
                . "m.`fields_write_json` = NULL WHERE tm.`is_enabled` = 0 AND m.`method_code` LIKE 'engine.%'"
            );
        }
    }

    /** @param array<string, bool> $existingTables */
    private function resetTierApiTables(string $pfx, array $existingTables): void
    {
        foreach (['core_tier_api_methods', 'core_api_methods'] as $sfx) {
            if (isset($existingTables[$pfx . $sfx])) {
                $this->execAffected("DELETE FROM `{$pfx}{$sfx}`");
                $this->execAffected("ALTER TABLE `{$pfx}{$sfx}` AUTO_INCREMENT = 1");
            }
        }
    }

    /** @param array<string, bool> $existingTables */
    private function normalizeCatalogSharedFlagsAndPicklists(array $existingTables): int
    {
        $repairs = 0;
        foreach (TierRegistry::prefixes($this->projectRoot) as $pfx) {
            foreach (['core_module_records', 'core_field_records', 'core_action_records'] as $sfx) {
                if (isset($existingTables[$pfx . $sfx])) {
                    $repairs += $this->execAffected("UPDATE `{$pfx}{$sfx}` SET `is_shared` = 0 WHERE `is_shared` != 0");
                }
            }
            if (isset($existingTables[$pfx . 'core_field_records'])) {
                $def = SharedRecordPolicy::resolveDefaultForTier($pfx);
                $repairs += $this->execAffected(
                    "UPDATE `{$pfx}core_field_records` SET `default_value` = '{$def}' "
                    . "WHERE `field_key` = 'is_shared' AND (`default_value` IS NULL OR `default_value` != '{$def}')"
                );
            }
        }
        $panelPkv = AppTier::panel()->coreTable('picklist_value_records');
        if (isset($existingTables[$panelPkv])) {
            $sql = "UPDATE `{$panelPkv}` SET `stage_category` = 'won' WHERE `id` IN (270, 271) AND `picklist_id` = 67";
            $repairs += $this->execAffected($sql) + $this->syncNonCrmWorkloadPicklists($existingTables);
        }
        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function syncNonCrmWorkloadPicklists(array $existingTables): int
    {
        [$repairs, $crmPfx] = [0, AppTier::crm()->prefix()];
        [$pPk, $pPkv] = [
            AppTier::panel()->coreTable('picklist_records'), AppTier::panel()->coreTable('picklist_value_records'),
        ];
        foreach (TierRegistry::workloadPrefixes($this->projectRoot) as $pfx) {
            if (isset($existingTables[$pPk], $existingTables[$pfx . 'core_picklist_records'])) {
                $pkCols = TierCatalogTableSyncHelper::resolveSharedColumnList(
                    $this->pdo, $pPk, $pfx . 'core_picklist_records'
                );
                if ($pkCols !== '') {
                    $repairs += $this->execAffected("REPLACE INTO `{$pfx}core_picklist_records` ({$pkCols}) "
                        . "SELECT {$pkCols} FROM `{$pPk}` WHERE `id` >= 1280");
                }
            }
            $dst = $pfx . 'core_picklist_value_records';
            $cols = isset($existingTables[$dst])
                ? TierCatalogTableSyncHelper::resolveSharedColumnList($this->pdo, $pPkv, $dst) : '';
            if ($cols === '') { continue; }
            $repairs += $this->execAffected("REPLACE INTO `{$dst}` ({$cols}) SELECT {$cols} FROM `{$pPkv}` "
                . 'WHERE `picklist_id` IN (182, 1280, 1281, 1285, 1295, 1300, 1305)');
            if ($pfx !== $crmPfx) {
                $repairs += $this->execAffected("DELETE FROM `{$dst}` WHERE `id` BETWEEN 255 AND 259 "
                    . 'AND `picklist_id` = 90') + $this->execAffected("REPLACE INTO `{$dst}` ({$cols}) "
                    . "SELECT {$cols} FROM `{$pPkv}` WHERE `id` BETWEEN 250 AND 275 "
                    . 'OR `id` BETWEEN 390 AND 405 OR `id` IN (1190, 1191)');
            }
        }
        $hdPk = AppTier::helpdesk()->coreTable('picklist_records');
        if (isset($existingTables[$pPk], $existingTables[$hdPk])) {
            $repairs += $this->execAffected("UPDATE `{$hdPk}` d INNER JOIN `{$pPk}` s ON s.`id` = d.`id` "
                . 'SET d.`label` = s.`label`, d.`description` = s.`description` WHERE d.`is_system` = 1 '
                . "AND (d.`label` != s.`label` OR COALESCE(d.`description`, '') != COALESCE(s.`description`, ''))");
        }
        return $repairs;
    }

    private function registerMissingWorkloadManifestModules(
        string $prefix, string $profile, mixed $desc, bool $hasPanel = true,
    ): int {
        $existingMap = $this->loadExistingModuleNameMap(SqlIdentifierValidator::quote($prefix . 'core_module_records'));
        $registrar = new ModuleRegistrar($this->pdo, $prefix);
        $sysWorkload = BootstrapModuleCatalogConfig::getStringList('workload_system_modules');
        $synced = 0;
        foreach (ModuleAutoRegistrar::discoverModulePackages($this->projectRoot, $profile) as $pkg) {
            $modName = $pkg['manifest']->getName();
            $isPanelOwned = $pkg['manifest']->getTier() === 'panel';
            $isOwnTierMod = $pkg['manifest']->getTier() === $profile;
            $isOwnTierUsers = $modName === 'users' && $isOwnTierMod;
            $isWorkloadSys = in_array($modName, $sysWorkload, true);
            $skipExisting = isset($existingMap[$modName]) && (!$hasPanel || $isPanelOwned);
            if ($skipExisting || (!$hasPanel && !$isOwnTierMod && !$isWorkloadSys)
                || (!$isOwnTierUsers && !$isWorkloadSys
                    && !TierDescriptorCompatHelper::allowsModule($desc, $modName, $this->projectRoot))
            ) {
                continue;
            }
            try {
                $registrar->upsertModuleRecord($pkg['manifest'], 1);
                [$existingMap[$modName], $synced] = [true, $synced + 1];
            } catch (Exception $e) {
                error_log('MetadataCrossTierReconciler registerModule notice: ' . $e->getMessage());
            }
        }
        return $synced;
    }

    /** @return array<string, bool> */
    private function loadExistingModuleNameMap(string $qMod): array
    {
        try {
            $stmt = $this->pdo->query("SELECT `name` FROM {$qMod}");
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
            return array_fill_keys(array_filter($rows, static fn($v): bool => is_string($v) && $v !== ''), true);
        } catch (PDOException $e) {
            error_log('MetadataCrossTierReconciler existing module lookup notice: ' . $e->getMessage());
            return [];
        }
    }

    /** @param array<string, bool> $existingTables */
    private function syncPanelManagedModulesToWorkload(string $prefix, int $tierId, array $existingTables): int
    {
        [$panelMod, $targetMod] = [AppTier::panel()->coreTable('module_records'), $prefix . 'core_module_records'];
        $cols = TierCatalogTableSyncHelper::resolveSharedColumnList($this->pdo, $panelMod, $targetMod);
        if ($cols === '') {
            return 0;
        }
        $desc = TierRegistry::findById($tierId, $this->projectRoot);
        $tierName = $desc->name ?? AppTier::tryFromTierId($tierId)->value ?? 'panel';
        $sysWorkload = BootstrapModuleCatalogConfig::getStringList('workload_system_modules');
        $allowsWf = TierDescriptorCompatHelper::allowsModule($desc, 'workflows', $this->projectRoot);
        $rawExcl = ['system_users', ...BootstrapModuleCatalogConfig::PANEL_ONLY_MODULES,
            ...EngineModuleTierGuard::getControlPlaneOnlyModules($this->pdo),
            ...EngineModuleTierGuard::getConfigurationModules($this->pdo)];
        $excluded = array_values(array_unique(array_filter(
            $rawExcl,
            static fn(string $n): bool => preg_match('/^[a-z0-9_]+$/', $n) === 1
                && $n !== 'users' && !in_array($n, $sysWorkload, true) && !($allowsWf && $n === 'workflows')
        )));
        $exclSql = implode(', ', array_map(static fn(string $n): string => "'{$n}'", $excluded));
        $allowedNames = array_values(array_unique(array_filter(
            [...$sysWorkload, ...TierDescriptorCompatHelper::modules($desc, $this->projectRoot)],
            static fn(string $n): bool => preg_match('/^[a-z0-9_]+$/', $n) === 1 && !in_array($n, $excluded, true)
        )));
        $inSql = implode(', ', array_map(static fn(string $n): string => "'{$n}'", $allowedNames));
        $allowedClause = $allowedNames !== [] ? " OR `name` IN ({$inSql})" : '';
        $repairs = $this->execAffected(
            "INSERT IGNORE INTO `{$targetMod}` ({$cols}) SELECT {$cols} FROM `{$panelMod}` "
            . "WHERE (`tier_id` = {$tierId}{$allowedClause}) AND `name` NOT IN ({$exclSql}) "
            . "AND `name` NOT IN (SELECT `name` FROM (SELECT `name` FROM `{$targetMod}`) AS `en`) "
            . "AND `route_url` NOT IN (SELECT `route_url` FROM (SELECT `route_url` FROM `{$targetMod}`) AS `er`)"
        );
        $allPfx = TierRegistry::prefixes($this->projectRoot);
        $repairs += $this->rewriteModuleTableAndTierOwnership($targetMod, $prefix, $tierId, $tierName, $allPfx, true);

        return $repairs + $this->syncAndPruneModuleScopedChildren($prefix, $targetMod, $allPfx, $existingTables);
    }

    /** @param list<string> $allPrefixes */
    private function syncAndPruneModuleScopedChildren(
        string $prefix, string $targetMod, array $allPrefixes, array $existingTables,
    ): int {
        $repairs = 0;
        $panelPfx = AppTier::panel()->prefix();
        foreach (['core_section_records', 'core_field_records'] as $sfx) {
            [$src, $dst] = [$panelPfx . $sfx, $prefix . $sfx];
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

        foreach (['core_filter_records', 'core_inventory_field_records'] as $childSfx) {
            if (isset($existingTables[$prefix . $childSfx])) {
                $repairs += $this->execAffected(
                    "DELETE FROM `{$prefix}{$childSfx}` WHERE `module_id` NOT IN (SELECT `id` FROM `{$targetMod}`)"
                );
            }
        }

        return $repairs + $this->rewriteWorkloadRelationPrefixes($prefix, $allPrefixes, $existingTables);
    }

    /** @param array<string, bool> $existingTables */
    private function normalizeIsolatedWorkloadCatalog(
        string $prefix, int $tierId, string $profile, array $existingTables,
    ): int {
        $targetMod = $prefix . 'core_module_records';
        $tierName = $profile !== '' ? $profile : (AppTier::tryFromTierId($tierId)->value ?? 'panel');
        $allPfx = TierRegistry::prefixes($this->projectRoot);
        $cpSql = implode(', ', array_map(
            static fn(string $n): string => "'{$n}'", BootstrapModuleCatalogConfig::PANEL_ONLY_MODULES
        ));
        $repairs = $this->execAffected("DELETE FROM `{$targetMod}` WHERE `name` IN ({$cpSql})")
            + $this->rewriteModuleTableAndTierOwnership($targetMod, $prefix, $tierId, $tierName, $allPfx, false)
            + $this->execAffected(
                "UPDATE `{$targetMod}` SET `is_configuration` = 0, `is_panel_managed` = 1, "
                . "`system_key` = 'panel.categories', `allowed_hosts` = '[1]' WHERE `id` = 94 AND `name` = 'categories'"
            );
        $childSuffixes = [
            'core_section_records', 'core_field_records', 'core_filter_records', 'core_inventory_field_records',
        ];
        foreach ($childSuffixes as $sfx) {
            if (isset($existingTables[$prefix . $sfx])) {
                $repairs += $this->execAffected(
                    "DELETE FROM `{$prefix}{$sfx}` WHERE `module_id` NOT IN (SELECT `id` FROM `{$targetMod}`)"
                );
            }
        }
        return $repairs + $this->rewriteWorkloadRelationPrefixes($prefix, $allPfx, $existingTables);
    }

    /** @param list<string> $allPrefixes */
    private function rewriteModuleTableAndTierOwnership(
        string $targetMod, string $prefix, int $tierId, string $tierName, array $allPrefixes, bool $dedupeByTier,
    ): int {
        $queries = TierCatalogTableSyncHelper::buildDynamicPrefixRewriteQueries(
            $targetMod, 'table_name', $prefix, $allPrefixes, "`tier_id` != {$tierId}"
        );
        $repairs = array_sum(array_map($this->execAffected(...), $queries));
        if ($dedupeByTier) {
            $repairs += $this->execAffected(
                "DELETE FROM `{$targetMod}` WHERE `tier_id` != {$tierId} AND (`name` IN "
                . "(SELECT `name` FROM (SELECT `name` FROM `{$targetMod}` WHERE `tier_id` = {$tierId}) AS `dn`) "
                . "OR `route_url` IN (SELECT `route_url` FROM "
                . "(SELECT `route_url` FROM `{$targetMod}` WHERE `tier_id` = {$tierId}) AS `dr`))"
            );
        }
        return $repairs + $this->execAffected("UPDATE IGNORE `{$targetMod}` SET `tier_id` = {$tierId}, "
            . "`tier` = '{$tierName}' WHERE `tier_id` != {$tierId}");
    }

    /** @param list<string> $allPrefixes */
    private function rewriteWorkloadRelationPrefixes(string $prefix, array $allPrefixes, array $existingTables): int
    {
        $repairs = 0;
        foreach ([['core_field_records', 'relation_table'], ['core_relation_mm_records', 'intermediate_table']] as $p) {
            if (isset($existingTables[$prefix . $p[0]])) {
                $q = TierCatalogTableSyncHelper::buildDynamicPrefixRewriteQueries(
                    $prefix . $p[0], $p[1], $prefix, $allPrefixes
                );
                $repairs += array_sum(array_map($this->execAffected(...), $q));
            }
        }
        return $repairs;
    }

    private function execAffected(string $sql): int
    {
        try { return (int) ($this->pdo->exec($sql) ?: 0); } catch (PDOException $e) {
            error_log('MetadataCrossTierReconciler SQL error: ' . $e->getMessage());
            return 0;
        }
    }
}
