<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Search\Domain\Repository\SearchIndexRepositoryInterface;
use App\Core\Search\Infrastructure\Repository\SearchIndexMetadataInspector;
use App\Core\Search\Infrastructure\Repository\SqlSearchIndexRepository;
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

    private ?PDO $pdo;
    private SearchIndexMetadataInspector $inspector;
    private SearchIndexRepositoryInterface $repository;

    public function __construct(
        PDO|SearchIndexRepositoryInterface $pdo,
        ?SearchIndexMetadataInspector $inspector = null,
        ?SearchIndexRepositoryInterface $repository = null,
    ) {
        $this->pdo = $pdo instanceof PDO ? $pdo : null;
        $this->inspector = $inspector ?? new SearchIndexMetadataInspector($this->pdo ?? new PDO('sqlite::memory:'));
        $this->repository = $repository ?? (
            $pdo instanceof SearchIndexRepositoryInterface
                ? $pdo
                : new SqlSearchIndexRepository($pdo, $this->inspector)
        );
    }

    /** @return list<string> */
    public function getIndexedColumns(string $tableName): array
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return [];
        }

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
        $idxName = SqlSearchIndexRepository::buildColumnIndexName(self::INDEX_PREFIX_SEARCH, $tableName, $columnName);

        return $this->repository->createSearchIndex($tableName, $columnName, $idxName);
    }

    /** Drops search-managed B-Tree and FULLTEXT indexes for a table column. */
    public function dropIndex(string $tableName, string $columnName): bool
    {
        if (!SqlIdentifierValidator::isValid($tableName) || !SqlIdentifierValidator::isValid($columnName)) {
            return false;
        }
        $idxName = SqlSearchIndexRepository::buildColumnIndexName(self::INDEX_PREFIX_SEARCH, $tableName, $columnName);
        $ftName = SqlSearchIndexRepository::buildColumnIndexName(self::INDEX_PREFIX_FULLTEXT, $tableName, $columnName);

        return $this->repository->dropSearchIndexes($tableName, $idxName, $ftName);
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

        return (new SearchFulltextIndexManager($this->repository))->synchronize($tableName, array_values($columns));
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
            $isMysql = $this->pdo !== null && (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
            if ($isMysql && $tableColumnsMap !== []) {
                $createdCount = $this->repository->synchronizeMysqlBulkBtreeIndexes(
                    $tableColumnsMap,
                    self::INDEX_PREFIX_SEARCH
                );
                $manager = new SearchFulltextIndexManager($this->repository);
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
}
