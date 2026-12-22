<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\BootstrapModuleCatalogConfig;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Domain\{Model\AppTier, Service\TierRegistry};
use PDO;
use PDOException;

/** Schema metadata and catalog/package table synchronization helper for `TierPhysicalTableSynchronizer`. */
final class TierCatalogTableSyncHelper implements ResettableCacheInterface
{
    /** @var list<string> Catalog and package tables synchronized via upsert from p_ to h_/c_/s_. */
    public const array UPSERT_PACKAGE_TABLES = [
        'core_language_records', 'core_language_associations', 'core_record_view_records',
    ];
    /** @var array<string, list<string>> */
    private static array $columnCache = [];
    /** @var array<string, array<string, ?string>> */
    private static array $columnDefaultCache = [];
    /** @var array<string, bool>|null */
    private static ?array $baseTableSet = null;
    private static ?int $cachedPdoId = null;
    private static bool $allMysqlColumnsPreloaded = false;

    public static function resetMemoryState(): void
    {
        self::$columnCache = [];
        self::$columnDefaultCache = [];
        self::$baseTableSet = null;
        self::$cachedPdoId = null;
        self::$allMysqlColumnsPreloaded = false;
    }

    private static function syncCacheScope(PDO $pdo): void
    {
        $pdoId = spl_object_id($pdo);
        if (self::$cachedPdoId !== $pdoId) {
            self::resetMemoryState();
            self::$cachedPdoId = $pdoId;
        }
    }

    public static function getColumnDefault(PDO $pdo, string $tableName, string $columnName): ?string
    {
        self::syncCacheScope($pdo);

        return self::$columnDefaultCache[$tableName][strtolower($columnName)] ?? null;
    }

