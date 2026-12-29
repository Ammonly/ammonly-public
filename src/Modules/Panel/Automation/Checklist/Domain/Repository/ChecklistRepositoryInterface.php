<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Checklist\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Checklist\Domain\Model\ChecklistItemDefinition;
use App\Modules\Panel\Automation\Checklist\Domain\Model\ChecklistRelationRecord;

/**
 * Port interface for Checklist definitions, dictionary stages, and persistent execution relations.
 *
 * @package App\Modules\Panel\Automation\Checklist\Domain\Repository
 */
interface ChecklistRepositoryInterface
{
    public function hasActiveItemsForModule(string $targetModule, ?string $prefixOverride = null): bool;

    /**
     * @return list<ChecklistItemDefinition>
     */
    public function findItemsByModule(
        string $targetModule,
        bool $activeOnly = true,
        ?string $prefixOverride = null
    ): array;

    public function findItemById(int $checklistId, ?string $prefixOverride = null): ?ChecklistItemDefinition;

    /**
     * @return array<int, ChecklistRelationRecord> Keyed by `checklist_id`.
     */
    public function findRelationsForRecord(
        string $targetModule,
        int $targetRecordId,
        ?string $prefixOverride = null
    ): array;

    /**
     * Persists a completed state on `<prefix>_rel_checklist_records` (creating or updating the relation).
     */
    public function markItemCompleted(
        ChecklistItemDefinition $item,
        int $targetRecordId,
        string $recordStageValue,
        int $actorUserId,
        ?string $note = null,
        ?string $prefixOverride = null
    ): ChecklistRelationRecord;

    /**
     * Marks an existing relation as revoked (`is_completed = 0`) WITHOUT deleting the relation row.
     */
    public function markItemRevoked(
        ChecklistItemDefinition $item,
        int $targetRecordId,
        string $recordStageValue,
        int $actorUserId,
        ?string $note = null,
        ?string $prefixOverride = null
    ): ChecklistRelationRecord;

    /**
     * Updates or creates the execution note directly on the relation row.
     */
    public function saveRelationNote(
        ChecklistItemDefinition $item,
        int $targetRecordId,
        string $recordStageValue,
        int $actorUserId,
        ?string $note,
        ?string $prefixOverride = null
    ): ChecklistRelationRecord;

    /**
     * Resolves picklist stage metadata (`value`, `label`, `sort_order`, `color`, `icon_class`) for a module field.
     *
     * @return list<array{value: string, label: string, sort_order: int, color: string, icon_class: string}>
     */
    public function findStageOptionsForModuleField(
        string $targetModule,
        string $stageField,
        ?string $prefixOverride = null
    ): array;

    /**
     * Lists single-select picklist fields (`uitype_id = 6001`) available on a module for the designer.
     *
     * @return list<array{field_key: string, label: string, picklist_id: int}>
     */
    public function findPicklistFieldsForModule(string $targetModule, ?string $prefixOverride = null): array;

    /**
     * Updates `sort_order` and optional `stage_value` / `parent_id` for checklist items in bulk.
     *
     * @param list<array{id: int, sort_order: int, stage_value?: string, parent_id?: ?int}> $items
     */
    public function reorderItems(array $items, ?string $prefixOverride = null, ?string $targetModule = null): void;
}
