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
 * Provides high-performance bounded cached schema introspection for physical database tables
 * with strict SQL identifier validation and quoting at all entry points.
 */
final class SqlTableSchemaHelper implements ResettableCacheInterface
{
    private const int MAX_SCHEMA_TABLES = 256;

    /** @var array<string, array<string, array{name: string, type: string, is_nullable: bool, default: mixed}>> */
    private static array $schemaCache = [];

    /** @var array<string, bool> */
    private static array $failedTables = [];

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
    }

    /**
     * Inspects and caches columns metadata for a physical database table.
     *
     * @return array<string, array{name: string, type: string, is_nullable: bool, default: mixed}>
     */
    public static function getTableColumns(PDO $pdo, string $tableName): array
    {
        $validTable = SqlIdentifierValidator::assertIdentifier($tableName, 'table_name');
        $cacheKey = self::getPdoKey($pdo) . ':' . $validTable;
        $cached = BoundedLruMap::get(self::$schemaCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $columns = [];
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $apcuKey = $driver === 'mysql' ? self::resolveMysqlApcuKey($validTable) : null;
            if ($apcuKey !== null && function_exists('apcu_fetch')) {
                $hit = false;
                $apcuCols = apcu_fetch($apcuKey, $hit);
                if ($hit && is_array($apcuCols) && $apcuCols !== []) {
                    BoundedLruMap::put(self::$schemaCache, $cacheKey, $apcuCols, self::MAX_SCHEMA_TABLES, self::class);
                    return $apcuCols;
                }
            }
            $columns = $driver === 'sqlite'
                ? self::fetchSqliteColumns($pdo, $validTable)
                : self::fetchMysqlColumns($pdo, $validTable);
            if ($apcuKey !== null && $columns !== [] && function_exists('apcu_store')) {
                apcu_store($apcuKey, $columns, 300);
            }
        } catch (\Exception) {
            BoundedLruMap::put(self::$failedTables, $cacheKey, true, self::MAX_SCHEMA_TABLES, self::class);
        }

        BoundedLruMap::put(self::$schemaCache, $cacheKey, $columns, self::MAX_SCHEMA_TABLES, self::class);
        return $columns;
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

    /**
     * Checks if a column exists in a given table.
     *
     * @param PDO $pdo Database connection.
     * @param string $tableName Table name.
     * @param string $columnName Column name to verify.
     * @return bool True if column exists.
     */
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
     * Resets schema cache (for unit tests).
     */
    public static function resetCache(): void
    {
        self::$schemaCache = [];
        self::$failedTables = [];
        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_store')) {
            $rawCur = function_exists('apcu_fetch') ? apcu_fetch('ammonly_tbl_cols_epoch') : false;
            $cur = is_numeric($rawCur) && (int) $rawCur > 0 ? (int) $rawCur : 1;
            apcu_store('ammonly_tbl_cols_epoch', $cur + 1, 86400);
        }
    }

    /**
     * Builds a comma-separated backtick-quoted SQL column list for SELECT statements.
     *
     * @param PDO    $pdo       Database connection.
     * @param string $tableName Table name.
     * @return string Quoted column list (or '`id`' if table has no introspectable columns).
     */
    public static function buildSelectColumnsSql(PDO $pdo, string $tableName): string
    {
        $cols = array_keys(self::getTableColumns($pdo, $tableName));
        if ($cols === []) {
            return '`id`';
        }

        return implode(', ', array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $cols));
    }

    /**
     * Fetches a single record row by primary key using explicit introspected columns.
     *
     * @param PDO    $pdo       Database connection.
     * @param string $tableName Physical table name.
     * @param int    $id        Record ID.
     * @return array<string, mixed>|null Associative row or null when not found.
     */
    public static function fetchRecordById(PDO $pdo, string $tableName, int $id): ?array
    {
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $cols = array_keys(self::getTableColumns($pdo, $tableName));
        if ($cols === []) {
            return null;
        }
        $colSql = implode(', ', array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $cols));
        $stmt = $pdo->prepare("SELECT {$colSql} FROM {$safeTable} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Introspects columns for SQLite tables using PRAGMA table_info.
     *
     * @return array<string, array{name: string, type: string, is_nullable: bool, default: mixed}>
     */
    private static function fetchSqliteColumns(PDO $pdo, string $tableName): array
    {
        $columns = [];
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $stmt = $pdo->query("PRAGMA table_info({$safeTable})");
        if ($stmt !== false) {
            /** @var array<int, array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $fieldName = (string) ($row['name'] ?? '');
                if ($fieldName === '') {
                    continue;
                }
                $columns[$fieldName] = [
                    'name'        => $fieldName,
                    'type'        => (string) ($row['type'] ?? ''),
                    'is_nullable' => ((int) ($row['notnull'] ?? 0)) === 0,
                    'default'     => $row['dflt_value'] ?? null,
                ];
            }
        }

        return $columns;
    }

    /**
     * Introspects columns for MySQL tables using SHOW COLUMNS.
     *
     * @return array<string, array{name: string, type: string, is_nullable: bool, default: mixed}>
     */
    private static function fetchMysqlColumns(PDO $pdo, string $tableName): array
    {
        $columns = [];
        $safeTable = SqlIdentifierValidator::quote($tableName);
        $stmt = $pdo->query("SHOW COLUMNS FROM {$safeTable}");
        if ($stmt !== false) {
            /** @var array<int, array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $fieldName = isset($row['Field']) ? (string) $row['Field'] : '';
                if ($fieldName === '') {
                    continue;
                }
                $columns[$fieldName] = [
                    'name'        => $fieldName,
                    'type'        => (string) ($row['Type'] ?? ''),
                    'is_nullable' => ((string) ($row['Null'] ?? '')) === 'YES',
                    'default'     => $row['Default'] ?? null,
                ];
            }
        }

        return $columns;
    }

    /**
     * Fallback verification when table metadata cannot be introspected.
     */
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
}
