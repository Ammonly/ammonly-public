<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Schema;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use PDO;

/**
 * Bounded cached schema introspection with strict SQL identifier validation.
 *
 * @phpstan-type IndexDef array{unique: bool, type: string, columns: list<string>, sub_part?: bool}
 * @phpstan-type ColDef array{name: string, type: string, is_nullable: bool, default: mixed}
 * @phpstan-type FullColDef array{
 *     name: string, type: string, is_nullable: bool, default: mixed,
 *     has_default: bool, extra: string, comment: string, collation: string, hidden: int
 * }
 */
final class SqlTableSchemaHelper implements ResettableCacheInterface
{
    private const int MAX_SCHEMA_TABLES = 256;

    /** @var array<string, array<string, ColDef>> */
    private static array $schemaCache = [];
    /** @var array<string, bool> */
    private static array $failedTables = [];
    /** @var array<string, list<string>> */
    private static array $indexCache = [];
    /** @var \WeakMap<PDO, int>|null */
    private static ?\WeakMap $pdoIds = null;
    private static int $nextPdoSeq = 0;

    private static function getPdoKey(PDO $pdo): int
    {
        self::$pdoIds ??= new \WeakMap();
        if (!isset(self::$pdoIds[$pdo])) {
            self::$pdoIds[$pdo] = ++self::$nextPdoSeq;
        }

        return self::$pdoIds[$pdo];
    }

    public static function resetMemoryState(): void
    {
        self::$schemaCache = [];
        self::$failedTables = [];
        self::$indexCache = [];
    }

    /** @return array<string, ColDef> */
    public static function getTableColumns(PDO $pdo, string $tableName): array
    {
        $validTable = SqlIdentifierValidator::assertIdentifier($tableName, 'table_name');
        $cacheKey = self::getPdoKey($pdo) . ':' . $validTable;
        $cached = BoundedLruMap::get(self::$schemaCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $columns = [];
        $apcuKey = null;
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $apcuKey = $driver === 'mysql' ? self::resolveMysqlApcuKey($validTable) : null;
            $apcuCached = self::readApcuColumns($apcuKey, $cacheKey);
            if ($apcuCached !== null) {
                return $apcuCached;
            }
            $columns = $driver === 'sqlite'
                ? self::fetchSqliteColumns($pdo, $validTable)
                : self::fetchMysqlColumns($pdo, $validTable);
            self::writeApcuColumns($apcuKey, $columns);
        } catch (\Exception) {
            BoundedLruMap::put(self::$failedTables, $cacheKey, true, self::MAX_SCHEMA_TABLES, self::class);
            self::writeApcuColumns($apcuKey, []);
        }

        BoundedLruMap::put(self::$schemaCache, $cacheKey, $columns, self::MAX_SCHEMA_TABLES, self::class);
        return $columns;
    }

    /** @return array<string, ColDef>|null */
    private static function readApcuColumns(?string $apcuKey, string $cacheKey): ?array
    {
        if ($apcuKey === null || !function_exists('apcu_fetch')) {
            return null;
        }
        $hit = false;
        $apcuCols = apcu_fetch($apcuKey, $hit);
        if (!$hit || !is_array($apcuCols)) {
            return null;
        }
        if ($apcuCols === []) {
            BoundedLruMap::put(self::$failedTables, $cacheKey, true, self::MAX_SCHEMA_TABLES, self::class);
        }
        BoundedLruMap::put(self::$schemaCache, $cacheKey, $apcuCols, self::MAX_SCHEMA_TABLES, self::class);

        return $apcuCols;
    }

    /** @param array<string, mixed> $columns */
    private static function writeApcuColumns(?string $apcuKey, array $columns): void
    {
        if ($apcuKey !== null && function_exists('apcu_store')) {
            apcu_store($apcuKey, $columns, 300);
        }
    }

    private static function resolveMysqlApcuKey(string $validTable): ?string
    {
        if (PHP_SAPI === 'cli' || !function_exists('apcu_enabled') || !apcu_enabled()) {
            return null;
        }
        $rawEpoch = function_exists('apcu_fetch') ? apcu_fetch('ammonly_tbl_cols_epoch') : false;
        $epoch = is_numeric($rawEpoch) && (int) $rawEpoch > 0 ? (int) $rawEpoch : 1;

        return "ammonly_tbl_cols_v1:{$epoch}:{$validTable}";
    }