    public static function preloadMysqlColumns(PDO $pdo): void
    {
        self::syncCacheScope($pdo);
        self::$columnCache = [];
        self::$columnDefaultCache = [];
        try {
            $stmt = $pdo->query('SELECT TABLE_NAME, COLUMN_NAME, EXTRA, COLUMN_DEFAULT FROM information_schema.COLUMNS '
                . 'WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION');
            foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
                if (!is_array($row) || stripos((string) ($row['EXTRA'] ?? ''), 'GENERATED') !== false) {
                    continue;
                }
                [$tbl, $col] = [(string) ($row['TABLE_NAME'] ?? ''), (string) ($row['COLUMN_NAME'] ?? '')];
                if ($tbl !== '' && $col !== '') {
                    self::$columnCache[$tbl][] = $col;
                    $def = $row['COLUMN_DEFAULT'] ?? null;
                    self::$columnDefaultCache[$tbl][strtolower($col)] = $def !== null ? (string) $def : null;
                }
            }
            self::$allMysqlColumnsPreloaded = true;
        } catch (PDOException $e) {
            error_log('TierPhysicalTableSynchronizer preload columns error: ' . $e->getMessage());
            [self::$columnCache, self::$columnDefaultCache, self::$allMysqlColumnsPreloaded] = [[], [], false];
        }
    }

    public static function upsertCatalogTable(PDO $pdo, string $source, string $target): void
    {
        $safeSource = SqlIdentifierValidator::assertIdentifier($source, 'source_table');
        $safeTarget = SqlIdentifierValidator::assertIdentifier($target, 'target_table');
        if (!self::isBaseTable($pdo, $safeSource) || !self::isBaseTable($pdo, $safeTarget)) {
            return;
        }
        $sourceNames = self::$columnCache[$safeSource] ??= self::fetchNonGeneratedColumns($pdo, $safeSource);
        $targetSet = array_flip(self::$columnCache[$safeTarget] ??= self::fetchNonGeneratedColumns($pdo, $safeTarget));
        $names = array_values(array_filter($sourceNames, static fn(string $c): bool => isset($targetSet[$c])));
        if ($names === []) {
            return;
        }
        [$qSrc, $qDst] = [SqlIdentifierValidator::quote($safeSource), SqlIdentifierValidator::quote($safeTarget)];
        $cols = implode(', ', array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $names));
        $preserved = (str_ends_with($safeSource, 'core_view_template_records')
            || str_ends_with($safeSource, 'core_language_records')) ? ['id', 'is_default', 'is_active'] : ['id'];
        $updateCols = array_values(array_filter($names, static fn(string $c): bool => !in_array($c, $preserved, true)));
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            self::upsertCatalogTableSqlite($pdo, $qSrc, $qDst, $names, $cols, $updateCols);

            return;
        }
        $setSql = implode(', ', array_map(
            static fn(string $c): string => sprintf('%1$s = VALUES(%1$s)', SqlIdentifierValidator::quote($c)),
            $updateCols
        ));
        $sql = $setSql !== ''
            ? "INSERT INTO {$qDst} ({$cols}) SELECT {$cols} FROM {$qSrc} ON DUPLICATE KEY UPDATE {$setSql}"
            : "REPLACE INTO {$qDst} ({$cols}) SELECT {$cols} FROM {$qSrc}";
        self::execSafe($pdo, $sql);
    }

    /**
     * @param list<string> $names
     * @param list<string> $updateCols
     */
    private static function upsertCatalogTableSqlite(
        PDO $pdo,
        string $qSrc,
        string $qDst,
        array $names,
        string $cols,
        array $updateCols,
    ): void {
        if (in_array('id', $names, true) && $updateCols !== []) {
            $sqliteSet = implode(', ', array_map(static function (string $c): string {
                $q = SqlIdentifierValidator::quote($c);

                return "{$q} = excluded.{$q}";
            }, $updateCols));
            self::execSafe($pdo, "INSERT INTO {$qDst} ({$cols}) SELECT {$cols} FROM {$qSrc} WHERE 1=1 "
                . "ON CONFLICT(`id`) DO UPDATE SET {$sqliteSet}");

            return;
        }
        self::execSafe($pdo, "INSERT OR REPLACE INTO {$qDst} ({$cols}) SELECT {$cols} FROM {$qSrc}");
    }

    public static function resolveColumnList(PDO $pdo, string $tableName, string $alias = ''): string
    {
        return self::resolveSharedColumnList($pdo, $tableName, $tableName, $alias, false);
    }

    public static function resolveSharedColumnList(
        PDO $pdo,
        string $sourceTable,
        string $targetTable,
        string $alias = '',
        bool $excludeApiMethodId = true,
    ): string {
        $panelCoreSystemVersionTable = AppTier::panel()->coreTable('system_version');
        $panelCoreTierApiMethodsTable = AppTier::panel()->coreTable('tier_api_methods');
        $safeSource = SqlIdentifierValidator::assertIdentifier($sourceTable, 'source_table');
        $safeTarget = SqlIdentifierValidator::assertIdentifier($targetTable, 'target_table');
        $safeAlias = $alias !== '' ? SqlIdentifierValidator::assertIdentifier($alias, 'table_alias') : '';
        if (in_array($safeSource, [$panelCoreSystemVersionTable, $panelCoreTierApiMethodsTable], true)
            || !self::isBaseTable($pdo, $safeSource) || !self::isBaseTable($pdo, $safeTarget)
        ) {
            return '';
        }
        $sourceNames = self::$columnCache[$safeSource] ??= self::fetchNonGeneratedColumns($pdo, $safeSource);
        $targetSet = array_flip(self::$columnCache[$safeTarget] ??= self::fetchNonGeneratedColumns($pdo, $safeTarget));
        $skipId = $excludeApiMethodId && $safeSource === AppTier::panel()->coreTable('api_methods');
        $names = array_values(array_filter(
            $sourceNames,
            static fn(string $c): bool => isset($targetSet[$c]) && (!$skipId || $c !== 'id')
        ));
        if ($names === []) {
            return '';
        }
        $pfx = $safeAlias !== '' ? $safeAlias . '.' : '';

        return implode(', ', array_map(
            static fn(string $c): string => $pfx . SqlIdentifierValidator::quote($c),
            $names
        ));
    }

    public static function isBaseTable(PDO $pdo, string $tableName): bool
    {
        self::syncCacheScope($pdo);

        return isset((self::$baseTableSet ??= self::loadBaseTableSet($pdo))[$tableName]);
    }

    /** @param list<string> $queries */
    public static function execBatch(PDO $pdo, array $queries): void
    {
        foreach ($queries as $sql) {
            self::execSafe($pdo, $sql);
        }
    }

    public static function execSafe(PDO $pdo, string $sql): void
    {
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            error_log('TierPhysicalTableSynchronizer error: ' . $e->getMessage());
        }
    }

    public static function registerBaseTable(PDO $pdo, string $tableName): void
    {
        self::syncCacheScope($pdo);
        if (self::$baseTableSet !== null) {
            self::$baseTableSet[$tableName] = true;
        }
        unset(self::$columnCache[$tableName], self::$columnDefaultCache[$tableName]);
    }

    /**
     * @param list<string> $sourcePrefixes
     * @return list<string>
     */
    public static function buildDynamicPrefixRewriteQueries(
        string $table, string $column, string $targetPrefix, array $sourcePrefixes, string $extraWhere = '',
    ): array {
        $byLen = [];
        foreach (array_unique($sourcePrefixes) as $src) {
            if ($src !== '' && $src !== $targetPrefix) {
                $byLen[strlen($src)][] = $src;
            }
        }
        krsort($byLen);
        [$queries, $wherePrefix] = [[], $extraWhere !== '' ? "{$extraWhere} AND " : ''];
        foreach ($byLen as $len => $pfxs) {
            $likes = implode(' OR ', array_map(
                static fn(string $p): string => "`{$column}` LIKE '" . str_replace('_', '\_', $p) . "%'",
                $pfxs
            ));
            $start = $len + 1;
            $queries[] = "UPDATE `{$table}` SET `{$column}` = CONCAT('{$targetPrefix}', "
                . "SUBSTRING(`{$column}`, {$start})) WHERE {$wherePrefix}({$likes})";
        }

        return $queries;
    }

    /** @return array<string, array<string, bool>> */
    public static function loadTableColumnsMap(PDO $pdo, string $driver): array
    {
        self::syncCacheScope($pdo);
        if ($driver !== 'sqlite') {
            return self::loadMysqlColumnsMap($pdo);
        }
        $map = [];
        foreach (array_keys(self::$baseTableSet ??= self::loadBaseTableSet($pdo)) as $tbl) {
            $cols = self::$columnCache[$tbl] ??= self::fetchNonGeneratedColumns($pdo, $tbl);
            $map[$tbl] = array_fill_keys(array_map('strtolower', $cols), true);
        }

        return $map;
    }

    /** @return array<string, array<string, bool>> */
    private static function loadMysqlColumnsMap(PDO $pdo): array
    {
        if (!self::$allMysqlColumnsPreloaded) {
            self::preloadMysqlColumns($pdo);
        }
        $map = [];
        foreach (self::$columnCache as $tbl => $cols) {
            $map[$tbl] = array_fill_keys(array_map('strtolower', $cols), true);
        }

        return $map;
    }

    /** @return list<string> */
    private static function fetchNonGeneratedColumns(PDO $pdo, string $tableName): array
    {
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $stmt = $pdo->query("PRAGMA table_info({$quotedTable})");
                $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

                return array_values(array_filter(array_map(
                    static fn(array $r): string => (string) ($r['name'] ?? ''),
                    $rows
                )));
            }
            $stmt = $pdo->query("SHOW COLUMNS FROM {$quotedTable}");
            $names = [];
            foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
                if (is_array($row) && stripos((string) ($row['Extra'] ?? ''), 'GENERATED') === false) {
                    $field = (string) ($row['Field'] ?? ($row[0] ?? ''));
                    if ($field !== '') {
                        $names[] = $field;
                    }
                }
            }

            return $names;
        } catch (PDOException $e) {
            error_log('TierPhysicalTableSynchronizer column resolve error: ' . $e->getMessage());

            return [];
        }
    }

    /** Returns an optional SQL WHERE filter restricting catalog replication to the target tier. */
    public static function resolveCatalogWhereClause(string $baseName, string $targetPrefix, string $cols): string
    {
        $panelPrefix = AppTier::panel()->prefix();
        $desc = TierRegistry::findByPrefix($targetPrefix);
        $resolvedTier = AppTier::tryFromPrefix($targetPrefix);
        $tierName = $resolvedTier->value ?? $desc->name ?? 'panel';
        $isWorkload = $targetPrefix !== $panelPrefix && ($desc === null || !$desc->hasCapability('control_plane'));

        if ($baseName === 'core_widget_records' && str_contains($cols, '`target_tier`')) {
            return " WHERE `target_tier` IN ('all', '{$tierName}')";
        }
        if ($baseName !== 'mod_integrations_records' || !str_contains($cols, '`target_tiers`')) {
            return '';
        }
        $clauses = ["`target_tiers` = 'all'", ...self::buildCsvTokenClauses($tierName)];
        if ($isWorkload) {
            array_push($clauses, ...self::buildCsvTokenClauses('workload'));
        }
        $isCustom = $isWorkload && ($desc !== null
            ? $desc->isExtensionTier
            : !in_array($tierName, ['panel', 'helpdesk', 'crm', 'shop'], true));
        if ($isCustom) {
            $clauses[] = "`target_tiers` = 'panel,helpdesk,crm,shop'";
            if (str_contains($cols, '`category`')) {
                $clauses[] = "(`category` = 'ai_llm' AND `target_tiers` != 'panel')";
            }
        }

        return ' WHERE ' . implode(' OR ', $clauses);
    }

    /** @return list<string> */
    private static function buildCsvTokenClauses(string $token): array
    {
        return ["`target_tiers` = '{$token}'", "`target_tiers` LIKE '{$token},%'",
            "`target_tiers` LIKE '%,{$token}'", "`target_tiers` LIKE '%,{$token},%'"];
    }

    /** @return list<string> */
    public static function buildWorkloadMenuSyncBatch(string $tierTable, string $cols, int $tierId): array
    {
        $panelPrefix = AppTier::panel()->prefix();
        $batch = [
            "REPLACE INTO `{$panelPrefix}core_menu_records` ({$cols}) SELECT {$cols} FROM `{$tierTable}` "
                . "WHERE `target_tier_id` = {$tierId}",
            "REPLACE INTO `{$tierTable}` ({$cols}) SELECT {$cols} FROM `{$panelPrefix}core_menu_records` "
                . "WHERE `target_tier_id` = {$tierId}",
        ];
        if ($tierId === 1 || !str_contains($cols, '`module_name`')) {
            return $batch;
        }
        $cfgMods = array_values(array_unique(array_filter(
            array_merge(
                BootstrapModuleCatalogConfig::getStringList('configuration_modules'),
                BootstrapModuleCatalogConfig::PANEL_ONLY_MODULES
            ),
            static fn(string $n): bool => preg_match('/^[a-z0-9_]+$/', $n) === 1
        )));
        if ($cfgMods !== []) {
            $cfgSql = implode(', ', array_map(static fn(string $n): string => "'{$n}'", $cfgMods));
            $batch[] = "DELETE FROM `{$tierTable}` WHERE `module_name` IN ({$cfgSql})";
            $batch[] = "DELETE FROM `{$panelPrefix}core_menu_records` WHERE `target_tier_id` = {$tierId} "
                . "AND `module_name` IN ({$cfgSql})";
        }

        return $batch;
    }

    /** @return array<string, bool> */
    private static function loadBaseTableSet(PDO $pdo): array
    {
        try {
            $query = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
                ? "SELECT name FROM sqlite_master WHERE type = 'table'"
                : "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'";
            $stmt = $pdo->query($query);

            return array_fill_keys($stmt !== false ? $stmt->fetchAll(PDO::FETCH_COLUMN, 0) : [], true);
        } catch (PDOException $e) {
            error_log('TierPhysicalTableSynchronizer table check error: ' . $e->getMessage());

            return [];
        }
    }
}
