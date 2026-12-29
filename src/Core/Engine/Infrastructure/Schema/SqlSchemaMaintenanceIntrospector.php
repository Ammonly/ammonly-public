<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Schema;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use Exception;
use PDO;

/**
 * Uncached DDL and maintenance schema introspection helper backing `SqlTableSchemaHelper`.
 *
 * Centralizes `information_schema`, `SHOW FULL TABLES`, `SHOW FULL COLUMNS`, and `PRAGMA` queries
 * for installer, updater, backup, and sync-catalog passes so zero raw probes leak outside `Schema/`.
 *
 * @phpstan-type IndexDef array{unique: bool, type: string, columns: list<string>, sub_part?: bool}
 * @phpstan-type FullColDef array{
 *     name: string, type: string, is_nullable: bool, default: mixed,
 *     has_default: bool, extra: string, comment: string, collation: string, hidden: int
 * }
 * @package App\Core\Engine\Infrastructure\Schema
 */
final class SqlSchemaMaintenanceIntrospector
{
    private const string TYPE_BASE_TABLE = 'BASE TABLE';
    /**
     * Lists table/view names in the active or named schema.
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
        try {
            $driver = $driverOverride ?? (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

            return $driver === 'sqlite'
                ? self::listSqliteTables($pdo, $tableType)
                : self::listMysqlTables($pdo, $tableType, $databaseName);
        } catch (Exception $e) {
            if ($rethrow) {
                throw $e;
            }
            error_log('[SqlSchemaMaintenanceIntrospector] listTables failed: ' . $e->getMessage());

            return [];
        }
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
        $validTable = SqlIdentifierValidator::assertIdentifier($tableName, 'table_name');
        try {
            $driver = $driverOverride ?? (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

            return $driver === 'sqlite'
                ? self::fetchSqliteFullColumns($pdo, $validTable)
                : self::fetchMysqlFullColumns($pdo, $validTable);
        } catch (Exception $e) {
            if ($rethrow) {
                throw $e;
            }
            error_log('[SqlSchemaMaintenanceIntrospector] getFullTableColumns failed: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Preloads all non-generated columns and defaults across every table in the current schema in one pass.
     *
     * @return array<string, array{columns: list<string>, defaults: array<string, ?string>}>
     */
    public static function preloadAllNonGeneratedColumns(PDO $pdo): array
    {
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                return self::preloadSqliteNonGeneratedColumns($pdo);
            }

