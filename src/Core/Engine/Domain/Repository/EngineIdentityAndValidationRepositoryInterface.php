<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain contract for identity hydration and engine validation catalog/uniqueness checks.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface EngineIdentityAndValidationRepositoryInterface
{
    /**
     * Fetches assigned organizational structure IDs for `$userId` from `{prefix}rel_users_structure`.
     *
     * @return list<int>
     */
    public function fetchUserStructureIds(string $relTable, int $userId): array;

    /**
     * Executes schema-adaptive user identity queries and returns the row, `null` when missing, or `false` on DB error.
     *
     * @param list<string> $candidateQueries
     * @return array<string, mixed>|null|false
     */
    public function fetchUserIdentityRow(int $userId, array $candidateQueries): array|null|false;

    /**
     * Looks up `id`, `table_name`, and `primary_key` for a module by machine name.
     *
     * @return array{id: int, table_name: ?string, primary_key: string}|null
     */
    public function findModuleTableMetadata(string $modulesTable, string $moduleName): ?array;

    /**
     * Checks whether a picklist primary key exists in `{prefix}core_picklist_records`.
     */
    public function picklistExists(string $picklistsTable, int $picklistId): bool;

    /**
     * Counts users assigned to `$structureId` in `{prefix}rel_users_structure`.
     */
    public function countStructureUsers(string $relTable, int $structureId): int;

    /**
     * Counts records in `$table` matching `$column = $value` (excluding `$excludeRecordId` when set).
     */
    public function countMatchingFieldValues(
        string $table,
        string $column,
        mixed $value,
        ?int $excludeRecordId = null,
    ): int;

    /**
     * Returns the first blocked (`special_access != 1`) tag label for `$moduleId`, or `null` when all are allowed.
     *
     * @param list<string> $tags
     */
    public function findFirstBlockedTagLabel(string $tagValuesTable, int $moduleId, array $tags): ?string;
}
