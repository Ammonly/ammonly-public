<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain Repository Contract for Batch PDF Generation Queue.
 *
 * @package App\Modules\Panel\System\Pdf\Domain\Repository
 */
interface PdfQueueRepositoryInterface
{
    /**
     * Inserts new batch queue entry into database.
     *
     * @param array<int> $recordIds
     */
    public function enqueue(
        int $templateId,
        string $module,
        array $recordIds,
        int $totalCount,
        int $createdBy = 1,
        int $actorTierId = 3,
    ): int;

    /**
     * Fetches job record by ID.
     *
     * @return array<string, mixed>|null
     */
    public function findById(int $queueId): ?array;

    /**
     * Fetches job record by random download hash.
     *
     * @return array<string, mixed>|null
     */
    public function findByDownloadHash(string $downloadHash): ?array;

    /**
     * Fetches pending batch PDF queue records ordered by scheduled timestamp.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchPendingBatch(int $batchLimit = 200): array;

    /**
     * Atomically transitions a `pending` batch PDF job to `processing` and returns true when claimed.
     */
    public function claimPendingJob(int $queueId): bool;

    /**
     * Updates processed item count and completion percentage for an active batch PDF job.
     */
    public function recordJobProgress(int $queueId, int $processedCount, int $progressPercent): void;

    /**
     * Finalizes a batch PDF job as either `completed` (with archive path and hash) or `failed` (with error message).
     */
    public function finalizeClaimedJob(
        int $queueId,
        string $status,
        ?string $resultZipPath = null,
        ?string $downloadHash = null,
        ?string $errorMessage = null,
    ): void;
}
