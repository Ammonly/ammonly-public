<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for atomic record merges, relation relinking (1:M, M:M, hierarchy, co-owners),
 * source soft-deletion, and ticket spent-hours recalculation.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface EngineRecordMergeRepositoryInterface
{
    /**
     * Executes a merge workflow atomically inside a database transaction when not already in one.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function runInTransaction(callable $callback): mixed;

    /**
     * Checks whether a physical column exists on the given table.
     */
    public function hasTableColumn(string $tableName, string $columnName): bool;

    /**
     * Fetches a full record row enriched with security and co-owner snapshot columns for merge validation.
     *
     * @return array<string, mixed>|null
     */
    public function fetchRecordForMerge(string $tableName, int $recordId): ?array;

    /**
     * Resolves the Panel catalog module ID matching the physical table name or module slug.
     */
    public function resolveModuleId(string $moduleName, string $tableName): int;

    /**
     * Relinks self-referential `parent_id` rows from `$sourceId` onto `$masterId`, clearing self-cycles.
     */
    public function relinkSelfHierarchy(string $tableName, int $masterId, int $sourceId): int;

    /**
     * Fetches active 1:M relation target tables and foreign key columns for a source module ID.
     *
     * @return list<array{target_field_key: string, table_name: string}>
     */
    public function fetchActiveOneToManyRelations(int $moduleId): array;

    /**
     * Fetches active M:M relation pivot definitions from the Panel catalog.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchActiveManyToManyRelations(): array;

    /**
     * Relinks a direct foreign-key column on `$table` from `$sourceId` to `$masterId`.
     */
    public function relinkForeignKeyColumn(string $table, string $column, int $masterId, int $sourceId): int;

    /**
     * Relinks `target_record_id` rows scoped by `target_module` on `$table` from `$sourceId` to `$masterId`.
     */
    public function relinkPolymorphicTargetRecord(
        string $table,
        string $moduleName,
        int $masterId,
        int $sourceId,
    ): void;

    /**
     * Relinks an M:M junction pivot table from `$sourceId` to `$masterId`, deduplicating collisions.
     */
    public function relinkPivotTable(
        string $pivotTable,
        string $moduleName,
        bool $isSource,
        int $masterId,
        int $sourceId,
    ): int;

    /**
     * Relinks `{tableName}_co_owners` rows from `$sourceId` onto `$masterId`, purging duplicate collisions.
     */
    public function relinkCoOwnersTable(string $tableName, int $masterId, int $sourceId): int;

    /**
     * Soft-deletes a merged source record (`special_access = 3`) and clears `parent_id` when present.
     */
    public function softDeleteMergedSourceRecord(string $tableName, int $sourceId): void;

    /**
     * Persists validated field overrides, merged tags JSON, and co-owner assignments on the master record.
     *
     * @param array<string, mixed>  $validatedOverrides
     * @param list<string>|null     $mergedTags
     * @param list<int|string>      $mergedCoOwners
     */
    public function persistMergedMasterColumnsAndCoOwners(
        string $tableName,
        int $masterId,
        array $validatedOverrides,
        ?array $mergedTags,
        array $mergedCoOwners,
    ): void;

    /**
     * Recalculates ticket `spent_hours` from linked work-time rows and appends a system audit comment.
     *
     * @param list<int>                  $mergedIds
     * @param array{audit_uid: int, owner_uid: int} $actorIds
     */
    public function recalculateTicketSpentHoursAndAuditComment(
        string $tableName,
        string $prefix,
        int $masterId,
        array $mergedIds,
        array $actorIds,
    ): void;
}
