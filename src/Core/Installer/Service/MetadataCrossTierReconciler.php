<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Compiler\TierApiCompilerService;
use App\Core\Api\Application\Service\EngineModuleTierGuard;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Module\Application\Service\ModuleAutoRegistrar;
use App\Core\Module\Application\Service\ModuleRegistrar;
use App\Core\Sync\Domain\Policy\SharedRecordPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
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

        foreach (TierRegistry::workloadPrefixIdMap() as $prefix => $tierId) {
            if (!isset($existingTables[$prefix . 'core_module_records'])) {
                continue;
            }
            $tier = AppTier::tryFromTierId($tierId);
            if ($tier !== null) {
                $repairs += $this->registerMissingWorkloadManifestModules($prefix, $tier->profileName());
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
            $this->purgeRetiredWorkloadEngineApis($existingTables);
            TierPhysicalTableSynchronizer::synchronize($this->pdo);
        }
        foreach ($targets as $profile => $tierConfig) {
            $tier = AppTier::tryFromProfile($profile);
            if ($tier !== null && isset($existingTables[$tierConfig['prefix'] . 'core_api_methods'])) {
                (new TierApiCompilerService($this->pdo, $this->projectRoot))->compileTier($tier);
            }
        }
    }

    /** @param array<string, bool> $existingTables */
    private function purgeRetiredWorkloadEngineApis(array $existingTables): void
    {
        if (!isset($existingTables['p_core_api_methods'])) {
            return;
        }
        foreach (TierRegistry::workloadPrefixes() as $prefix) {
            [$mTbl, $tmTbl] = [$prefix . 'core_api_methods', $prefix . 'core_tier_api_methods'];
            if (!isset($existingTables[$mTbl])) {
                continue;
            }
            $this->execAffected(
                "DELETE FROM `{$mTbl}` WHERE `method_code` LIKE 'engine.%' "
                . 'AND `method_code` NOT IN (SELECT `method_code` FROM `p_core_api_methods`)'
            );
            if (isset($existingTables[$tmTbl])) {
                $this->execAffected(
                    "DELETE FROM `{$tmTbl}` WHERE `api_method_id` NOT IN (SELECT `id` FROM `{$mTbl}`)"
                );
            }
        }
    }

    /** @param array<string, bool> $existingTables */
    private function normalizeCatalogSharedFlagsAndPicklists(array $existingTables): int
    {
        $repairs = 0;
        foreach (TierRegistry::prefixes() as $pfx) {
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
        }
        foreach (['h_', 's_'] as $pfx) {
            $dst = $pfx . 'core_picklist_value_records';
            if (!isset($existingTables['p_core_picklist_value_records'], $existingTables[$dst])) {
                continue;
            }
            $repairs += $this->execAffected(
                "DELETE FROM `{$dst}` WHERE `id` BETWEEN 255 AND 259 AND `picklist_id` = 90"
            );
            $cols = TierCatalogTableSyncHelper::resolveSharedColumnList(
                $this->pdo,
                'p_core_picklist_value_records',
                $dst
            );
            if ($cols !== '') {
                $repairs += $this->execAffected(
                    "REPLACE INTO `{$dst}` ({$cols}) SELECT {$cols} FROM `p_core_picklist_value_records` "
                    . 'WHERE `id` BETWEEN 250 AND 275 OR `id` BETWEEN 390 AND 405 OR `id` IN (1190, 1191)'
                );
            }
        }

        return $repairs;
    }

    private function registerMissingWorkloadManifestModules(string $prefix, string $profile): int
    {
        $modTable = SqlIdentifierValidator::quote($prefix . 'core_module_records');
        $existingNames = $this->fetchColumnStrings("SELECT `name` FROM {$modTable}");
        $existingMap = array_fill_keys($existingNames, true);
        $registrar = new ModuleRegistrar($this->pdo, $prefix);
        $added = 0;

        foreach (ModuleAutoRegistrar::discoverModulePackages($this->projectRoot, $profile) as $pkg) {
            $manifest = $pkg['manifest'];
            if (isset($existingMap[$manifest->getName()])) {
                continue;
            }
            try {
                $registrar->upsertModuleRecord($manifest, 1);
                $existingMap[$manifest->getName()] = true;
                $added++;
            } catch (Exception $e) {
                error_log('MetadataCrossTierReconciler registerModule notice: ' . $e->getMessage());
            }
        }

        return $added;
    }

    /** @param array<string, bool> $existingTables */
    private function syncPanelManagedModulesToWorkload(string $prefix, int $tierId, array $existingTables): int
    {
        $targetMod = $prefix . 'core_module_records';
        $cols = TierCatalogTableSyncHelper::resolveSharedColumnList($this->pdo, 'p_core_module_records', $targetMod);
        if ($cols === '') {
            return 0;
        }
        $resolvedTier = AppTier::tryFromTierId($tierId);
        $tierName = $resolvedTier !== null ? $resolvedTier->value : 'panel';
        $cpOnly = array_values(array_filter(
            EngineModuleTierGuard::getControlPlaneOnlyModules($this->pdo),
            static fn(string $n): bool => preg_match('/^[a-z0-9_]+$/', $n) === 1
        ));
        $excluded = array_merge(['users', 'system_users'], $cpOnly);
        $exclSql = implode(', ', array_map(static fn(string $n): string => "'{$n}'", $excluded));

        $repairs = $this->execAffected(
            "REPLACE INTO `{$targetMod}` ({$cols}) SELECT {$cols} FROM `p_core_module_records` "
            . "WHERE `id` = 94 AND `name` = 'categories'"
        );
        $repairs += $this->execAffected(
            "INSERT IGNORE INTO `{$targetMod}` ({$cols}) SELECT {$cols} FROM `p_core_module_records` "
            . "WHERE (`tier_id` = {$tierId} OR `tier_id` = 0 OR (`tier_id` = 1 AND `is_panel_managed` = 1)) "
            . "AND `name` NOT IN ({$exclSql}) "
            . "AND `name` NOT IN (SELECT `name` FROM (SELECT `name` FROM `{$targetMod}`) AS `en`) "
            . "AND `route_url` NOT IN (SELECT `route_url` FROM (SELECT `route_url` FROM `{$targetMod}`) AS `er`)"
        );
        $repairs += $this->execAffected(
            "UPDATE `{$targetMod}` SET `table_name` = CONCAT('{$prefix}', SUBSTRING(`table_name`, 3)), "
            . "`tier_id` = {$tierId}, `tier` = '{$tierName}' "
            . "WHERE `tier_id` != {$tierId}"
        );
        $repairs += $this->syncAndPruneModuleScopedChildren($prefix, $targetMod, $existingTables);

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function syncAndPruneModuleScopedChildren(
        string $prefix,
        string $targetMod,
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
            $fld = $prefix . 'core_field_records';
            $repairs += $this->execAffected(
                "UPDATE `{$fld}` SET `relation_table` = CONCAT('{$prefix}', SUBSTRING(`relation_table`, 3)) "
                . "WHERE `relation_table` LIKE 'p\_%'"
            );
        }

        return $repairs;
    }

    /** @return list<string> */
    private function fetchColumnStrings(string $sql): array
    {
        try {
            $stmt = $this->pdo->query($sql);
            if ($stmt === false) {
                return [];
            }

            return array_values(array_filter(
                array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)),
                static fn(string $v): bool => $v !== ''
            ));
        } catch (PDOException $e) {
            error_log('MetadataCrossTierReconciler query notice: ' . $e->getMessage());

            return [];
        }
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
