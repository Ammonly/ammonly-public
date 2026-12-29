<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use BadMethodCallException;
use DateTimeImmutable;

/**
 * QueueJob Domain Entity.
 *
 * Encapsulates background queue job data and state transitions.
 *
 * @package App\Modules\Panel\Automation\Queue\Domain\Model
 */
final class QueueJob
{
    public const string STATUS_PENDING = 'pending';
    public const string STATUS_RUNNING = 'running';
    public const string STATUS_COMPLETED = 'completed';
    public const string STATUS_FAILED = 'failed';
    public const string STATUS_CANCELLED = 'cancelled';

    /**
     * QueueJob constructor.
     *
     * @param int $id Unique job identifier.
     * @param string $jobType Machine name of the job handler type.
     * @param string $label Human-readable title of the task.
     * @param string $status Current execution status.
     * @param array<string, mixed> $payload Serialized execution parameters.
     * @param int $progressPercent Execution progress (0-100).
     * @param int $totalItems Total work items count.
     * @param int $processedItems Processed work items count.
     * @param int $attempts Number of execution attempts.
     * @param int $maxAttempts Maximum allowed retry attempts.
     * @param DateTimeImmutable|null $heartbeatAt Last recorded heartbeat timestamp.
     * @param DateTimeImmutable|null $startedAt Execution start timestamp.
     * @param DateTimeImmutable|null $completedAt Completion timestamp.
     * @param DateTimeImmutable|null $failedAt Failure timestamp.
     * @param string|null $errorMessage Last recorded error message.
     * @param string|null $outputLog Execution output and diagnostics log.
     * @param DateTimeImmutable|null $createdAt Creation timestamp.
     * @param DateTimeImmutable|null $updatedAt Last update timestamp.
     * @param int $createdBy User ID who enqueued the job.
     * @param int $owner User ID who owns the record.
     * @param string|null $resultUrl Optional relative URL to the produced artifact or target view.
     */
    public function __construct(
        public readonly int $id,
        public readonly string $jobType,
        public private(set) string $label,
        public private(set) string $status = self::STATUS_PENDING,
        public private(set) array $payload = [],
        public private(set) int $progressPercent = 0,
        public private(set) int $totalItems = 0,
        public private(set) int $processedItems = 0,
        public private(set) int $attempts = 0,
        public private(set) int $maxAttempts = 3,
        public private(set) ?DateTimeImmutable $heartbeatAt = null,
        public private(set) ?DateTimeImmutable $startedAt = null,
        public private(set) ?DateTimeImmutable $completedAt = null,
        public private(set) ?DateTimeImmutable $failedAt = null,
        public private(set) ?string $errorMessage = null,
        public private(set) ?string $outputLog = null,
        public private(set) ?DateTimeImmutable $createdAt = null,
        public private(set) ?DateTimeImmutable $updatedAt = null,
        public private(set) int $createdBy = 1,
        public private(set) int $owner = 1,
        public private(set) ?string $resultUrl = null,
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getJobType(): string
    {
        return $this->jobType;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPayload(): array
    {
        return $this->payload;
    }

    /**
     * Magic getter for property access and backwards compatibility.
     *
     * @param string $name Method name.
     * @param array<int, mixed> $arguments Method arguments.
     * @return mixed Property value.
     */
    public function __call(string $name, array $arguments): mixed
    {
        if (str_starts_with($name, 'get')) {
            $prop = lcfirst(substr($name, 3));
            if (property_exists($this, $prop)) {
                return $this->{$prop};
            }
        }

        throw new BadMethodCallException("Method {$name} does not exist on " . self::class);
    }

    /**
     * Updates execution progress and heartbeat.
     *
     * @param int $processed Processed items count.
     * @param int $total Total items count.
     * @param DateTimeImmutable $now Current timestamp.
     * @return void
     */
    public function recordProgress(int $processed, int $total, DateTimeImmutable $now): void
    {
        $this->processedItems = $processed;
        $this->totalItems = $total;
        $this->progressPercent = $total > 0 ? (int) min(100, round(($processed / $total) * 100)) : 100;
        $this->heartbeatAt = $now;
    }

    /**
     * Marks job as started and running.
     *
     * @param DateTimeImmutable $now Current timestamp.
     * @return void
     */
    public function markRunning(DateTimeImmutable $now): void
    {
        $this->status = self::STATUS_RUNNING;
        $this->startedAt = $now;
        $this->heartbeatAt = $now;
        $this->attempts++;
    }

    public function recordResultUrl(?string $resultUrl): void
    {
        $this->resultUrl = QueueJobExecutionResult::sanitizeRelativeUrl($resultUrl);
    }

    /**
     * Marks job as completed.
     *
     * @param DateTimeImmutable $now Current timestamp.
     * @param string|null $outputLog Optional final execution log.
     * @param string|null $resultUrl Optional relative action/download URL.
     * @return void
     */
    public function markCompleted(
        DateTimeImmutable $now,
        ?string $outputLog = null,
        ?string $resultUrl = null,
    ): void {
        $this->status = self::STATUS_COMPLETED;
        $this->completedAt = $now;
        $this->progressPercent = 100;
        if ($outputLog !== null) {
            $this->outputLog = $outputLog;
        }
        if ($resultUrl !== null) {
            $this->resultUrl = QueueJobExecutionResult::sanitizeRelativeUrl($resultUrl);
        }
    }

    /**
     * Marks job as failed with an error message.
     *
     * @param string $errorMessage Error description.
     * @param DateTimeImmutable $now Current timestamp.
     * @return void
     */
    public function markFailed(string $errorMessage, DateTimeImmutable $now): void
    {
        $this->status = self::STATUS_FAILED;
        $this->failedAt = $now;
        $this->errorMessage = $errorMessage;
    }

    /**
     * Resets job back to pending state for automatic retry.
     *
     * @param string|null $retryReason Reason for retry.
     * @return void
     */
    public function resetForRetry(?string $retryReason = null): void
    {
        $this->status = self::STATUS_PENDING;
        $this->startedAt = null;
        $this->heartbeatAt = null;
        if ($retryReason !== null) {
            $this->errorMessage = $retryReason;
        }
    }
}
