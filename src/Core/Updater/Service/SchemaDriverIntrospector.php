<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use PDO;

/**
 * Introspects live database schema metadata and translates canonical MySQL/MariaDB DDL for driver execution.
 *
 * @phpstan-import-type ParsedTable from SqlTableDefinitionParser
 * @phpstan-type LiveColumn array{
 *     normalized_type: string,
 *     nullable: bool,
 *     comment: string,
 *     default: ?string,
 *     has_default: bool,
 *     position: int
 * }
 * @phpstan-type LiveIndex array{
 *     unique: bool,
 *     fulltext?: bool,
 *     columns: list<string>,
 *     order: int
 * }
 * @package App\Core\Updater\Service
 */
final class SchemaDriverIntrospector
{
    private const string IDENTIFIER_PATTERN = '/^\w+$/';

    /** @var array<string, string> */
    private array $liveCreateTableCache = [];

    public function __construct(
        private readonly PDO $pdo,
        private readonly SqlTableDefinitionParser $parser = new SqlTableDefinitionParser(),
    ) {
    }

    public function resetCache(): void
    {
        $this->liveCreateTableCache = [];
    }

    public function getDriverName(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    /** @return array<string, bool> */
    public function fetchLiveTables(string $driver): array
    {
        $query = $driver === 'sqlite'
            ? "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"
            : 'SHOW TABLES';
        $stmt = $this->pdo->query($query);
        if ($stmt === false) {
            return [];
        }

        $tables = [];
        while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
            if (is_array($row) && isset($row[0]) && is_string($row[0]) && $row[0] !== '') {
                $tables[$row[0]] = true;
            }
        }

        return $tables;
    }

    /** @return array<string, LiveColumn> */
    public function fetchLiveColumns(string $tableName, string $driver): array
    {
        if (preg_match(self::IDENTIFIER_PATTERN, $tableName) !== 1) {
            return [];
        }

        $sql = $driver === 'sqlite' ? "PRAGMA table_info(`{$tableName}`)" : "SHOW FULL COLUMNS FROM `{$tableName}`";
        $stmt = $this->pdo->query($sql);
        if ($stmt === false) {
            return [];
        }

        $columns = [];
        $position = 0;
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (!is_array($row)) {
                continue;
            }
            $parsed = $this->parseLiveColumnRow($row, $driver, $position);
            if ($parsed !== null) {
                $columns[$parsed[0]] = $parsed[1];
                $position++;
            }
        }

