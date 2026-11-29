<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\BootstrapModuleCatalogConfig;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/** Schema metadata and catalog/package table synchronization helper for `TierPhysicalTableSynchronizer`. */
final class TierCatalogTableSyncHelper implements ResettableCacheInterface
{
    /** @var list<string> Catalog and package tables synchronized via upsert from p_ to h_/c_/s_. */
    public const array UPSERT_PACKAGE_TABLES = [
        'core_language_records',
        'core_language_associations',
        'core_record_view_records',
    ];

    /** @var array<string, list<string>> */
    private static array $columnCache = [];
    /** @var array<string, array<string, ?string>> */
    private static array $columnDefaultCache = [];
    /** @var array<string, bool>|null */
    private static ?array $baseTableSet = null;
    private static ?int $cachedPdoId = null;

    public static function resetMemoryState(): void
    {
        self::$columnCache = [];
        self::$columnDefaultCache = [];
        self::$baseTableSet = null;
        self::$cachedPdoId = null;
    }

    private static function syncCacheScope(PDO $pdo): void
    {
        $pdoId = spl_object_id($pdo);
        if (self::$cachedPdoId !== $pdoId) {
            self::$columnCache = [];
            self::$columnDefaultCache = [];
            self::$baseTableSet = null;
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
        try {
            $sql = 'SELECT TABLE_NAME, COLUMN_NAME, EXTRA, COLUMN_DEFAULT FROM information_schema.COLUMNS '
                . 'WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION';
            $stmt = $pdo->query($sql);
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            foreach ($rows as $row) {
                if (!is_array($row) || stripos((string) ($row['EXTRA'] ?? ''), 'GENERATED') !== false) {
                    continue;
                }
                $tbl = (string) ($row['TABLE_NAME'] ?? '');
                $col = (string) ($row['COLUMN_NAME'] ?? '');
                if ($tbl !== '' && $col !== '') {
                    self::$columnCache[$tbl][] = $col;
                    $def = $row['COLUMN_DEFAULT'] ?? null;
                    self::$columnDefaultCache[$tbl][strtolower($col)] = $def !== null ? (string) $def : null;
                }
            }
        } catch (PDOException $e) {
            error_log('TierPhysicalTableSynchronizer preload columns error: ' . $e->getMessage());
            self::$columnCache = [];
            self::$columnDefaultCache = [];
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
        $quotedSource = SqlIdentifierValidator::quote($safeSource);
        $quotedTarget = SqlIdentifierValidator::quote($safeTarget);
        $cols = implode(', ', array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $names));
        $preserved = self::resolvePreservedUpsertColumns($safeSource);
        $updateCols = array_values(array_filter(
            $names,
            static fn(string $c): bool => !in_array($c, $preserved, true)
        ));
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            self::upsertCatalogTableSqlite($pdo, $quotedSource, $quotedTarget, $names, $cols, $updateCols);
            return;
        }

        $assignments = implode(
            ', ',
            array_map(static function (string $c): string {
                $q = SqlIdentifierValidator::quote($c);
                return "{$q} = VALUES({$q})";
            }, $updateCols)
        );
        $sql = $assignments !== ''
            ? "INSERT INTO {$quotedTarget} ({$cols}) SELECT {$cols} FROM {$quotedSource} "
                . "ON DUPLICATE KEY UPDATE {$assignments}"
            : "REPLACE INTO {$quotedTarget} ({$cols}) SELECT {$cols} FROM {$quotedSource}";
        self::execSafe($pdo, $sql);
    }

    /**
     * @param list<string> $names
     * @param list<string> $updateCols
     */
    private static function upsertCatalogTableSqlite(
        PDO $pdo,
        string $quotedSource,
        string $quotedTarget,
        array $names,
        string $cols,
        array $updateCols,
    ): void {
        if (in_array('id', $names, true) && $updateCols !== []) {
            $sqliteSet = implode(
                ', ',
                array_map(static function (string $c): string {
                    $q = SqlIdentifierValidator::quote($c);
                    return "{$q} = excluded.{$q}";
                }, $updateCols)
            );
            self::execSafe(
                $pdo,
                "INSERT INTO {$quotedTarget} ({$cols}) SELECT {$cols} FROM {$quotedSource} WHERE 1=1 "
                . "ON CONFLICT(`id`) DO UPDATE SET {$sqliteSet}"
            );
            return;
        }
        self::execSafe($pdo, "INSERT OR REPLACE INTO {$quotedTarget} ({$cols}) SELECT {$cols} FROM {$quotedSource}");
    }

    /** @return list<string> */
    private static function resolvePreservedUpsertColumns(string $sourceTable): array
    {
        if (
            str_ends_with($sourceTable, 'core_view_template_records')
            || str_ends_with($sourceTable, 'core_language_records')
        ) {
            return ['id', 'is_default', 'is_active'];
        }

        return ['id'];
    }

