<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Synchronization Queue Repository Contract.
 *
 * Manages reliable persistence and state transitions for asynchronous sync retry queue.
 *
 * @package App\Core\Sync\Domain\Repository
 */
interface SyncQueueRepositoryInterface
{
    /**
     * Enqueues an entity synchronization job for deferred or retry execution.
     *
     * @param array<string, mixed> $item
     * @return int Inserted queue record ID.
     */
    public function enqueue(array $item): int;

    /**
     * Fetches pending tasks scheduled for immediate execution.
     *
     * @param int $limit
     * @return list<array<string, mixed>>
     */
    public function fetchPendingBatch(int $limit = 50): array;

    /**
     * Marks queue task as currently being processed.
     */
    public function markProcessing(int $queueId): void;

    /**
     * Marks queue task as successfully completed.
     */
    public function markCompleted(int $queueId): void;

    /**
     * Marks queue task as failed, scheduling next retry with exponential backoff or final dead-letter.
     */
    public function markFailed(int $queueId, string $errorMessage, int $retryDelaySeconds = 60): void;

    /**
     * Returns total number of pending tasks in queue.
     */
    public function countPending(): int;
}
