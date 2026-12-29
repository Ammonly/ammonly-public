<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain contract for loading declarative record-lock field metadata and picklist option lock policies.
 *
 * @phpstan-type ModuleLockMeta array{
 *     picklist_fields: array<string, array{picklist_id: int, picklist_name: string}>,
 *     editable_when_locked: array<string, bool>
 * }
 */
interface RecordLockPolicyRepositoryInterface
{
    /**
     * Checks whether the underlying persistence driver supports live schema introspection.
     */
    public function isRealDriver(): bool;

    /**
     * Loads module field lock exemptions (`is_editable_when_locked`) and picklist field bindings.
     *
     * @return ModuleLockMeta
     */
    public function fetchModuleLockMeta(string $tablePrefix, string $moduleName): array;

    /**
     * Loads raw picklist option lock policy rows for a given picklist ID.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchPicklistPolicyRows(string $tablePrefix, int $picklistId): array;
}
