<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain query and pivot persistence contract for hierarchy tree traversal, relation option lookups,
 * and Many-to-Many (M:M) pivot associations.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface EngineRelationQueryRepositoryInterface
{
    /**
     * Fetches a single hierarchy node row by primary key.
     *
     * @return array<string, mixed>|null
     */
    public function findHierarchyRecord(
        string $tableName,
        string $primaryKey,
        string $colList,
        int $recordId,
    ): ?array;

    /**
     * Fetches the positive `parent_id` of a node (`null` when root or absent).
     */
    public function findParentRecordId(string $tableName, int $recordId): ?int;

    /**
     * Fetches child rows for a frontier batch of parent IDs (`IN (...)`).
     *
     * @param list<int> $parentIds
     * @return list<array<string, mixed>>
     */
    public function fetchHierarchyChildrenRows(
        string $tableName,
        string $colList,
        array $parentIds,
        string $accessFilter,
        bool $ordered,
    ): array;

    /**
     * Fetches child primary-key IDs for a frontier batch of parent IDs (`IN (...)`).
     *
     * @param list<int> $parentIds
     * @return list<int>
     */
    public function fetchHierarchyChildrenIds(
        string $tableName,
        array $parentIds,
        string $accessFilter,
    ): array;

    /**
     * Executes a bounded relation autocomplete/modal search query.
     *
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchRelationOptionRows(
        string $tableName,
        string $selectCols,
        string $whereClause,
        array $params,
        int $limit,
    ): array;

    /**
     * Fetches linked M:M target records joined through the intermediate pivot table.
     *
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchMmRelatedRecords(
        string $selectCols,
        string $fromAndJoinSql,
        string $whereSql,
        array $params,
        int $limit,
    ): array;

    /**
     * Counts and fetches a paginated slice of available M:M target records not yet linked.
     *
     * @param array{
     *     quoted_target_table: string,
     *     select_cols: string,
     *     where_sql: string,
     *     sort_field: string,
     *     sort_order: string,
     *     page: int,
     *     per_page: int
     * } $querySpec
     * @param array<string, mixed> $params
     * @return array{
     *     total: int,
     *     page: int,
     *     total_pages: int,
     *     records: list<array<string, mixed>>
     * }
     */
    public function countAndFetchMmAvailableRecords(array $querySpec, array $params): array;

    /**
     * Inserts an M:M pivot link row idempotently (`INSERT IGNORE` / `INSERT OR IGNORE`).
     *
     * @param array<string, mixed> $info
     */
    public function executeMmPivotLink(array $info, int $sourceRecordId, int $targetRecordId): bool;

    /**
     * Deletes an M:M pivot link row between source and target records.
     *
     * @param array<string, mixed> $info
     */
    public function executeMmPivotUnlink(array $info, int $sourceRecordId, int $targetRecordId): bool;

    /**
     * Runs an M:M link hook and persistence callback inside an atomic transaction.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function runInTransaction(callable $callback): mixed;
}
