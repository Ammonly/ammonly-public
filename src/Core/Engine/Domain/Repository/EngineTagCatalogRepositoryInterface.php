<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain persistence contract for system tag groups, tag catalog values, module/group lookups,
 * and canonical cross-tier sync source resolution.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface EngineTagCatalogRepositoryInterface
{
    /**
     * Lists all tag value rows belonging to a tag group ID ordered by `sort_order`, `id`.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchTagsByGroupId(int $groupId): array;

    /**
     * Lists active (`special_access = 1`) tag value rows for a module ID.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchActiveTagsByModuleId(int $moduleId): array;

    /**
     * Fetches tag catalog rows linked to a specific record ID via `{linkTable}`.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchRecordLinkedTags(string $linkTable, int $recordId): array;

    /**
     * Inserts a new active tag value row with auto-incremented `sort_order` and returns the created row map.
     *
     * @return array<string, mixed>
     */
    public function insertTagValue(
        int $targetGroupId,
        int $moduleId,
        string $shortVal,
        string $shortLbl,
        string $safeColor,
        int $userId,
    ): array;

    /**
     * Ensures a module tag group exists in `core_tag_records` and returns its positive group ID.
     */
    public function ensureModuleTagGroup(
        int $moduleId,
        string $modName,
        string $modLabel,
        int $userId,
    ): int;

    /**
     * Finds a tag value row by `(group_id, value_id)`.
     *
     * @return array<string, mixed>|null
     */
    public function findTagValueById(int $groupId, int $valueId): ?array;

    /**
     * Finds an existing tag value row case-insensitively matching `$label` on `label` or `value`.
     *
     * @return array<string, mixed>|null
     */
    public function findTagValueByLabel(int $groupId, int $moduleId, string $label): ?array;

    /**
     * Fetches raw module metadata (`name`, `label`, `table_name`) from `core_module_records`.
     *
     * @return array<string, mixed>|null
     */
    public function findModuleMetadataRow(int $moduleId): ?array;

    /**
     * Resolves `module_id` bound to a tag group ID (`0` when absent).
     */
    public function findTagGroupModuleId(int $groupId): int;

    /**
     * Resolves canonical `(module_name, group_name)` names for outbox tag mirror payloads.
     *
     * @return array{module_name: string, group_name: string}|null
     */
    public function resolveCanonicalSourceContext(int $moduleId, int $groupId): ?array;
}
