<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for record companion state flags (favorites, shared pins, exclusive ownership locks)
 * and transactional group-scoped sequential ordering.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface EngineRecordCompanionStateRepositoryInterface
{
    /**
     * Atomically toggles per-user favorite membership for a record and returns the new favorite state.
     */
    public function toggleUserFavorite(
        string $tablePrefix,
        string $moduleName,
        int $recordId,
        int $userId,
        ?string $recordsTable,
    ): bool;

    /**
     * Checks whether a record is marked as favorite by the given user.
     */
    public function isUserFavorite(
        string $tablePrefix,
        string $moduleName,
        int $recordId,
        int $userId,
        ?string $recordsTable,
    ): bool;

    /**
     * Lists all record IDs marked as favorite by the user in a module.
     *
     * @return list<int>
     */
    public function fetchUserFavoriteRecordIds(
        string $tablePrefix,
        string $moduleName,
        int $userId,
        ?string $recordsTable,
    ): array;

    /**
     * Atomically toggles `is_pinned` on an authorized record row, returning `null` when `0` rows matched.
     *
     * @param array<string, mixed> $params
     */
    public function toggleRecordPin(
        string $quotedTable,
        int $recordId,
        string $whereSql,
        array $params,
    ): ?bool;

    /**
     * Conditionally acquires an exclusive record lock (`is_locked = 1`), returning `false` on race collision.
     */
    public function acquireRecordLock(
        string $tableName,
        int $recordId,
        int $actorUserId,
        string $lockedAt,
        bool $canForce,
    ): bool;

    /**
     * Releases an exclusive record lock (`is_locked = 0`, `locked_by = NULL`, `locked_at = NULL`).
     */
    public function releaseRecordLock(string $tableName, int $recordId): void;

    /**
     * Fetches `COALESCE(MAX(order_col), 0)` within the given group `WHERE` scope.
     *
     * @param array<string, mixed> $params
     */
    public function fetchMaxGroupOrder(
        string $quotedTable,
        string $quotedCol,
        string $whereSql,
        array $params,
    ): int;

    /**
     * Locks scoped group rows inside a transaction, computes the target ID order via `$planFinalIds`,
     * and persists contiguous `1..N` sequence positions.
     *
     * @param array<string, mixed>        $scopeParams
     * @param callable(list<int>): list<int> $planFinalIds
     * @return list<int>
     */
    public function executeScopedGroupOrderMutation(
        string $quotedTable,
        string $quotedCol,
        string $whereSql,
        array $scopeParams,
        callable $planFinalIds,
    ): array;

    /**
     * Locks an explicit list of IDs inside a transaction and persists contiguous `1..N` sequence positions.
     *
     * @param list<int> $finalIds
     * @return list<int>
     */
    public function executeUnscopedBatchOrderMutation(
        string $quotedTable,
        string $quotedCol,
        array $finalIds,
    ): array;
}
