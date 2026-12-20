<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * Non-destructive `A -> B` upgrade reconciler for renamed declarative columns.
 *
 * Backfills renamed target columns (`nbp_table_no -> rate_table_no`, `paczkomat_code -> locker_code`)
 * before index reconciliation and drops migrated legacy columns on MySQL/MariaDB once indexes have
 * been migrated onto the canonical target columns.
 */
final readonly class LegacyColumnRenameReconciler
{
    private const string LOG_PREFIX = '[LegacyColumnRenameReconciler] ';

    /** @var list<array{suffix: string, legacy_col: string, target_col: string, relax_mysql_type: ?string}> */
    private const array RENAME_RULES = [
        ['suffix' => 'mod_currencies_records', 'legacy_col' => 'nbp_table_no',
            'target_col' => 'rate_table_no', 'relax_mysql_type' => null],
        ['suffix' => 'mod_currency_rates_history', 'legacy_col' => 'nbp_table_no',
            'target_col' => 'rate_table_no', 'relax_mysql_type' => 'VARCHAR(64) NULL DEFAULT NULL'],
        ['suffix' => 'mod_customer_addresses_records', 'legacy_col' => 'paczkomat_code',
            'target_col' => 'locker_code', 'relax_mysql_type' => null],
    ];
    public function __construct(private PDO $pdo, private SchemaDriverIntrospector $introspector) {}

    public static function isLegacyRenamedColumn(string $tableName, string $colName): bool
    {
        foreach (self::RENAME_RULES as $rule) {
            if (str_ends_with($tableName, $rule['suffix']) && $rule['legacy_col'] === $colName) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $tableNames
     */
    public function reconcileTables(array $tableNames, string $driver): int
    {
        $this->introspector->resetCache();
        $liveTables = $this->introspector->fetchLiveTables($driver);
        $reconciled = 0;

        foreach (array_unique($tableNames) as $tableName) {
            if (!isset($liveTables[$tableName])) {
                continue;
            }
            $reconciled += $this->reconcileSingleTable($tableName, $driver);
            if ($driver !== 'sqlite' && str_ends_with($tableName, '_core_module_records')) {
                $reconciled += $this->dropOutOfOrderModuleRecordsIndexes($tableName, $driver);
            }
        }
        if ($driver !== 'sqlite' && isset($liveTables[AppTier::shop()->moduleTable('categories')])) {
            $reconciled += $this->dropLegacyShopCategoriesIndexes($driver);
        }
        $reconciled += (new LegacyColumnMetadataReconciler($this->pdo, $this->introspector))
            ->reconcileAll($liveTables, $driver);

        return $reconciled;
    }

    /**
     * Drops migrated legacy columns on MySQL/MariaDB after target columns and indexes are aligned.
     *
     * @param list<string>                                                                       $tableNames
     * @param array<string, array{columns?: array<string, mixed>, indexes: array<string, mixed>}> $expectedTables
     */
    public function dropMigratedLegacyColumns(array $tableNames, string $driver, array $expectedTables = []): int
    {
        if ($driver === 'sqlite') {
            return 0;
        }
        $this->introspector->resetCache();
        $liveTables = $this->introspector->fetchLiveTables($driver);
        $dropped = (new LegacyColumnMetadataReconciler($this->pdo, $this->introspector))
            ->reconcileAll($liveTables, $driver);
        $dropped += (new LegacyCoOwnersColumnDropReconciler($this->pdo, $this->introspector))
            ->reconcileAndDrop($liveTables, $expectedTables, $driver);

        foreach (array_unique($tableNames) as $tableName) {
            if (isset($liveTables[$tableName])) {
                $dropped += $this->dropTableLegacyColumns($tableName, $driver);
            }
        }

        return $dropped + $this->reconcileLegacyWorkloadArtifacts($liveTables, $driver, $expectedTables);
    }

    private function dropTableLegacyColumns(string $tableName, string $driver): int
    {
        $liveCols = $this->introspector->fetchLiveColumns($tableName, $driver);
        $qTbl = SqlIdentifierValidator::quote($tableName);
        $dropped = 0;
        foreach (self::RENAME_RULES as $rule) {
            [$legacy, $target] = [$rule['legacy_col'], $rule['target_col']];
            if (!str_ends_with($tableName, $rule['suffix']) || !isset($liveCols[$legacy], $liveCols[$target])) {
                continue;
            }
            if (!$this->isRenameCopyVerified($qTbl, $legacy, $target)) {
                error_log(self::LOG_PREFIX . "Keeping {$tableName}.{$legacy}: uncopied rows remain.");
                continue;
            }
            if ($this->execSafe("ALTER TABLE {$qTbl} DROP COLUMN " . SqlIdentifierValidator::quote($legacy))) {
                $dropped++;
            }
        }
        return $dropped;
    }
    private function isRenameCopyVerified(string $qTbl, string $legacy, string $target): bool
    {
        [$qL, $qT] = [SqlIdentifierValidator::quote($legacy), SqlIdentifierValidator::quote($target)];
        try {
            $s = $this->pdo->query(
                "SELECT COUNT(*) FROM {$qTbl} WHERE {$qL} IS NOT NULL AND {$qL} <> '' AND ({$qT} IS NULL OR {$qT} = '')"
            );
            return $s !== false && (int) $s->fetchColumn() === 0;
        } catch (Exception $e) { error_log(self::LOG_PREFIX . $e->getMessage()); return false; }
    }

    /**
     * @param array<string, bool>                                 $liveTables
     * @param array<string, array{indexes: array<string, mixed>}> $expectedTables
     */
    private function reconcileLegacyWorkloadArtifacts(
        array $liveTables,
        string $driver,
        array $expectedTables = [],
    ): int {
        $shopPrefix = AppTier::shop()->prefix();
        $changes = 0;
        if (isset($liveTables[AppTier::shop()->moduleTable('categories')])) {
            $changes += $this->ensureShopCategoriesParentForeignKey();
        }
        foreach (array_keys($liveTables) as $tbl) {
            if (str_ends_with($tbl, '_core_geocode_cache')) {
                $changes += $this->pruneGeocodeCacheSystemColumns($tbl, $driver);
            }
            $expIdx = $expectedTables[$tbl]['indexes'] ?? [];
            if ($expIdx !== []) {
                $changes += $this->repositionTableTrailingSharedIndex($tbl, array_keys($expIdx), $driver);
            }
        }
        foreach (['mod_orders_inventory', 'mod_coupon_usages_records', 'mod_coupons_records'] as $retSfx) {
            $retTbl = $shopPrefix . $retSfx;
            if (isset($liveTables[$retTbl]) && $this->isTableEmpty($retTbl)
                && $this->execSafe("DROP TABLE `{$retTbl}`")
            ) {
                $this->revokeDroppedShopTableGrants($retTbl, $driver);
                $changes++;
            }
        }

        return $changes;
    }

    /** @param list<string> $expectedNames */
    private function repositionTableTrailingSharedIndex(string $tableName, array $expectedNames, string $driver): int
    {
        $lastExp = $expectedNames[count($expectedNames) - 1] ?? '';
        if (!str_ends_with($lastExp, '_shared')) {
            return 0;
        }
        $this->introspector->resetCache();
        $liveIndexes = $this->introspector->fetchLiveIndexes($tableName, $driver);
        $sharedDef = $liveIndexes[$lastExp] ?? null;
        if ($sharedDef === null || $sharedDef['columns'] !== ['is_shared']) {
            return 0;
        }
        $maxPreceding = -1;
        foreach (array_slice($expectedNames, 0, -1) as $precName) {
            if (isset($liveIndexes[$precName])) {
                $maxPreceding = max($maxPreceding, $liveIndexes[$precName]['order']);
            }
        }
        [$qTbl, $qIdx] = [SqlIdentifierValidator::quote($tableName), SqlIdentifierValidator::quote($lastExp)];

        return (
            $sharedDef['order'] < $maxPreceding
            && $this->execSafe("ALTER TABLE {$qTbl} DROP INDEX {$qIdx}")
            && $this->execSafe("ALTER TABLE {$qTbl} ADD INDEX {$qIdx} (`is_shared`)")
        ) ? 1 : 0;
    }

    private function dropOutOfOrderModuleRecordsIndexes(string $tableName, string $driver): int
    {
        $liveIdx = $this->introspector->fetchLiveIndexes($tableName, $driver);
        $tierOrd = $liveIdx['idx_module_tier_id']['order'] ?? -1;
        $cfgOrd = $liveIdx['idx_module_is_configuration']['order'] ?? PHP_INT_MAX;
        if ($tierOrd < 0 || $cfgOrd < $tierOrd) {
            return 0;
        }
        $qTbl = SqlIdentifierValidator::quote($tableName);
        $tail = ['idx_module_is_configuration', 'idx_module_tier_id', 'idx_module_tier', 'idx_module_type',
            'idx_module_is_active', 'idx_module_special_access', 'idx_module_created_by', 'idx_module_owner',
            'idx_p_core_module_records_shared'];
        $dropped = 0;
        foreach ($tail as $idxName) {
            if (isset($liveIdx[$idxName]) && $this->execSafe(
                "ALTER TABLE {$qTbl} DROP INDEX " . SqlIdentifierValidator::quote($idxName)
            )) {
                $dropped++;
            }
        }

        return $dropped;
    }

    private function dropLegacyShopCategoriesIndexes(string $driver): int
    {
        $shopPrefix = AppTier::shop()->prefix();
        $liveIndexes = $this->introspector->fetchLiveIndexes(AppTier::shop()->moduleTable('categories'), $driver);
        $legacyNames = [
            'uk_c_categories_lang_slug', 'idx_c_categories_slug', 'idx_c_categories_parent',
            'idx_c_categories_nested', 'idx_c_categories_path', 'idx_c_categories_lang_assoc',
            'idx_c_categories_sort', 'idx_c_categories_special_access', 'idx_c_mod_categories_records_shared',
        ];
        if (isset($liveIndexes['idx_shop_categories_path']) && !$this->hasShopCategoriesPathSubPart191()) {
            array_push(
                $legacyNames,
                'uniq_shop_categories_lang_slug', 'idx_shop_categories_slug', 'idx_shop_categories_parent',
                'idx_shop_categories_nested', 'idx_shop_categories_path', 'idx_shop_categories_lang_assoc',
                'idx_shop_categories_order', 'idx_shop_categories_special_access', 'idx_s_mod_categories_records_shared'
            );
        }
        $dropped = 0;
        foreach ($legacyNames as $idxName) {
            if (isset($liveIndexes[$idxName]) && $this->execSafe(
                "ALTER TABLE `{$shopPrefix}mod_categories_records` DROP INDEX "
                    . SqlIdentifierValidator::quote($idxName)
            )) {
                $dropped++;
            }
        }

        return $dropped;
    }

    private function hasShopCategoriesPathSubPart191(): bool
    {
        $shopPrefix = AppTier::shop()->prefix();
        try {
            $stmt = $this->pdo->query(
                'SELECT `SUB_PART` FROM `information_schema`.`STATISTICS` '
                . "WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = '{$shopPrefix}mod_categories_records' "
                . 'AND `INDEX_NAME` = \'idx_shop_categories_path\' LIMIT 1'
            );

            return $stmt !== false && (int) $stmt->fetchColumn() === 191;
        } catch (Exception $e) {
            error_log(self::LOG_PREFIX . $e->getMessage());

            return true;
        }
    }

    private function ensureShopCategoriesParentForeignKey(): int
    {
        $shopPrefix = AppTier::shop()->prefix();
        try {
            $stmt = $this->pdo->query(
                'SELECT COUNT(*) FROM `information_schema`.`TABLE_CONSTRAINTS` '
                . "WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = '{$shopPrefix}mod_categories_records' "
                . 'AND `CONSTRAINT_NAME` = \'fk_shop_cat_parent\' AND `CONSTRAINT_TYPE` = \'FOREIGN KEY\''
            );
            if ($stmt !== false && (int) $stmt->fetchColumn() > 0) {
                return 0;
            }
        } catch (Exception $e) {
            error_log(self::LOG_PREFIX . $e->getMessage());

            return 0;
        }

        return $this->execSafe(
            "ALTER TABLE `{$shopPrefix}mod_categories_records` ADD CONSTRAINT `fk_shop_cat_parent` "
            . "FOREIGN KEY (`parent_id`) REFERENCES `{$shopPrefix}mod_categories_records` (`id`) ON DELETE SET NULL"
        ) ? 1 : 0;
    }

    private function pruneGeocodeCacheSystemColumns(string $tableName, string $driver): int
    {
        $qTbl = SqlIdentifierValidator::quote($tableName);
        $liveIdx = $this->introspector->fetchLiveIndexes($tableName, $driver);
        $liveCols = $this->introspector->fetchLiveColumns($tableName, $driver);
        $clauses = [];
        foreach (array_keys($liveIdx) as $idx) {
            if (str_ends_with($idx, '_shared') || str_ends_with($idx, '_owner') || str_ends_with($idx, '_created_by')) {
                $clauses[] = 'DROP INDEX ' . SqlIdentifierValidator::quote($idx);
            }
        }
        foreach (['is_shared', 'owner', 'created_by', 'co_owners', 'shared_with'] as $col) {
            if (isset($liveCols[$col])) {
                $clauses[] = 'DROP COLUMN ' . SqlIdentifierValidator::quote($col);
            }
        }
        if ($clauses === []) {
            return 0;
        }

        return $this->execSafe('ALTER TABLE ' . $qTbl . ' ' . implode(', ', $clauses)) ? count($clauses) : 0;
    }

    private function isTableEmpty(string $tableName): bool
    {
        try {
            $stmt = $this->pdo->query('SELECT COUNT(*) FROM ' . SqlIdentifierValidator::quote($tableName));
            return $stmt !== false && (int) $stmt->fetchColumn() === 0;
        } catch (Exception $e) { error_log(self::LOG_PREFIX . $e->getMessage()); return false; }
    }
    private function execSafe(string $sql): bool
    {
        try { $this->pdo->exec($sql); return true; }
        catch (Exception $e) { error_log(self::LOG_PREFIX . $e->getMessage()); return false; }
    }
    private function reconcileSingleTable(string $tableName, string $driver): int
    {
        $applied = 0;
        $liveCols = $this->introspector->fetchLiveColumns($tableName, $driver);
        $qTbl = SqlIdentifierValidator::quote($tableName);
        foreach (self::RENAME_RULES as $rule) {
            [$legacy, $target] = [$rule['legacy_col'], $rule['target_col']];
            if (!str_ends_with($tableName, $rule['suffix']) || !isset($liveCols[$legacy], $liveCols[$target])) {
                continue;
            }
            [$qLeg, $qTgt] = [SqlIdentifierValidator::quote($legacy), SqlIdentifierValidator::quote($target)];
            try {
                if ($driver !== 'sqlite' && $rule['relax_mysql_type'] !== null
                    && ($liveCols[$legacy]['nullable'] ?? true) === false
                ) {
                    $this->pdo->exec("ALTER TABLE {$qTbl} MODIFY COLUMN {$qLeg} {$rule['relax_mysql_type']}");
                }
                $this->pdo->exec(
                    "UPDATE {$qTbl} SET {$qTgt} = {$qLeg} WHERE ({$qTgt} IS NULL OR {$qTgt} = '') "
                    . "AND {$qLeg} IS NOT NULL AND {$qLeg} <> ''"
                );
                $applied++;
            } catch (Exception $e) {
                error_log(sprintf('%s%s: %s', self::LOG_PREFIX, $tableName, $e->getMessage()));
            }
        }
        return $applied;
    }

    private function revokeDroppedShopTableGrants(string $tableName, string $driver): void
    {
        if ($driver !== 'mysql') {
            return;
        }
        $qTbl = SqlIdentifierValidator::quote($tableName);
        foreach (['localhost', '127.0.0.1', '%'] as $host) {
            $this->execSafe("REVOKE SELECT, INSERT, UPDATE, DELETE ON {$qTbl} FROM 'usr_shop'@'{$host}'");
        }
    }
}
