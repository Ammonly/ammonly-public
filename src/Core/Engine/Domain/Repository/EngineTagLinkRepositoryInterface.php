<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for physical per-module integer record-tag link tables (`{prefix}mod_{module}_tags`),
 * tag usage counters, tier-isolated creator names, and deleted-tag record label scrubbing.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface EngineTagLinkRepositoryInterface
{
    /**
     * Resolves the physical per-module tag link table name for a given tier prefix and module ID.
     */
    public function resolveModuleTagLinkTableForPrefix(string $prefix, int $moduleId): string;

    /**
     * Checks whether the physical per-module tag link table exists via cached schema helper introspection.
     */
    public function linkTableExists(string $linkTable): bool;

    /**
     * Ensures the physical per-module tag link table `{prefix}mod_{module}_tags` exists.
     */
    public function ensureModuleTagLinkTable(string $linkTable): void;

    /**
     * Synchronizes integer links `(record_id, tag_id)` in `{linkTable}` for a record.
     *
     * @param list<int> $tagIds
     */
    public function syncRecordTagIds(string $linkTable, int $recordId, array $tagIds, int $actorUserId): void;

    /**
     * Resolves usage counts grouped by `tag_id` in `{linkTable}`.
     *
     * @param list<int> $ids
     * @return array<int, int>
     */
    public function fetchTagUsageCounts(string $linkTable, array $ids): array;

    /**
     * Resolves creator display names strictly from the active tier's own users table.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    public function fetchTierCreatorNames(array $ids): array;

    /**
     * Fetches a local tag summary row (`id`, `tag_group_id`, `module_id`, `value`, `label`).
     *
     * @return array<string, mixed>|null
     */
    public function findLocalTagSummaryRow(int $groupId, int $valueId): ?array;

    /**
     * Updates a local tag catalog row by primary key and group ID.
     *
     * @param array{label: string, value: string, color: string, special_access: int} $fields
     */
    public function updateLocalTagValue(int $groupId, int $valueId, array $fields): void;

    /**
     * Deletes a local tag catalog row by primary key and group ID.
     */
    public function deleteLocalTagValue(int $groupId, int $valueId): void;

    /**
     * Purges integer link rows for `$valueId` and strips `$deletedLabel` from `{module}_records.tags`.
     *
     * @param callable(mixed): list<string> $parseList
     */
    public function purgeTagLinksAndRefreshRecords(
        string $linkTable,
        int $valueId,
        string $deletedLabel,
        callable $parseList,
    ): void;
}