    public static function resolveColumnList(PDO $pdo, string $tableName, string $alias = ''): string
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName, 'table_name');
        $safeAlias = $alias !== '' ? SqlIdentifierValidator::assertIdentifier($alias, 'table_alias') : '';
        if (
            in_array($safeTable, ['p_core_system_version', 'p_core_tier_api_methods'], true)
            || !self::isBaseTable($pdo, $safeTable)
        ) {
            return '';
        }
        $names = self::$columnCache[$safeTable] ??= self::fetchNonGeneratedColumns($pdo, $safeTable);
        if ($names === []) {
            return '';
        }
        $prefix = $safeAlias !== '' ? $safeAlias . '.' : '';
        return implode(
            ', ',
            array_map(static fn(string $c): string => $prefix . SqlIdentifierValidator::quote($c), $names)
        );
    }

    public static function resolveSharedColumnList(
        PDO $pdo,
        string $sourceTable,
        string $targetTable,
        string $alias = '',
    ): string {
        $safeSource = SqlIdentifierValidator::assertIdentifier($sourceTable, 'source_table');
        $safeTarget = SqlIdentifierValidator::assertIdentifier($targetTable, 'target_table');
        $safeAlias = $alias !== '' ? SqlIdentifierValidator::assertIdentifier($alias, 'table_alias') : '';
        if (
            in_array($safeSource, ['p_core_system_version', 'p_core_tier_api_methods'], true)
            || !self::isBaseTable($pdo, $safeSource)
            || !self::isBaseTable($pdo, $safeTarget)
        ) {
            return '';
        }
        $sourceNames = self::$columnCache[$safeSource] ??= self::fetchNonGeneratedColumns($pdo, $safeSource);
        $targetSet = array_flip(self::$columnCache[$safeTarget] ??= self::fetchNonGeneratedColumns($pdo, $safeTarget));
        $names = array_values(array_filter($sourceNames, static fn(string $c): bool => isset($targetSet[$c])));
        if ($names === []) {
            return '';
        }
        $prefix = $safeAlias !== '' ? $safeAlias . '.' : '';

        return implode(
            ', ',
            array_map(static fn(string $c): string => $prefix . SqlIdentifierValidator::quote($c), $names)
        );
    }

    public static function isBaseTable(PDO $pdo, string $tableName): bool
    {
        self::syncCacheScope($pdo);
        self::$baseTableSet ??= self::loadBaseTableSet($pdo);
        return isset(self::$baseTableSet[$tableName]);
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

    /** @return array<string, array<string, bool>> */
    public static function loadTableColumnsMap(PDO $pdo, string $driver): array
    {
        self::syncCacheScope($pdo);
        if ($driver !== 'sqlite') {
            return self::loadMysqlColumnsMap($pdo);
        }

        $tables = self::$baseTableSet ??= self::loadBaseTableSet($pdo);
        if ($tables === []) {
            return [];
        }

        $map = [];
        foreach (array_keys($tables) as $tbl) {
            $map[$tbl] = self::fetchSqliteColumnSet($pdo, $tbl);
        }

        return $map;
    }

    /** @return array<string, array<string, bool>> */
    private static function loadMysqlColumnsMap(PDO $pdo): array
    {
        if (self::$columnCache === []) {
            self::preloadMysqlColumns($pdo);
        }
        $map = [];
        foreach (self::$columnCache as $tbl => $cols) {
            $colSet = [];
            foreach ($cols as $col) {
                $colSet[strtolower($col)] = true;
            }
            $map[$tbl] = $colSet;
        }

        return $map;
    }

    /** @return array<string, bool> */
    private static function fetchSqliteColumnSet(PDO $pdo, string $tableName): array
    {
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        try {
            $stmt = $pdo->query("PRAGMA table_info({$quotedTable})");
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            $cols = [];
            foreach ($rows as $row) {
                if (isset($row['name'])) {
                    $cols[strtolower((string) $row['name'])] = true;
                }
            }

            return $cols;
        } catch (PDOException $e) {
            error_log('TierCatalogTableSyncHelper sqlite columns error: ' . $e->getMessage());

            return [];
        }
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
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            $names = [];
            foreach ($rows as $row) {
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

    /**
     * Returns an optional SQL WHERE filter restricting catalog replication to the target tier.
     */
    public static function resolveCatalogWhereClause(string $baseName, string $targetPrefix, string $cols): string
    {
        if ($baseName !== 'core_widget_records' || !str_contains($cols, '`target_tier`')) {
            return '';
        }
        $resolvedTier = AppTier::tryFromPrefix($targetPrefix);
        $tierName = $resolvedTier !== null ? $resolvedTier->value : 'panel';

        return " WHERE `target_tier` IN ('all', '{$tierName}')";
    }

    /** @return list<string> */
    public static function buildWorkloadMenuSyncBatch(string $tierTable, string $cols, int $tierId): array
    {
        $batch = [
            "REPLACE INTO `p_core_menu_records` ({$cols}) SELECT {$cols} FROM `{$tierTable}` "
                . "WHERE `target_tier_id` = {$tierId}",
            "REPLACE INTO `{$tierTable}` ({$cols}) SELECT {$cols} FROM `p_core_menu_records` "
                . "WHERE `target_tier_id` = {$tierId}",
        ];
        if ($tierId === 1 || !str_contains($cols, '`module_name`')) {
            return $batch;
        }
        $cfgMods = array_values(array_filter(
            BootstrapModuleCatalogConfig::getStringList('configuration_modules'),
            static fn(string $n): bool => preg_match('/^[a-z0-9_]+$/', $n) === 1
        ));
        if ($cfgMods !== []) {
            $cfgSql = implode(', ', array_map(static fn(string $n): string => "'{$n}'", $cfgMods));
            $batch[] = "DELETE FROM `{$tierTable}` WHERE `module_name` IN ({$cfgSql})";
            $batch[] = "DELETE FROM `p_core_menu_records` WHERE `target_tier_id` = {$tierId} "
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
            /** @var list<string> $tables */
            $tables = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_COLUMN, 0) : [];
            return array_fill_keys($tables, true);
        } catch (PDOException $e) {
            error_log('TierPhysicalTableSynchronizer table check error: ' . $e->getMessage());
            return [];
        }
    }
}
