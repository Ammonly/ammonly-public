<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Queue\Domain\Model\QueueJob;
use DateTimeImmutable;

/**
 * Queue Repository Contract Interface.
 *
 * Defines persistence operations for background queue tasks and locks.
 *
 * @package App\Modules\Panel\Automation\Queue\Domain\Repository
 */
interface QueueRepositoryInterface
{
    /**
     * Enqueues a new background job.
     *
     * @param string $jobType Machine name of the job type.
     * @param string $label Human-readable title.
     * @param array<string, mixed> $payload Serialized execution parameters.
     * @param int $createdBy User ID.
     * @param int $owner Owner User ID.
     * @return int Enqueued job ID.
     */
    public function enqueue(
        string $jobType,
        string $label,
        array $payload,
        int $createdBy = 1,
        int $owner = 1
    ): int;

    /**
     * Fetches the next due pending job and locks it for execution.
     *
     * @param DateTimeImmutable $now Current timestamp.
     * @return QueueJob|null Next queue job or null if queue is empty.
     */
    public function fetchNextPending(DateTimeImmutable $now): ?QueueJob;

    /**
     * Finds and recovers stale or crashed running jobs (zombie jobs) where heartbeat timed out.
     *
     * @param int $staleSeconds Threshold in seconds since last heartbeat to consider job dead.
     * @param DateTimeImmutable $now Current timestamp.
     * @return int Count of recovered/failed zombie jobs.
     */
    public function recoverStaleJobs(int $staleSeconds, DateTimeImmutable $now): int;

    /**
     * Updates job progress and heartbeat timestamp.
     *
     * @param int $jobId Job identifier.
     * @param int $processedItems Processed work items count.
     * @param int $totalItems Total items count.
     * @param DateTimeImmutable $now Current timestamp.
     * @return void
     */
    public function updateProgress(
        int $jobId,
        int $processedItems,
        int $totalItems,
        DateTimeImmutable $now,
        ?int $expectedAttempt = null
    ): void;

    /**
     * Marks job as successfully completed.
     *
     * @param int $jobId Job identifier.
     * @param DateTimeImmutable $now Completion timestamp.
     * @param string|null $outputLog Optional execution output diagnostics log.
     * @param int|null $expectedAttempt Optional optimistic fencing attempt number.
     * @param string|null $resultUrl Optional relative URL to the produced artifact or target view.
     * @return void
     */
    public function markCompleted(
        int $jobId,
        DateTimeImmutable $now,
        ?string $outputLog = null,
        ?int $expectedAttempt = null,
        ?string $resultUrl = null,
    ): void;

    /**
     * Marks job as failed with error details.
     *
     * @param int $jobId Job identifier.
     * @param string $errorMessage Error description.
     * @param DateTimeImmutable $now Failure timestamp.
     * @param int|null $expectedAttempt Optional optimistic fencing attempt number.
     * @return void
     */
    public function markFailed(
        int $jobId,
        string $errorMessage,
        DateTimeImmutable $now,
        ?int $expectedAttempt = null
    ): void;

    /**
     * Finds a queue job by ID.
     *
     * @param int $jobId Job identifier.
     * @return QueueJob|null Found job or null.
     */
    public function findById(int $jobId): ?QueueJob;
}
