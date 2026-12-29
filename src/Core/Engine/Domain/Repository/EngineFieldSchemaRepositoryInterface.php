<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain contract for module field metadata creation, composite subfield visibility, and drag-and-drop ordering.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface EngineFieldSchemaRepositoryInterface
{
    /**
     * Checks whether `$fieldKey` already exists in `$moduleId`.
     */
    public function fieldKeyExists(int $moduleId, string $fieldKey): bool;

    /**
     * Deletes a field metadata row by ID and module ID during compensating rollback.
     */
    public function deleteFieldRecord(int $moduleId, int $fieldId): void;

    /**
     * Fetches module `table_alias`, next `sort_order`, and optional composite subfield column expressions.
     *
     * @param list<string> $compositeKeys
     * @return array{alias: string, sort_order: int, expressions: array<string, string>}
     */
    public function fetchFieldCreationContext(int $moduleId, array $compositeKeys = []): array;

    /**
     * Inserts a prepared row into `{prefix}core_field_records` and returns its generated ID.
     *
     * @param array<string, mixed> $insertParams
     */
    public function insertFieldRow(array $insertParams): int;

    /**
     * Resolves `[table_name, primary_key]` for a related module name from `{prefix}core_module_records`.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function resolveRelationMetadata(string $relationModule): array;

    /**
     * Marks composite subfields as hidden across `create,edit,detail,list` views.
     *
     * @param list<string> $compositeKeys
     */
    public function hideSubfields(int $moduleId, array $compositeKeys, string $updatedAt): void;

    /**
     * Validates section ownership (when `$referencedSectionIds` is non-empty) and persists field ordering updates.
     *
     * @param list<int>                                                  $referencedSectionIds
     * @param list<array{id: int, sort_order: int, section_id: ?int}>    $updates
     */
    public function applyFieldReorderBatch(
        int $moduleId,
        array $referencedSectionIds,
        array $updates,
        bool $includeSectionAssignment,
        string $updatedAt,
    ): int;
}
