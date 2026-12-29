<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for dedicated per-module polymorphic relation companion tables (`{records_table}_relations`).
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface EngineRelationPolymorphicRepositoryInterface
{
    /**
     * Upserts a polymorphic target reference for `(record_id, relation_key)` on the companion table.
     */
    public function upsertPolymorphicRelation(
        string $table,
        int $sourceRecordId,
        string $relationKey,
        int $targetModuleId,
        int $targetRecordId,
    ): void;

    /**
     * Removes a single polymorphic relation key for a source record on the companion table.
     */
    public function deletePolymorphicRelation(string $table, int $sourceRecordId, string $relationKey): void;

    /**
     * Removes all polymorphic relations owned by a source record on the companion table.
     */
    public function deleteAllPolymorphicRelationsForRecord(string $table, int $sourceRecordId): void;

    /**
     * Batch-fetches polymorphic relations keyed by `[record_id][relation_key]` for positive record IDs.
     *
     * @param list<int> $cleanIds
     * @return array<int, array<string, array{target_module_id: int, target_record_id: int}>>
     */
    public function batchFetchPolymorphicRelations(string $table, array $cleanIds): array;
}