            return self::preloadMysqlNonGeneratedColumns($pdo);
        } catch (Exception $e) {
            error_log('[SqlSchemaMaintenanceIntrospector] preloadAllNonGeneratedColumns failed: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @return array<string, array<string, list<string>>>
     */
    public static function getSchemaIndexes(PDO $pdo): array
    {
        if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return [];
        }
        $stmt = $pdo->query(
            'SELECT `TABLE_NAME` AS `t`, `INDEX_NAME` AS `i`, `COLUMN_NAME` AS `c` FROM `information_schema`.'
            . '`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() ORDER BY `TABLE_NAME`, `INDEX_NAME`, `SEQ_IN_INDEX`'
        );
        $indexes = [];
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            if (is_array($row) && isset($row['t'], $row['i'], $row['c'])) {
                $indexes[(string) $row['t']][(string) $row['i']][] = (string) $row['c'];
            }
        }

        return $indexes;
    }

    /**
     * @return array<string, array<string, IndexDef>>
     */
    public static function getSchemaIndexDefinitions(PDO $pdo): array
    {
        if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return [];
        }
        $stmt = $pdo->query(
            'SELECT `TABLE_NAME` AS `t`, `INDEX_NAME` AS `i`, `NON_UNIQUE` AS `nu`, `INDEX_TYPE` AS `it`, '
            . '`COLUMN_NAME` AS `c`, `SUB_PART` AS `sp` FROM `information_schema`.`STATISTICS` '
            . 'WHERE `TABLE_SCHEMA` = DATABASE() ORDER BY `TABLE_NAME`, `INDEX_NAME`, `SEQ_IN_INDEX`'
        );
        /** @var array<string, array<string, IndexDef>> $defs */
        $defs = [];
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            if (!is_array($row) || !isset($row['t'], $row['i'], $row['c'])) {
                continue;
            }
            $tbl = (string) $row['t'];
            $idx = (string) $row['i'];
            $defs[$tbl][$idx] ??= [
                'unique'   => ((int) ($row['nu'] ?? 1)) === 0,
                'type'     => strtoupper((string) ($row['it'] ?? 'BTREE')),
                'columns'  => [],
                'sub_part' => false,
            ];
            $defs[$tbl][$idx]['columns'][] = (string) $row['c'];
            if (($row['sp'] ?? null) !== null) {
                $defs[$tbl][$idx]['sub_part'] = true;
            }
        }

        return $defs;
    }

    /** @param list<string> $columns @return list<string> */
    public static function filterNonBinaryColumns(PDO $pdo, string $tableName, array $columns): array
    {
        if ($columns === [] || (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return $columns;
        }
        $bin = [];
        foreach (self::getFullTableColumns($pdo, $tableName) as $col) {
            if (str_ends_with(strtolower($col['collation']), '_bin')) {
                $bin[$col['name']] = true;
            }
        }

        return array_values(array_filter($columns, static fn(string $c): bool => !isset($bin[$c])));
    }

    public static function readTableAutoIncrement(PDO $pdo, string $tableName): ?int
    {
        try {
            $stmt = $pdo->prepare(
                'SELECT `AUTO_INCREMENT` FROM `information_schema`.`TABLES` '
                . 'WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = :tbl LIMIT 1'
            );
            if ($stmt === false) {
                return null;
            }
            $stmt->execute([':tbl' => $tableName]);
            $val = $stmt->fetchColumn();

            return is_numeric($val) ? (int) $val : null;
        } catch (Exception $e) {
            error_log('[SqlSchemaMaintenanceIntrospector] readTableAutoIncrement failed: ' . $e->getMessage());

            return null;
        }
    }

    /** @return list<string> */
    private static function listSqliteTables(PDO $pdo, ?string $tableType): array
    {
        $norm = $tableType !== null ? strtoupper(trim($tableType)) : '';
        $whereType = match ($norm) {
            'VIEW' => "type = 'view'",
            self::TYPE_BASE_TABLE, 'TABLE' => "type = 'table'",
            default => "type IN ('table', 'view')",
        };
        $stmt = $pdo->query(
            "SELECT name FROM sqlite_master WHERE {$whereType} AND name NOT LIKE 'sqlite_%' ORDER BY name ASC"
        );

        return $stmt !== false ? array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN, 0))) : [];
    }

    /** @return list<string> */
    private static function listMysqlTables(PDO $pdo, ?string $tableType, ?string $databaseName): array
    {
        $fromSql = ($databaseName !== null && trim($databaseName) !== '')
            ? ' FROM ' . SqlIdentifierValidator::quote(
                SqlIdentifierValidator::assertIdentifier(trim($databaseName), 'database_name')
            )
            : '';
        $norm = $tableType !== null ? strtoupper(trim($tableType)) : '';
        $sql = match ($norm) {
            'VIEW' => "SHOW FULL TABLES{$fromSql} WHERE Table_type = 'VIEW'",
            self::TYPE_BASE_TABLE, 'TABLE' => "SHOW FULL TABLES{$fromSql} WHERE Table_type = 'BASE TABLE'",
            default => "SHOW TABLES{$fromSql}",
        };
        $stmt = $pdo->query($sql);

        return $stmt !== false ? array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN, 0))) : [];
    }

    /** @return list<FullColDef> */
    private static function fetchSqliteFullColumns(PDO $pdo, string $validTable): array
    {
        $quoted = SqlIdentifierValidator::quote($validTable);
        $stmt = $pdo->query("PRAGMA table_xinfo({$quoted})");
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        if ($rows === []) {
            $fallback = $pdo->query("PRAGMA table_info({$quoted})");
            $rows = $fallback !== false ? $fallback->fetchAll(PDO::FETCH_ASSOC) : [];
        }
        $out = [];
        foreach ($rows as $row) {
            $name = (string) ($row['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $hidden = (int) ($row['hidden'] ?? 0);
            $dflt = $row['dflt_value'] ?? null;
            $out[] = [
                'name'        => $name,
                'type'        => (string) ($row['type'] ?? ''),
                'is_nullable' => ((int) ($row['notnull'] ?? 0)) === 0,
                'default'     => $dflt,
                'has_default' => array_key_exists('dflt_value', $row),
                'extra'       => self::resolveSqliteExtraFlag($hidden, (int) ($row['pk'] ?? 0)),
                'comment'     => '',
                'collation'   => '',
                'hidden'      => $hidden,
            ];
        }

        return $out;
    }

    private static function resolveSqliteExtraFlag(int $hidden, int $pk): string
    {
        if (in_array($hidden, [2, 3], true)) {
            return 'GENERATED';
        }

        return $pk === 1 ? 'auto_increment' : '';
    }

    /** @return list<FullColDef> */
    private static function fetchMysqlFullColumns(PDO $pdo, string $validTable): array
    {
        $stmt = $pdo->query('SHOW FULL COLUMNS FROM ' . SqlIdentifierValidator::quote($validTable));
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        $out = [];
        foreach ($rows as $row) {
            $name = (string) ($row['Field'] ?? '');
            if ($name === '') {
                continue;
            }
            $dflt = $row['Default'] ?? null;
            $out[] = [
                'name'        => $name,
                'type'        => (string) ($row['Type'] ?? ''),
                'is_nullable' => strtoupper((string) ($row['Null'] ?? '')) === 'YES',
                'default'     => $dflt,
                'has_default' => array_key_exists('Default', $row),
                'extra'       => (string) ($row['Extra'] ?? ''),
                'comment'     => (string) ($row['Comment'] ?? ''),
                'collation'   => (string) ($row['Collation'] ?? ''),
                'hidden'      => 0,
            ];
        }

        return $out;
    }

    /** @return array<string, array{columns: list<string>, defaults: array<string, ?string>}> */
    private static function preloadMysqlNonGeneratedColumns(PDO $pdo): array
    {
        $stmt = $pdo->query(
            'SELECT `TABLE_NAME`, `COLUMN_NAME`, `COLUMN_DEFAULT`, `EXTRA` '
            . 'FROM `information_schema`.`COLUMNS` '
            . 'WHERE `TABLE_SCHEMA` = DATABASE() ORDER BY `TABLE_NAME`, `ORDINAL_POSITION`'
        );
        $map = [];
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            $extra = (string) ($row['EXTRA'] ?? '');
            $tbl = (string) ($row['TABLE_NAME'] ?? '');
            $col = (string) ($row['COLUMN_NAME'] ?? '');
            if ($tbl === '' || $col === '' || stripos($extra, 'GENERATED') !== false) {
                continue;
            }
            $map[$tbl] ??= ['columns' => [], 'defaults' => []];
            $map[$tbl]['columns'][] = $col;
            $map[$tbl]['defaults'][$col] = isset($row['COLUMN_DEFAULT']) ? (string) $row['COLUMN_DEFAULT'] : null;
        }

        return $map;
    }

    /** @return array<string, array{columns: list<string>, defaults: array<string, ?string>}> */
    private static function preloadSqliteNonGeneratedColumns(PDO $pdo): array
    {
        $map = [];
        foreach (self::listSqliteTables($pdo, self::TYPE_BASE_TABLE) as $tbl) {
            foreach (self::getFullTableColumns($pdo, $tbl) as $col) {
                if (in_array($col['hidden'], [1, 2, 3], true) || stripos($col['extra'], 'GENERATED') !== false) {
                    continue;
                }
                $map[$tbl] ??= ['columns' => [], 'defaults' => []];
                $map[$tbl]['columns'][] = $col['name'];
                $map[$tbl]['defaults'][$col['name']] = is_scalar($col['default']) ? (string) $col['default'] : null;
            }
        }

        return $map;
    }
}