    /** Request-path code MUST use this (and hasColumn) instead of querying `information_schema` itself. */
    public static function tableExists(PDO $pdo, string $tableName): bool
    {
        return self::getTableColumns($pdo, $tableName) !== [];
    }

    /** Checks if a column exists in a given table. */
    public static function hasColumn(PDO $pdo, string $tableName, string $columnName): bool
    {
        $validTable = SqlIdentifierValidator::assertIdentifier($tableName, 'table_name');
        $validColumn = SqlIdentifierValidator::assertIdentifier($columnName, 'column_name');
        $cacheKey = self::getPdoKey($pdo) . ':' . $validTable;
        $cols = self::getTableColumns($pdo, $validTable);
        if (isset($cols[$validColumn])) {
            return true;
        }

        if (empty($cols) && !isset(self::$failedTables[$cacheKey])) {
            return self::hasColumnFallback($pdo, $validTable, $validColumn);
        }

        return false;
    }

    /**
     * Lists table/view names in the active or named schema (uncached maintenance/DDL pass).
     *
     * @return list<string>
     */
    public static function listTables(
        PDO $pdo,
        ?string $tableType = null,
        ?string $databaseName = null,
        bool $rethrow = false,
        ?string $driverOverride = null,
    ): array {
        return SqlSchemaMaintenanceIntrospector::listTables($pdo, $tableType, $databaseName, $rethrow, $driverOverride);
    }

    /**
     * Introspects full uncached column metadata (`extra`, `comment`, `collation`, SQLite `hidden`).
     *
     * @return list<FullColDef>
     */
    public static function getFullTableColumns(
        PDO $pdo,
        string $tableName,
        bool $rethrow = false,
        ?string $driverOverride = null,
    ): array {
        return SqlSchemaMaintenanceIntrospector::getFullTableColumns($pdo, $tableName, $rethrow, $driverOverride);
    }

    /**
     * Preloads all non-generated columns and defaults across every table in the current schema.
     *
     * @return array<string, array{columns: list<string>, defaults: array<string, ?string>}>
     */
    public static function preloadAllNonGeneratedColumns(PDO $pdo): array
    {
        return SqlSchemaMaintenanceIntrospector::preloadAllNonGeneratedColumns($pdo);
    }

    /**
     * @return array<string, array<string, list<string>>>
     */
    public static function getSchemaIndexes(PDO $pdo): array
    {
        return SqlSchemaMaintenanceIntrospector::getSchemaIndexes($pdo);
    }

    /**
     * @return array<string, array<string, IndexDef>>
     */
    public static function getSchemaIndexDefinitions(PDO $pdo): array
    {
        return SqlSchemaMaintenanceIntrospector::getSchemaIndexDefinitions($pdo);
    }

    /**
     * Columns of one named index in index order, through the same request and APCu cache as the column map.
     *
     * @return list<string> Empty when the table has no such index or the driver is not MySQL/MariaDB.
     */
    public static function getIndexColumns(PDO $pdo, string $tableName, string $indexName): array
    {
        $validTable = SqlIdentifierValidator::assertIdentifier($tableName, 'table_name');
        $validIndex = SqlIdentifierValidator::assertIdentifier($indexName, 'index_name');
        $cacheKey = self::getPdoKey($pdo) . ':' . $validTable . '#' . $validIndex;
        $columns = BoundedLruMap::get(self::$indexCache, $cacheKey);
        if (is_array($columns) || (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return is_array($columns) ? $columns : [];
        }
        $apcuKey = self::resolveMysqlApcuKey($validTable . '#' . $validIndex);
        $hit = false;
        $columns = $apcuKey !== null && function_exists('apcu_fetch') ? apcu_fetch($apcuKey, $hit) : null;
        if (!$hit || !is_array($columns)) {
            $stmt = $pdo->prepare(
                'SELECT `COLUMN_NAME` FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() '
                . 'AND `TABLE_NAME` = :table AND `INDEX_NAME` = :index ORDER BY `SEQ_IN_INDEX`'
            );
            $stmt->execute([':table' => $validTable, ':index' => $validIndex]);
            $columns = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            if ($apcuKey !== null && function_exists('apcu_store')) {
                apcu_store($apcuKey, $columns, 300);
            }
        }
        $columns = array_values($columns);
        BoundedLruMap::put(self::$indexCache, $cacheKey, $columns, self::MAX_SCHEMA_TABLES, self::class);

        return $columns;
    }

    /**
     * Resets schema cache (for unit tests).
     */
    public static function resetCache(): void
    {
        self::$schemaCache = [];
        self::$failedTables = [];
        self::$indexCache = [];
        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_store')) {
            $rawCur = function_exists('apcu_fetch') ? apcu_fetch('ammonly_tbl_cols_epoch') : false;
            $cur = is_numeric($rawCur) && (int) $rawCur > 0 ? (int) $rawCur : 1;
            apcu_store('ammonly_tbl_cols_epoch', $cur + 1, 86400);
        }
    }

