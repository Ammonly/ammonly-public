<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Search\Domain\Repository\SearchIndexRepositoryInterface;
use Exception;
use PDO;
use PDOException;

/**
 * SQL & DDL implementation of `SearchIndexRepositoryInterface` across MySQL/MariaDB and SQLite.
 *
 * @package App\Core\Search\Infrastructure\Repository
 */
final readonly class SqlSearchIndexRepository implements SearchIndexRepositoryInterface
{
    private const string TEXT_TYPE_PATTERN = '/^(?:var)?char\b|^(?:tiny|medium|long)?text\b/i';
    private const string STOPWORD_SWITCH = 'SET SESSION innodb_ft_enable_stopword = ';

    private SearchIndexMetadataInspector $inspector;
    private SearchFulltextIndexCatalog $catalog;

    public function __construct(
        private PDO $pdo,
        ?SearchIndexMetadataInspector $inspector = null,
        ?SearchFulltextIndexCatalog $catalog = null,
    ) {
        $this->inspector = $inspector ?? new SearchIndexMetadataInspector($this->pdo);
        $this->catalog = $catalog ?? new SearchFulltextIndexCatalog();
    }

    /** @param list<string> $searchableColumns */
    public function synchronizeFulltextTableIndex(string $tableName, array $searchableColumns): bool
    {
        $ddlPdo = FallbackPdoResolver::resolveSchemaAdminConnection($this->pdo) ?? $this->pdo;
        if (!$this->catalog->supportsFulltext($ddlPdo) || !SqlIdentifierValidator::isValid($tableName)) {
            return false;
        }

        $covered = false;
        try {
            SqlTableSchemaHelper::resetCache();
            $wanted = $this->resolveSortedTextColumns($ddlPdo, $tableName, $searchableColumns);
            $current = $this->catalog->columnsFor($ddlPdo, $tableName);
            $sortedCurrent = $current;
            sort($sortedCurrent);
            if ($wanted !== $sortedCurrent) {
                $this->rebuildFulltextDdl($ddlPdo, $tableName, $wanted, $current !== []);
            }
            $covered = $wanted !== [];
        } catch (PDOException $e) {
            error_log('[SqlSearchIndexRepository] Fulltext sync failed for ' . $tableName . ': ' . $e->getMessage());
        } finally {
            SqlTableSchemaHelper::resetCache();
        }

        return $covered;
    }

    public function createSearchIndex(string $tableName, string $columnName, string $indexName): bool
    {
        if (
            !SqlIdentifierValidator::isValid($tableName)
            || !SqlIdentifierValidator::isValid($columnName)
            || !SqlIdentifierValidator::isValid($indexName)
        ) {
            return false;
        }

        $ddlPdo = FallbackPdoResolver::resolveSchemaAdminConnection($this->pdo) ?? $this->pdo;
        $driver = (string) $ddlPdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $qIdx = SqlIdentifierValidator::quote($indexName);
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
            error_log('[SqlSearchIndexRepository] createSearchIndex failed: ' . $e->getMessage());
        }

        return $created;
    }

    public function dropSearchIndexes(string $tableName, string $btreeIndexName, string $fulltextIndexName): bool
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return false;
        }

        $ddlPdo = FallbackPdoResolver::resolveSchemaAdminConnection($this->pdo) ?? $this->pdo;
        $qTable = SqlIdentifierValidator::quote($tableName);

        try {
            if ((string) $ddlPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $ddlPdo->exec('DROP INDEX IF EXISTS ' . SqlIdentifierValidator::quote($btreeIndexName));
            } else {
                $existingIndexes = $this->inspector->fetchMysqlIndexField($tableName, 'Key_name', $ddlPdo);
                foreach ([$btreeIndexName, $fulltextIndexName] as $candidate) {
                    if (in_array($candidate, $existingIndexes, true)) {
                        $qCandidate = SqlIdentifierValidator::quote($candidate);
                        $ddlPdo->exec("DROP INDEX {$qCandidate} ON {$qTable}");
                    }
                }
            }

            return true;
        } catch (Exception $e) {
            error_log('[SqlSearchIndexRepository] dropSearchIndexes failed: ' . $e->getMessage());

            return false;
        }
    }

    /** @param array<string, array<string, string>> $tableColumnsMap */
    public function synchronizeMysqlBulkBtreeIndexes(array $tableColumnsMap, string $indexPrefix): int
    {
        $ddlPdo = FallbackPdoResolver::resolveSchemaAdminConnection($this->pdo) ?? $this->pdo;
        [$indexedMap, $columnTypesMap] = $this->inspector->preloadMysqlMetadata(
            $ddlPdo,
            array_keys($tableColumnsMap)
        );
        $createdCount = 0;

        foreach ($tableColumnsMap as $table => $cols) {
            $existing = $indexedMap[$table] ?? $this->inspector->getIndexedColumns($table);
            $tCols = $columnTypesMap[$table] ?? null;
            [$addClauses, $addedCols] = $this->buildMysqlBulkAddClauses(
                $ddlPdo,
                $table,
                $cols,
                $existing,
                $tCols,
                $indexPrefix
            );
            if ($addClauses !== []) {
                $createdCount += $this->applyBulkOrSingleMysqlIndexes(
                    $ddlPdo,
                    $table,
                    $addClauses,
                    $addedCols,
                    $indexPrefix
                );
            }
        }

        return $createdCount;
    }

    public function findConfiguredSearchLimit(string $tablePrefix): ?int
    {
        $table = $tablePrefix . 'core_settings_records';
        if (!SqlIdentifierValidator::isValid($table)) {
            return null;
        }
        $quotedTable = SqlIdentifierValidator::quote($table);

        try {
            $stmt = $this->pdo->prepare("SELECT `setting_value` FROM {$quotedTable} WHERE `setting_key` = :k LIMIT 1");
            $stmt->execute([':k' => 'global_search_limit']);
            $val = $stmt->fetchColumn();

            return ($val !== false && is_numeric($val) && (int) $val > 0) ? (int) $val : null;
        } catch (PDOException $e) {
            error_log('Failed to resolve configured search limit: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * @param list<string> $addClauses
     * @param list<string> $addedCols
     */
    private function applyBulkOrSingleMysqlIndexes(
        PDO $ddlPdo,
        string $table,
        array $addClauses,
        array $addedCols,
        string $indexPrefix,
    ): int {
        try {
            $ddlPdo->exec(sprintf(
                'ALTER TABLE %s %s',
                SqlIdentifierValidator::quote($table),
                implode(', ', $addClauses)
            ));

            return count($addedCols);
        } catch (Exception) {
            $count = 0;
            foreach ($addedCols as $col) {
                $idxName = self::buildColumnIndexName($indexPrefix, $table, $col);
                $count += $this->createSearchIndex($table, $col, $idxName) ? 1 : 0;
            }

            return $count;
        }
    }

    /**
     * @param array<string, string>      $cols
     * @param list<string>               $existing
     * @param array<string, string>|null $tCols
     * @return array{0: list<string>, 1: list<string>}
     */
    private function buildMysqlBulkAddClauses(
        PDO $ddl,
        string $tbl,
        array $cols,
        array $existing,
        ?array $tCols,
        string $indexPrefix,
    ): array {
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
            $qIdx = SqlIdentifierValidator::quote(self::buildColumnIndexName($indexPrefix, $tbl, $col));
            $qCol = SqlIdentifierValidator::quote($col);
            $keySpec = $this->isFullKeyMysqlType($colType) ? $qCol : "{$qCol}(64)";
            $addClauses[] = "ADD INDEX {$qIdx} ({$keySpec})";
            $addedCols[] = $col;
        }

        return [$addClauses, $addedCols];
    }

    public static function buildColumnIndexName(string $prefix, string $tableName, string $columnName): string
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName, 'table_name');
        $safeCol = SqlIdentifierValidator::assertIdentifier($columnName, 'column_name');
        $name = sprintf('%s_%s_%s', $prefix, substr(hash('sha256', $safeTable), 0, 6), substr($safeCol, 0, 40));

        return SqlIdentifierValidator::assertIdentifier($name, 'index_name');
    }

    /** @param list<string> $wanted */
    private function rebuildFulltextDdl(PDO $ddlPdo, string $tableName, array $wanted, bool $dropExisting): void
    {
        $qTable = SqlIdentifierValidator::quote($tableName);
        $qIndex = SqlIdentifierValidator::quote(SearchFulltextIndexCatalog::indexName($tableName));
        if ($dropExisting) {
            $ddlPdo->exec("ALTER TABLE {$qTable} DROP INDEX {$qIndex}");
        }
        if ($wanted === []) {
            return;
        }
        $columns = implode(', ', array_map(SqlIdentifierValidator::quote(...), $wanted));
        $ddlPdo->exec(self::STOPWORD_SWITCH . 'OFF');
        try {
            $ddlPdo->exec("ALTER TABLE {$qTable} ADD FULLTEXT INDEX {$qIndex} ({$columns})");
        } finally {
            $ddlPdo->exec(self::STOPWORD_SWITCH . 'DEFAULT');
        }
    }

    /**
     * @param list<string> $searchableColumns
     * @return list<string>
     */
    private function resolveSortedTextColumns(PDO $ddlPdo, string $tableName, array $searchableColumns): array
    {
        $types = SqlTableSchemaHelper::getTableColumns($ddlPdo, $tableName);
        $textCols = array_values(array_filter(
            array_unique($searchableColumns),
            static fn(string $column): bool
                => preg_match(self::TEXT_TYPE_PATTERN, $types[$column]['type'] ?? '') === 1
        ));
        $filtered = SqlTableSchemaHelper::filterNonBinaryColumns($ddlPdo, $tableName, $textCols);
        sort($filtered);

        return $filtered;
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
