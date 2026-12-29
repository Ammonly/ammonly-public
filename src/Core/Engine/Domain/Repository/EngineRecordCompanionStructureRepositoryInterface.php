<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for user organizational structure memberships, deletion dependency counts,
 * deleted-field metadata scrubbing, and declarative field/picklist dependency rule loading.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface EngineRecordCompanionStructureRepositoryInterface
{
    /**
     * Fetches assigned organizational structure IDs for a user in `$prefix` ordered ascending.
     *
     * @return list<int>
     */
    public function fetchUserStructureIds(string $prefix, int $userId): array;

    /**
     * Atomically synchronizes user assignments in `{prefix}rel_users_structure`.
     *
     * @param list<int> $targetIds
     */
    public function syncUserStructureMemberships(string $prefix, int $userId, array $targetIds): void;

    /**
     * Counts child structures, assigned users, and co-owned records blocking structure deletion.
     *
     * @return array{children: int, users: int, records: int}
     */
    public function countStructureDependencies(string $prefix, int $structureId): array;

    /**
     * Counts records co-owned by a user in `{prefix}core_record_co_owners`.
     */
    public function countUserCoOwnedRecords(string $prefix, int $userId): int;

    /**
     * Strips references to a deleted `$fieldKey` from `{prefix}core_filter_records`.
     */
    public function cleanupModuleFilterFieldReferences(string $prefix, int $moduleId, string $fieldKey): void;

    /**
     * Strips references to a deleted `$fieldKey` from `{prefix}core_relation_mm_records`.
     */
    public function cleanupModuleRelationMmFieldReferences(string $prefix, int $moduleId, string $fieldKey): void;

    /**
     * Queries active declarative field or picklist dependency rules for a module.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchModuleDependencyRules(string $table, int $moduleId, string $moduleName): array;

    /**
     * Checks whether `{tablePrefix}mod_pdf_template_records` contains an active PDF template for `$moduleName`.
     */
    public function hasActiveModulePdfTemplates(string $tablePrefix, string $moduleName): bool;
}
