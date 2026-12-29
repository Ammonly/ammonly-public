<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain query and mutation contract for Kanban batch card signals (parent junction matching,
 * planned calendar follow-ups, checklist weighted progress) and stage/status transitions.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface EngineKanbanSignalsRepositoryInterface
{
    /**
     * Batch-fetches raw record rows keyed by integer primary key ID.
     *
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    public function fetchRawRowsById(string $table, array $ids): array;

    /**
     * Queries M:M junction pivot tables for target record IDs linked to `$parentId`.
     *
     * @return array<int, true>
     */
    public function fetchMmJunctionTargetIds(
        string $prefix,
        string $parentMod,
        string $targetMod,
        int $parentId,
    ): array;

    /**
     * Batch-detects target record IDs possessing at least one active planned calendar follow-up.
     *
     * @param list<int> $ids
     * @return array<int, true>
     */
    public function fetchRecordIdsWithPlannedFollowup(
        string $calTable,
        string $targetModule,
        array $ids,
        string $nowUtc,
    ): array;

    /**
     * Batch-computes weighted checklist completion percentages (`0..100`) keyed by target record ID.
     *
     * @param list<int> $ids
     * @return array<int, int>
     */
    public function fetchBatchChecklistPercentages(
        string $itemsTable,
        string $relTable,
        string $targetModule,
        array $ids,
    ): array;

    /**
     * Persists enriched process stage columns (`probability`, `weighted_value`, `margin`, `reason`, etc.).
     *
     * @param array<string, mixed> $data
     */
    public function updateEnrichedStageColumns(string $table, int $recordId, array $data): void;

    /**
     * Executes an atomic Kanban status column update with optional stage progress/completion mutations.
     *
     * @param array{
     *     extra_sql: string,
     *     extra_params: array<string, mixed>
     * } $stageMutation
     */
    public function executeStatusTransitionUpdate(
        string $table,
        string $statusCol,
        int $id,
        string $trimmedStatus,
        array $stageMutation,
    ): bool;
}
