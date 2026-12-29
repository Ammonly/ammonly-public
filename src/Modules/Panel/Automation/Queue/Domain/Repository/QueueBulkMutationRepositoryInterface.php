<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for chunked background bulk actions with schema introspection and system-row guards.
 *
 * @package App\Modules\Panel\Automation\Queue\Domain\Repository
 */
interface QueueBulkMutationRepositoryInterface
{
    /**
     * Checks whether the physical table exists in the active tier schema.
     */
    public function hasTable(string $tableName): bool;

    /**
     * Checks whether a physical column exists on the given table.
     */
    public function hasColumn(string $tableName, string $columnName): bool;

    /**
     * Loads active user profile and company scope metadata for background actor authorization.
     *
     * @return array{profile_id: ?int, company_id: ?int}|null
     */
    public function findActiveActorScope(int $actorId): ?array;

    /**
     * Resolves and validates the physical tier table name registered for `$moduleName`.
     */
    public function resolveModuleTableName(string $moduleName): ?string;

    /**
     * Reads batched record snapshots including security and co-owner columns for per-record authorization.
     *
     * @param array<int, int|string> $recordIds
     * @return array<int, array<string, mixed>>
     */
    public function fetchRecordSnapshotsForAuthorization(string $tableName, array $recordIds): array;

    /**
     * Applies a bulk column update across authorized non-system record IDs and returns affected row count.
     *
     * @param list<int|string>     $authorizedIds
     * @param array<string, mixed> $columnValues
     */
    public function applyBulkColumnUpdate(string $tableName, array $authorizedIds, array $columnValues): int;

    /**
     * Permanently deletes authorized non-system record IDs on tables without lifecycle status columns.
     *
     * @param list<int|string> $authorizedIds
     */
    public function hardDeleteNonSystemRecords(string $tableName, array $authorizedIds): int;
}
