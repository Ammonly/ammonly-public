<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain contract for bulk record mutations, conversion row locks, catalog pricing batches, and line-item lookups.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface EngineBulkAndConversionRepositoryInterface
{
    /**
     * Reads `bulk_edit_limit` from `{prefix}core_settings_records`, falling back to `$defaultLimit`.
     */
    public function fetchBulkEditLimitSetting(string $settingsTable, int $defaultLimit): int;

    /**
     * Executes a pre-validated bulk `UPDATE` or `DELETE` statement and returns affected row count.
     *
     * @param list<mixed> $bindings
     */
    public function applyBulkMutationStatement(string $sql, array $bindings): int;

    /**
     * Batch-loads active catalog pricing rows across chunked `IN (...)` queries, keyed by integer ID.
     *
     * @param list<int> $entityIds
     * @return array<int, array<string, mixed>>
     */
    public function fetchCatalogPricingBatch(
        string $selectHeadSql,
        string $filterTailSql,
        array $entityIds,
        int $chunkSize = 500,
    ): array;

    /**
     * Locks and fetches the conversion source row (`SELECT ... FOR UPDATE` on MySQL/MariaDB).
     *
     * @param list<string> $lockColumns
     * @return array<string, mixed>|null
     */
    public function fetchLockedConversionSourceRow(
        string $tableName,
        string $primaryKey,
        array $lockColumns,
        int $sourceRecordId,
    ): ?array;

    /**
     * Resolves parent `record_id` for a line-item primary key in `$lineItemsTable`.
     */
    public function findLineItemParentRecordId(string $lineItemsTable, int $itemId): ?int;

    /**
     * Checks fallback `{prefix}core_record_favorites` membership for non-standard table prefixes.
     */
    public function hasFallbackFavoriteRow(
        string $favoritesTable,
        string $moduleName,
        int $recordId,
        int $actorUserId,
    ): bool;
}
