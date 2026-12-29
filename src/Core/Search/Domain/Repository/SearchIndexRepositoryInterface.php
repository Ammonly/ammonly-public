<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence and DDL contract for managing global search indexes and search limit settings.
 *
 * @package App\Core\Search\Domain\Repository
 */
interface SearchIndexRepositoryInterface
{
    /**
     * Synchronizes the table-wide full-text index for the given searchable text columns.
     *
     * @param list<string> $searchableColumns
     */
    public function synchronizeFulltextTableIndex(string $tableName, array $searchableColumns): bool;

    /**
     * Creates a per-column B-Tree or prefix search index on a module table.
     */
    public function createSearchIndex(string $tableName, string $columnName, string $indexName): bool;

    /**
     * Drops search-managed B-Tree and full-text indexes for a single column.
     */
    public function dropSearchIndexes(string $tableName, string $btreeIndexName, string $fulltextIndexName): bool;

    /**
     * Synchronizes bulk B-Tree indexes across a map of module tables on MySQL/MariaDB.
     *
     * @param array<string, array<string, string>> $tableColumnsMap
     */
    public function synchronizeMysqlBulkBtreeIndexes(array $tableColumnsMap, string $indexPrefix): int;

    /**
     * Resolves configured `global_search_limit` setting from `{prefix}core_settings_records`.
     */
    public function findConfiguredSearchLimit(string $tablePrefix): ?int;
}
