<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for the Shop Tier transactional outbox (`s_core_sync_outbox`).
 *
 * Supports coalesced upsert debouncing for noisy cart mutations alongside atomic worker claiming
 * and stale lease recovery.
 *
 * @package App\Core\Sync\Domain\Repository
 */
interface ShopSyncOutboxRepositoryInterface
{
    public function hasOutboxTable(): bool;

    /**
     * Enqueues or slides the debounce window for `(entityType, entityId, operation)`.
     */
    public function upsertEvent(
        string $entityType,
        int $entityId,
        string $operation = 'update',
        ?string $payloadHash = null,
        int $debounceSeconds = 0
    ): void;

    /**
     * Releases expired `processing` leases back to `pending`.
     */
    public function reclaimStaleLocks(int $staleSeconds = 300): int;

    /**
     * Atomically claims due `pending` outbox jobs whose `debounce_until <= now`.
     *
     * @return list<array<string, mixed>>
     */
    public function claimDueBatch(int $limit = 50): array;

    public function markCompleted(int $id): void;

    public function markRetryOrFailed(int $id, string $errorMessage, int $backoffSeconds, bool $exhausted): void;
}