        return $columns;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: string, 1: LiveColumn}|null
     */
    private function parseLiveColumnRow(array $row, string $driver, int $position): ?array
    {
        if ($driver === 'sqlite' && isset($row['name']) && is_string($row['name'])) {
            $rawDefault = $row['dflt_value'] ?? null;

            return [$row['name'], [
                'normalized_type' => $this->parser->normalizeColumnType((string) ($row['type'] ?? '')),
                'nullable'        => ((int) ($row['notnull'] ?? 0)) === 0,
                'comment'         => '',
                'default'         => is_scalar($rawDefault) ? (string) $rawDefault : null,
                'has_default'     => array_key_exists('dflt_value', $row),
                'position'        => $position,
            ]];
        }
        if (isset($row['Field']) && is_string($row['Field'])) {
            $rawDefault = $row['Default'] ?? null;

            return [$row['Field'], [
                'normalized_type' => $this->parser->normalizeColumnType((string) ($row['Type'] ?? '')),
                'nullable'        => strtoupper((string) ($row['Null'] ?? 'YES')) === 'YES',
                'comment'         => isset($row['Comment']) && is_string($row['Comment']) ? $row['Comment'] : '',
                'default'         => is_scalar($rawDefault) ? (string) $rawDefault : null,
                'has_default'     => array_key_exists('Default', $row),
                'position'        => $position,
            ]];
        }

        return null;
    }

    /** @return array<string, LiveIndex> */
    public function fetchLiveIndexes(string $tableName, string $driver): array
    {
        if (preg_match(self::IDENTIFIER_PATTERN, $tableName) !== 1) {
            return [];
        }

        $sql = $driver === 'sqlite' ? "PRAGMA index_list(`{$tableName}`)" : "SHOW INDEX FROM `{$tableName}`";
        $stmt = $this->pdo->query($sql);
        if ($stmt === false) {
            return [];
        }

        $indexes = [];
        $order = 0;
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (is_array($row)) {
                $this->appendLiveIndexRow($indexes, $row, $driver, $order);
            }
        }

        return $indexes;
    }

    /**
     * @param array<string, LiveIndex> $indexes
     * @param array<string, mixed>     $row
     */
    private function appendLiveIndexRow(array &$indexes, array $row, string $driver, int &$order): void
    {
        $colKey = $driver === 'sqlite' ? 'name' : 'Key_name';
        $name = isset($row[$colKey]) && is_string($row[$colKey]) ? $row[$colKey] : '';
        if ($name === '') {
            return;
        }
        if (!isset($indexes[$name])) {
            $isUnique = $driver === 'sqlite'
                ? ((int) ($row['unique'] ?? 0)) === 1
                : (isset($row['Non_unique']) && (int) $row['Non_unique'] === 0);
            $isFulltext = $driver !== 'sqlite'
                && strtoupper((string) ($row['Index_type'] ?? '')) === 'FULLTEXT';
            $indexes[$name] = [
                'unique'   => $isUnique,
                'fulltext' => $isFulltext,
                'columns'  => [],
                'order'    => $order++,
            ];
        }
        $colName = ($driver !== 'sqlite' && isset($row['Column_name']) && is_string($row['Column_name']))
            ? trim($row['Column_name'])
            : '';
        if ($colName !== '') {
            $indexes[$name]['columns'][] = $colName;
        }
    }

    public function hasLiveJsonValidConstraint(string $tableName, string $colName): bool
    {
        if (preg_match(self::IDENTIFIER_PATTERN, $tableName) !== 1) {
            return false;
        }

        $ddl = $this->fetchLiveCreateTableDdl($tableName);
        $pattern = '/\bjson_valid\s*\(\s*`?' . preg_quote($colName, '/') . '`?\s*\)/i';

        return $ddl !== '' && preg_match($pattern, $ddl) === 1;
    }

    public function fetchLiveCreateTableDdl(string $tableName): string
    {
        if (preg_match(self::IDENTIFIER_PATTERN, $tableName) !== 1) {
            return '';
        }
        if (!array_key_exists($tableName, $this->liveCreateTableCache)) {
            $ddl = '';
            try {
                $stmt = $this->pdo->query("SHOW CREATE TABLE `{$tableName}`");
                $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_NUM) : false;
                $ddl = is_array($row) && isset($row[1]) && is_string($row[1]) ? $row[1] : '';
            } catch (Exception $e) {
                error_log('[SchemaDriverIntrospector] SHOW CREATE TABLE skipped: ' . $e->getMessage());
            }
            $this->liveCreateTableCache[$tableName] = $ddl;
        }

        return $this->liveCreateTableCache[$tableName];
    }

    /** @param array<string, ParsedTable> $expectedTables */
    public function adaptDdlForDriver(string $sql, string $driver, array $expectedTables): string
    {
        $adapted = $sql;
        if ($driver !== 'sqlite') {
            return $adapted;
        }

        $likePattern = '/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`?(\w+)`?\s+LIKE\s+`?(\w+)`?;$/i';
        $idxPattern = '/^ALTER\s+TABLE\s+`?(\w+)`?\s+ADD\s+(UNIQUE\s+|FULLTEXT\s+)?INDEX\s+`?(\w+)`?\s*\((.+)\);$/i';
        if (preg_match($likePattern, trim($sql), $m) && isset($expectedTables[$m[2]])) {
            $adapted = str_replace('`' . $m[2] . '`', '`' . $m[1] . '`', $expectedTables[$m[2]]['create_sql']);
        } elseif (preg_match($idxPattern, trim($sql), $m)) {
            $unique = stripos(trim($m[2]), 'UNIQUE') === 0 ? 'UNIQUE ' : '';
            $sqliteCols = (string) preg_replace('/\(\d+\)/', '', $m[4]);
            $adapted = sprintf('CREATE %sINDEX IF NOT EXISTS `%s` ON `%s` (%s);', $unique, $m[3], $m[1], $sqliteCols);
        }

        return $adapted;
    }
}
