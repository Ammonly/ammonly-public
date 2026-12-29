<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Transactional persistence contract for asynchronous picklist value reassignment and deletion.
 *
 * @package App\Modules\Panel\Automation\Queue\Domain\Repository
 */
interface PicklistReassignmentRepositoryInterface
{
    /**
     * Lists module physical table names and field keys referencing the given picklist identifier.
     *
     * @return list<array{table_name: string, field_key: string}>
     */
    public function findReferencingFields(int $picklistId): array;

    /**
     * Atomically reassigns picklist values across active-tier tables and deletes the obsolete picklist value record.
     *
     * @param list<array{table_name: string, field_key: string}> $targetFields
     * @param (callable(int): void)|null                         $onFieldProcessed Invoked with 1-based processed count.
     * @return int Total number of updated module rows across all matching active-tier tables.
     */
    public function reassignAndDeleteAtomically(
        array $targetFields,
        int $oldValueId,
        ?int $newValueId,
        ?string $oldCode,
        ?string $newCode,
        ?callable $onFieldProcessed = null,
    ): int;
}