    /** Builds a comma-separated backtick-quoted SQL column list for SELECT statements. */
    public static function buildSelectColumnsSql(PDO $pdo, string $tableName): string
    {
        $cols = array_keys(self::getTableColumns($pdo, $tableName));
        if ($cols === []) {
            return '`id`';
        }

        return implode(', ', array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $cols));
    }

    /** @return array<string, ColDef> */
    private static function fetchSqliteColumns(PDO $pdo, string $tableName): array
    {
        $columns = [];
        $stmt = $pdo->query('PRAGMA table_info(' . SqlIdentifierValidator::quote($tableName) . ')');
        if ($stmt !== false) {
            /** @var array<int, array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $fieldName = (string) ($row['name'] ?? '');
                if ($fieldName !== '') {
                    $columns[$fieldName] = [
                        'name' => $fieldName, 'type' => (string) ($row['type'] ?? ''),
                        'is_nullable' => ((int) ($row['notnull'] ?? 0)) === 0,
                        'default' => $row['dflt_value'] ?? null,
                    ];
                }
            }
        }

        return $columns;
    }

    /** @return array<string, ColDef> */
    private static function fetchMysqlColumns(PDO $pdo, string $tableName): array
    {
        $columns = [];
        $stmt = $pdo->query('SHOW COLUMNS FROM ' . SqlIdentifierValidator::quote($tableName));
        if ($stmt !== false) {
            /** @var array<int, array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $fieldName = isset($row['Field']) ? (string) $row['Field'] : '';
                if ($fieldName !== '') {
                    $columns[$fieldName] = [
                        'name' => $fieldName, 'type' => (string) ($row['Type'] ?? ''),
                        'is_nullable' => ((string) ($row['Null'] ?? '')) === 'YES',
                        'default' => $row['Default'] ?? null,
                    ];
                }
            }
        }

        return $columns;
    }

    /** Fallback verification when table metadata cannot be introspected. */
    private static function hasColumnFallback(PDO $pdo, string $tableName, string $columnName): bool
    {
        $safeCol = SqlIdentifierValidator::quote($columnName);
        $safeTable = SqlIdentifierValidator::quote($tableName);
        try {
            $stmt = $pdo->prepare("SELECT {$safeCol} FROM {$safeTable} LIMIT 0");
            if ($stmt === false) {
                return false;
            }

            return $stmt->execute();
        } catch (\Exception $e) {
            error_log('[SqlTableSchemaHelper] hasColumnFallback probe failed: ' . $e->getMessage());

            return false;
        }
    }

    /** @param list<string> $columns @return list<string> */
    public static function filterNonBinaryColumns(PDO $pdo, string $tableName, array $columns): array
    {
        return SqlSchemaMaintenanceIntrospector::filterNonBinaryColumns($pdo, $tableName, $columns);
    }

    public static function readTableAutoIncrement(PDO $pdo, string $tableName): ?int
    {
        return SqlSchemaMaintenanceIntrospector::readTableAutoIncrement($pdo, $tableName);
    }
}
