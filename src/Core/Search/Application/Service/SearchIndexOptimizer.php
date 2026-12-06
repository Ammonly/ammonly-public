<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Search\Infrastructure\Repository\SearchIndexMetadataInspector;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;

/**
 * Search Index Optimizer & Advisor.
 *
 * Manages the per-column B-Tree and prefix indexes of searchable module columns and delegates the table-wide
 * full-text index, which serves the word-based search modes, to SearchFulltextIndexManager.
 *
 * @package App\Core\Search\Application\Service
 */
final readonly class SearchIndexOptimizer
{
    private const string INDEX_PREFIX_SEARCH = 'idx_srch';
    private const string INDEX_PREFIX_FULLTEXT = 'idx_ft';

    private SearchIndexMetadataInspector $inspector;

    public function __construct(
        private PDO $pdo,
        ?SearchIndexMetadataInspector $inspector = null,
    ) {
        $this->inspector = $inspector ?? new SearchIndexMetadataInspector($this->pdo);
    }

    /** @return list<string> */
    public function getIndexedColumns(string $tableName): array
    {
        return $this->inspector->getIndexedColumns($tableName);
    }

    /**
     * @param list<string> $searchableFields
     * @return array{indexed: list<string>, created: list<string>, skipped: list<string>}
     */
    public function optimizeModuleIndexes(ModuleMetadata $module, array $searchableFields): array
    {
        $table = $module->tableName;
        if ($table === '' || !SqlIdentifierValidator::isValid($table)) {
            return ['indexed' => [], 'created' => [], 'skipped' => []];
        }

        $existing = $this->getIndexedColumns($table);
        $created = [];
        $skipped = [];
        foreach ($searchableFields as $field) {
            if (!SqlIdentifierValidator::isValid($field)) {
                $skipped[] = $field;
            } elseif (!in_array($field, $existing, true) && $this->createIndex($table, $field)) {
                $created[] = $field;
                $existing[] = $field;
            } elseif (!in_array($field, $existing, true)) {
                $skipped[] = $field;
            }
        }

        return ['indexed' => $existing, 'created' => $created, 'skipped' => $skipped];
    }

    /** Creates a B-Tree index for a non-TEXT/JSON/BLOB searchable column based on its physical SQL type. */
    public function createIndex(string $tableName, string $columnName): bool
    {
        if (!SqlIdentifierValidator::isValid($tableName) || !SqlIdentifierValidator::isValid($columnName)) {
            return false;
        }

        $ddlPdo = FallbackPdoResolver::resolveSchemaAdminConnection($this->pdo) ?? $this->pdo;
        $driver = (string) $ddlPdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $idxName = $this->buildIndexName(self::INDEX_PREFIX_SEARCH, $tableName, $columnName);
        $qIdx = SqlIdentifierValidator::quote($idxName);
        $qTable = SqlIdentifierValidator::quote($tableName);
        $qCol = SqlIdentifierValidator::quote($columnName);
        $created = false;

        try {
            if ($driver === 'sqlite') {
                $ddlPdo->exec("CREATE INDEX IF NOT EXISTS {$qIdx} ON {$qTable} ({$qCol})");
                $created = true;
            } else {
                $colType = $this->inspector->resolveMysqlColumnType($ddlPdo, $tableName, $columnName);
                if ($this->isBtreeSearchableMysqlType($colType)) {
                    $spec = $this->isFullKeyMysqlType($colType) ? $qCol : "{$qCol}(64)";
                    $ddlPdo->exec("CREATE INDEX {$qIdx} ON {$qTable} ({$spec})");
                    $created = true;
                }
            }
        } catch (Exception $e) {
            error_log('[SearchIndexOptimizer] ensureIndex failed: ' . $e->getMessage());
        }

        return $created;
    }

    /** Drops search-managed B-Tree and FULLTEXT indexes for a table column. */
    public function dropIndex(string $tableName, string $columnName): bool
    {
        if (!SqlIdentifierValidator::isValid($tableName) || !SqlIdentifierValidator::isValid($columnName)) {
            return false;
        }

        $ddlPdo = FallbackPdoResolver::resolveSchemaAdminConnection($this->pdo) ?? $this->pdo;
        $idxName = $this->buildIndexName(self::INDEX_PREFIX_SEARCH, $tableName, $columnName);
        $ftName = $this->buildIndexName(self::INDEX_PREFIX_FULLTEXT, $tableName, $columnName);
        $qTable = SqlIdentifierValidator::quote($tableName);

        try {
            if ((string) $ddlPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $ddlPdo->exec('DROP INDEX IF EXISTS ' . SqlIdentifierValidator::quote($idxName));
            } else {
                $existingIndexes = $this->inspector->fetchMysqlIndexField($tableName, 'Key_name', $ddlPdo);
                foreach ([$idxName, $ftName] as $candidate) {
                    if (in_array($candidate, $existingIndexes, true)) {
                        $qCandidate = SqlIdentifierValidator::quote($candidate);
                        $ddlPdo->exec("DROP INDEX {$qCandidate} ON {$qTable}");
                    }
                }
            }

            return true;
        } catch (Exception $e) {
            error_log('[SearchIndexOptimizer] dropIndex failed: ' . $e->getMessage());

            return false;
        }
    }

    /** Synchronizes database index for a single field definition when is_global_search is toggled or saved. */
    public function synchronizeFieldIndex(int $moduleId, int $fieldId, ?string $tablePrefix = null): bool
    {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (!SqlIdentifierValidator::isValid($prefix)) {
            return false;
        }

        try {
            $tableName = $this->inspector->fetchModuleTableName($prefix, $moduleId);
            $fieldRow = $tableName !== '' ? $this->inspector->fetchFieldRow($prefix, $moduleId, $fieldId) : null;
            if ($fieldRow !== null) {
                $isSearchable = !empty($fieldRow['is_global_search']);
                $existingCols = $this->getIndexedColumns($tableName);
                foreach ($this->inspector->resolveTargetColumnsForField($fieldRow) as $col) {
                    if ($isSearchable && !in_array($col, $existingCols, true)) {
                        $this->createIndex($tableName, $col);
                    } elseif (!$isSearchable) {
                        $this->dropIndex($tableName, $col);
                    }
                }
                $this->synchronizeFulltextIndex($tableName, $prefix);
            }

            return $fieldRow !== null;
        } catch (Exception $e) {
            error_log('[SearchIndexOptimizer] synchronizeFieldIndex failed: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Rebuilds the table-wide full-text index of one module table from its current searchable columns.
     *
     * @param array<string, bool> $pending Searchable flags that are being saved and are not in the catalog yet.
     */
    public function synchronizeFulltextIndex(string $tableName, string $prefix, array $pending = []): bool
    {
        $columns = $this->inspector->collectGlobalSearchTableColumns($prefix)[$tableName] ?? [];
        foreach ($pending as $column => $isSearchable) {
            unset($columns[$column]);
            if ($isSearchable) {
                $columns[$column] = $column;
            }
        }

        return (new SearchFulltextIndexManager($this->pdo))->synchronize($tableName, array_values($columns));
    }

    /** Synchronizes database indexes for all fields marked with is_global_search = 1. */
    public function synchronizeAllGlobalSearchIndexes(?string $tablePrefix = null): int
    {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (!SqlIdentifierValidator::isValid($prefix)) {
            return 0;
        }

        $createdCount = 0;
        try {
            $tableColumnsMap = $this->inspector->collectGlobalSearchTableColumns($prefix);
            if ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' && $tableColumnsMap !== []) {
                $createdCount = $this->synchronizeMysqlBulkIndexes($tableColumnsMap);
                $manager = new SearchFulltextIndexManager($this->pdo);
                foreach ($tableColumnsMap as $table => $cols) {
                    $manager->synchronize((string) $table, array_values($cols));
                }

                return $createdCount;
            }
            foreach ($tableColumnsMap as $table => $cols) {
                $existing = $this->getIndexedColumns($table);
                foreach ($cols as $col) {
                    if (!in_array($col, $existing, true) && $this->createIndex($table, $col)) {
                        $createdCount++;
                        $existing[] = $col;
                    }
                }
            }
        } catch (Exception $e) {
            error_log('[SearchIndexOptimizer] synchronizeAllGlobalSearchIndexes failed: ' . $e->getMessage());
        }

        return $createdCount;
    }

    /** @param array<string, array<string, string>> $tableColumnsMap */
    private function synchronizeMysqlBulkIndexes(array $tableColumnsMap): int
    {
        $ddlPdo = FallbackPdoResolver::resolveSchemaAdminConnection($this->pdo) ?? $this->pdo;
        [$indexedMap, $columnTypesMap] = $this->inspector->preloadMysqlMetadata($ddlPdo);
        $createdCount = 0;

        foreach ($tableColumnsMap as $table => $cols) {
            $existing = $indexedMap[$table] ?? $this->getIndexedColumns($table);
            $tCols = $columnTypesMap[$table] ?? null;
            [$addClauses, $addedCols] = $this->buildMysqlBulkAddClauses($ddlPdo, $table, $cols, $existing, $tCols);
            if ($addClauses === []) {
                continue;
            }
            try {
                $ddlPdo->exec(sprintf(
                    'ALTER TABLE %s %s',
                    SqlIdentifierValidator::quote($table),
                    implode(', ', $addClauses)
                ));
                $createdCount += count($addedCols);
            } catch (Exception) {
                foreach ($addedCols as $col) {
                    $createdCount += $this->createIndex($table, $col) ? 1 : 0;
                }
            }
        }

        return $createdCount;
    }

    /**
     * @param array<string, string>      $cols
     * @param list<string>               $existing
     * @param array<string, string>|null $tCols
     * @return array{0: list<string>, 1: list<string>}
     */
    private function buildMysqlBulkAddClauses(PDO $ddl, string $tbl, array $cols, array $existing, ?array $tCols): array
    {
        $addClauses = [];
        $addedCols = [];
        foreach ($cols as $col) {
            if (
                !SqlIdentifierValidator::isValid($col)
                || in_array($col, $existing, true)
                || ($tCols !== null && !isset($tCols[$col]))
            ) {
                continue;
            }
            $colType = $tCols[$col] ?? $this->inspector->resolveMysqlColumnType($ddl, $tbl, $col);
            if (!$this->isBtreeSearchableMysqlType($colType)) {
                continue;
            }
            $qIdx = SqlIdentifierValidator::quote($this->buildIndexName(self::INDEX_PREFIX_SEARCH, $tbl, $col));
            $qCol = SqlIdentifierValidator::quote($col);
            $keySpec = $this->isFullKeyMysqlType($colType) ? $qCol : "{$qCol}(64)";
            $addClauses[] = "ADD INDEX {$qIdx} ({$keySpec})";
            $addedCols[] = $col;
        }

        return [$addClauses, $addedCols];
    }

    private function buildIndexName(string $prefix, string $tableName, string $columnName): string
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName, 'table_name');
        $safeCol = SqlIdentifierValidator::assertIdentifier($columnName, 'column_name');
        $name = sprintf('%s_%s_%s', $prefix, substr(hash('sha256', $safeTable), 0, 6), substr($safeCol, 0, 40));

        return SqlIdentifierValidator::assertIdentifier($name, 'index_name');
    }

    private function isBtreeSearchableMysqlType(string $colType): bool
    {
        return $colType !== ''
            && !str_starts_with($colType, 'json')
            && !str_contains($colType, 'blob')
            && preg_match('/^(?:tiny|medium|long)?text\b/', $colType) !== 1;
    }

    private function isFullKeyMysqlType(string $colType): bool
    {
        $pattern = '/^(int|bigint|smallint|tinyint|mediumint|decimal|numeric|float|double|date|time|year|enum)/';

        return (bool) preg_match($pattern, $colType)
            || (preg_match('/^(?:var)?char\((\d+)\)/', $colType, $m) && ((int) $m[1]) <= 255);
    }
}
