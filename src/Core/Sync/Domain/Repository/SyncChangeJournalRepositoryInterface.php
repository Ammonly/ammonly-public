<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for Transactional Outbox Change Journal state transitions and telemetry.
 *
 * @package App\Core\Sync\Domain\Repository
 */
interface SyncChangeJournalRepositoryInterface
{
    /**
     * Finds the latest pending queue job ID for the given `(sourceTier, moduleName, sourceRecordId)` tuple.
     */
    public function findPendingQueueId(string $sourceTier, string $moduleName, int $sourceRecordId): ?int;

    /**
     * Coalesces an updated payload hash, changed fields list, and operation onto an existing pending entry.
     */
    public function coalescePendingEntry(
        int $queueId,
        string $payloadHash,
        string $changedFieldsJson,
        string $operation
    ): void;

    /**
     * Attaches payload checksum and changed fields JSON to a newly enqueued outbox entry.
     */
    public function attachPayloadMetadata(int $queueId, string $payloadHash, string $changedFieldsJson): void;

    /**
     * Atomically transitions a pending outbox entry to `processing` with a worker lock token.
     */
    public function claimJobForWorker(int $queueId, string $workerToken, string $lockedAt): bool;

    /**
     * Releases expired `processing` leases whose `locked_at` timestamp precedes the cutoff back to `pending`.
     */
    public function reclaimStaleLocks(string $cutoffDatetime): int;

    /**
     * Renews the active worker lease timestamp on a `processing` job fenced by `$workerToken`.
     */
    public function renewJobLease(int $queueId, string $workerToken, string $lockedAt): bool;

    /**
     * Marks a job `completed` (optionally fenced by `$workerToken`) and runs the post-update callback atomically.
     *
     * @param callable(): void|null $inTransactionCallback
     */
    public function completeJobAtomically(
        int $queueId,
        ?int $targetRecordId,
        string $processedAt,
        ?callable $inTransactionCallback = null,
        ?string $workerToken = null,
    ): bool;

    /**
     * Returns live status counts, identity map total, and recent queue records for Monitor telemetry.
     *
     * @return array{
     *     counts: array{
     *         pending: int,
     *         processing: int,
     *         completed: int,
     *         failed: int,
     *         synced_identities: int
     *     },
     *     recent_queue: list<array<string, mixed>>
     * }
     */
    public function fetchOutboxMonitorTelemetry(): array;
}
