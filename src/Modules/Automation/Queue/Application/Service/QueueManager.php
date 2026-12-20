<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Automation\Queue\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Automation\Queue\Application\Handler\JobHandlerInterface;
use App\Modules\Automation\Queue\Domain\Model\QueueJob;
use App\Modules\Automation\Queue\Domain\Repository\QueueRepositoryInterface;
use App\Modules\Automation\Queue\Infrastructure\Repository\SqlQueueRepository;
use DateTimeImmutable;
use Error;
use Exception;

/**
 * Queue Application Manager Service.
 *
 * Orchestrates background job registration, handler discovery, safe execution,
 * and automatic zombie recovery with heartbeat timeout detection.
 *
 * @package App\Modules\Automation\Queue\Application\Service
 */
final class QueueManager
{
    /**
     * @var array<string, JobHandlerInterface> Registered job handlers keyed by job type.
     */
    private array $handlers = [];

    /**
     * QueueManager constructor.
     *
     * @param QueueRepositoryInterface $queueRepository Queue persistence repository.
     * @param array<int, JobHandlerInterface> $handlers Initial handlers list.
     */
    public function __construct(
        private readonly QueueRepositoryInterface $queueRepository,
        array $handlers = []
    ) {
        foreach ($handlers as $handler) {
            $this->registerHandler($handler);
        }
    }

    /**
     * Registers a specialized job handler.
     *
     * @param JobHandlerInterface $handler Handler instance.
     * @return void
     */
    public function registerHandler(JobHandlerInterface $handler): void
    {
        $this->handlers[$handler->supports()] = $handler;
    }

    /**
     * Enqueues a new background task.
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
    ): int {
        return $this->queueRepository->enqueue($jobType, $label, $payload, $createdBy, $owner);
    }

    /**
     * Fetches and processes the next pending queue job.
     *
     * @param DateTimeImmutable $now Current execution timestamp.
     * @return bool True if a job was found and processed, false if queue is idle.
     */
    public function processNext(DateTimeImmutable $now): bool
    {
        $job = $this->queueRepository->fetchNextPending($now);
        if ($job === null) {
            return false;
        }

        $this->executeJobWithSafety($job, $now);

        return true;
    }

    /**
     * Executes single job with strict exception safety and state transitions.
     *
     * @param QueueJob $job Job to execute.
     * @param DateTimeImmutable $now Execution start timestamp.
     * @return void
     */
    private function executeJobWithSafety(QueueJob $job, DateTimeImmutable $now): void
    {
        $jobId = $job->getId();
        $jobType = $job->getJobType();
        $attempt = $job->getAttempts() > 0 ? $job->getAttempts() : null;

        if (!isset($this->handlers[$jobType])) {
            $this->queueRepository->markFailed(
                $jobId,
                "No registered handler found for job type '{$jobType}'.",
                $now,
                $attempt
            );
            return;
        }

        $handler = $this->handlers[$jobType];

        try {
            $outputLog = $handler->handle($job, $this->queueRepository);
            $this->abortLeakedWorkerTransaction();
            $completionNow = new DateTimeImmutable();
            $this->queueRepository->markCompleted($jobId, $completionNow, $outputLog, $attempt);
        } catch (Exception|Error $e) {
            $this->abortLeakedWorkerTransaction();
            $failureNow = new DateTimeImmutable();
            $this->queueRepository->markFailed($jobId, $e->getMessage(), $failureNow, $attempt);
        }
    }

    private function abortLeakedWorkerTransaction(): void
    {
        if ($this->queueRepository instanceof SqlQueueRepository) {
            $this->queueRepository->rollbackDanglingTransaction();
        }
    }

    /**
     * Recovers dead/stale zombie jobs with expired heartbeat.
     *
     * @param int $staleSeconds Stale threshold in seconds (default 300 = 5 min).
     * @param DateTimeImmutable|null $now Optional timestamp.
     * @return int Count of recovered/failed jobs.
     */
    public function recoverZombies(int $staleSeconds = 300, ?DateTimeImmutable $now = null): int
    {
        $currentNow = $now ?? new DateTimeImmutable();
        return $this->queueRepository->recoverStaleJobs($staleSeconds, $currentNow);
    }
}
