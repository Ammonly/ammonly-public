<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use Exception;
use PDO;

/**
 * Inspects MySQL/MariaDB and SQLite table indexes, column types, and searchable field definitions
 * with strict SqlIdentifierValidator enforcement and parameterized information_schema queries.
 *
 * @package App\Core\Search\Infrastructure\Repository
 */
final readonly class SearchIndexMetadataInspector
{
    public function __construct(private PDO $pdo)
    {
    }

    /** @return list<string> */
    public function getIndexedColumns(string $tableName): array
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return [];
        }

        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? $this->getSqliteIndexedColumns($tableName)
            : $this->fetchMysqlIndexField($tableName, 'Column_name');
    }

    /** @return list<string> */
    public function fetchMysqlIndexField(string $tableName, string $fieldKey, ?PDO $conn = null): array
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return [];
        }

        $items = [];
        try {
            $quoted = SqlIdentifierValidator::quote($tableName);
            $stmt = ($conn ?? $this->pdo)->query("SHOW INDEX FROM {$quoted}");
            while ($stmt && ($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
                $items[] = isset($row[$fieldKey]) ? (string) $row[$fieldKey] : '';
            }
        } catch (Exception $e) {
            error_log('[SearchIndexMetadataInspector] fetchMysqlIndexField failed: ' . $e->getMessage());

            return [];
        }

        return array_values(array_unique(array_filter($items, static fn(string $v): bool => $v !== '')));
    }

    /** @return list<string> */
    public function getSqliteIndexedColumns(string $tableName): array
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return [];
        }

        $idxStmt = $this->pdo->query('PRAGMA index_list(' . SqlIdentifierValidator::quote($tableName) . ')');
        if ($idxStmt === false) {
            return [];
        }

        $cols = [];
        while ($idx = $idxStmt->fetch(PDO::FETCH_ASSOC)) {
            $name = (string) ($idx['name'] ?? '');
            if ($name === '' || !SqlIdentifierValidator::isValid($name)) {
                continue;
            }
            $infoStmt = $this->pdo->query('PRAGMA index_info(' . SqlIdentifierValidator::quote($name) . ')');
            while ($infoStmt && ($info = $infoStmt->fetch(PDO::FETCH_ASSOC))) {
                $cols[] = isset($info['name']) ? (string) $info['name'] : '';
            }
        }

        return array_values(array_unique(array_filter($cols, static fn(string $c): bool => $c !== '')));
    }

    public function resolveMysqlColumnType(PDO $ddlPdo, string $tableName, string $columnName): string
    {
        if (!SqlIdentifierValidator::isValid($tableName) || !SqlIdentifierValidator::isValid($columnName)) {
            return '';
        }

        try {
            $stmt = $ddlPdo->prepare(
                'SELECT `COLUMN_TYPE` FROM `information_schema`.`COLUMNS` '
                . 'WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = :table AND `COLUMN_NAME` = :col LIMIT 1'
            );
            $stmt->execute([':table' => $tableName, ':col' => $columnName]);
            $colType = $stmt->fetchColumn();

            return is_string($colType) ? strtolower($colType) : '';
        } catch (Exception $e) {
            error_log('[SearchIndexMetadataInspector] resolveMysqlColumnType failed: ' . $e->getMessage());

            return '';
        }
    }

    /** @return array{0: array<string, list<string>>, 1: array<string, array<string, string>>} */
    public function preloadMysqlMetadata(PDO $ddlPdo): array
    {
        $indexed = [];
        $types = [];
        try {
            $idxStmt = $ddlPdo->query(
                'SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()'
            );
            foreach ($idxStmt ? $idxStmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
                $indexed[(string) $r['TABLE_NAME']][] = (string) $r['COLUMN_NAME'];
            }
            $colStmt = $ddlPdo->query(
                'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS '
                . 'WHERE TABLE_SCHEMA=DATABASE()'
            );
            foreach ($colStmt ? $colStmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
                $types[(string) $r['TABLE_NAME']][(string) $r['COLUMN_NAME']] = strtolower((string) $r['COLUMN_TYPE']);
            }
        } catch (Exception $e) {
            error_log('[SearchIndexMetadataInspector] preloadMysqlMetadata failed: ' . $e->getMessage());
        }

        return [$indexed, $types];
    }

    /** @return array<string, array<string, string>> */
    public function collectGlobalSearchTableColumns(string $prefix): array
    {
        $fieldTable = SqlIdentifierValidator::quote($prefix . 'core_field_records');
        $modTable = SqlIdentifierValidator::quote($prefix . 'core_module_records');
        $sql = 'SELECT `m`.`table_name`, `f`.`field_key`, `f`.`uitype_id`, `f`.`validation_rules` '
            . "FROM {$fieldTable} AS `f` "
            . "JOIN {$modTable} AS `m` ON `m`.`id` = `f`.`module_id` "
            . 'WHERE `f`.`is_global_search` = 1 AND `f`.`is_system` = 0 AND `m`.`is_active` = 1';

        $stmt = $this->pdo->query($sql);
        if ($stmt === false) {
            return [];
        }

        /** @var array<string, array<string, string>> $tableColumnsMap */
        $tableColumnsMap = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $table = trim((string) ($row['table_name'] ?? ''));
            if ($table !== '' && SqlIdentifierValidator::isValid($table)) {
                foreach ($this->resolveTargetColumnsForField($row) as $col) {
                    $tableColumnsMap[$table][$col] = $col;
                }
            }
        }

        return $tableColumnsMap;
    }

    public function fetchModuleTableName(string $prefix, int $moduleId): string
    {
        $modTable = SqlIdentifierValidator::quote($prefix . 'core_module_records');
        $stmt = $this->pdo->prepare("SELECT `table_name` FROM {$modTable} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $moduleId]);
        $tableName = (string) ($stmt->fetchColumn() ?: '');

        return SqlIdentifierValidator::isValid($tableName) ? $tableName : '';
    }

    /** @return array<string, mixed>|null */
    public function fetchFieldRow(string $prefix, int $moduleId, int $fieldId): ?array
    {
        $fieldTable = SqlIdentifierValidator::quote($prefix . 'core_field_records');
        $sql = 'SELECT `field_key`, `uitype_id`, `is_global_search`, `validation_rules` '
            . "FROM {$fieldTable} WHERE `id` = :id AND `module_id` = :mod LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $fieldId, ':mod' => $moduleId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $fieldRow
     * @return list<string>
     */
    public function resolveTargetColumnsForField(array $fieldRow): array
    {
        $uitypeId = (int) ($fieldRow['uitype_id'] ?? 0);
        $rawRules = $fieldRow['validation_rules'] ?? null;
        if ($uitypeId === 1010 || (is_string($rawRules) && str_contains($rawRules, 'composite_fields'))) {
            $decoded = is_array($rawRules) ? $rawRules : [];
            if (is_string($rawRules)) {
                $parsed = json_decode($rawRules, true);
                $decoded = is_array($parsed) ? $parsed : [];
            }
            $comp = is_array($decoded['composite_fields'] ?? null) ? $decoded['composite_fields'] : [];
            $valid = array_values(array_unique(array_filter(
                array_map(static fn(mixed $v): string => trim((string) $v), $comp),
                static fn(string $c): bool => SqlIdentifierValidator::isValid($c)
            )));
            if ($valid !== []) {
                return $valid;
            }
        }
        $fieldKey = trim((string) ($fieldRow['field_key'] ?? ''));

        return SqlIdentifierValidator::isValid($fieldKey) ? [$fieldKey] : [];
    }
}
