<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Concurrency\Application\Service\DistributedLockService;
use App\Modules\Panel\Automation\Queue\Application\Handler\JobHandlerInterface;
use App\Modules\Panel\Automation\Queue\Domain\Event\QueueJobFinishedEvent;
use App\Modules\Panel\Automation\Queue\Domain\Model\QueueJob;
use App\Modules\Panel\Automation\Queue\Domain\Model\QueueJobExecutionResult;
use App\Modules\Panel\Automation\Queue\Domain\Repository\QueueRepositoryInterface;
use App\Modules\Panel\Automation\Queue\Infrastructure\Repository\SqlQueueRepository;
use DateTimeImmutable;
use Error;
use Exception;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Queue Application Manager Service.
 *
 * Orchestrates background job registration, handler discovery, Yii3 `DistributedLockService`
 * (`yiisoft/mutex`) per-job execution locks, PSR-14 (`yiisoft/event-dispatcher`) lifecycle events,
 * and automatic zombie recovery with heartbeat timeout detection.
 */
final class QueueManager
{
    /**
     * @var array<string, JobHandlerInterface> Registered job handlers keyed by job type.
     */
    private array $handlers = [];

    /**
     * @param QueueRepositoryInterface $queueRepository Queue persistence repository.
     * @param array<int, JobHandlerInterface> $handlers Initial handlers list.
     * @param UserTaskNotificationBridgeService|null $notificationBridge Direct user notification bridge.
     * @param DistributedLockService|null $lockService Optional Yii3 Mutex lock service for per-job safety.
     * @param EventDispatcherInterface|null $eventDispatcher Optional Yii3 PSR-14 lifecycle event dispatcher.
     */
    public function __construct(
        private readonly QueueRepositoryInterface $queueRepository,
        array $handlers = [],
        private readonly ?UserTaskNotificationBridgeService $notificationBridge = null,
        private readonly ?DistributedLockService $lockService = null,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
    ) {
        foreach ($handlers as $handler) {
            $this->registerHandler($handler);
        }
    }

    public function registerHandler(JobHandlerInterface $handler): void
    {
        $this->handlers[$handler->supports()] = $handler;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function enqueue(
        string $jobType,
        string $label,
        array $payload,
        int $createdBy = 1,
        int $owner = 1,
    ): int {
        return $this->queueRepository->enqueue($jobType, $label, $payload, $createdBy, $owner);
    }

    public function processNext(DateTimeImmutable $now): bool
    {
        $job = $this->queueRepository->fetchNextPending($now);
        if ($job === null) {
            return false;
        }

        if ($this->lockService !== null) {
            $lockKey = sprintf('queue:job:%d', $job->getId());
            $this->lockService->tryExecute(
                $lockKey,
                fn(): bool => $this->executeJobWithSafety($job, $now),
                0,
                false
            );
        } else {
            $this->executeJobWithSafety($job, $now);
        }

        return true;
    }

    private function executeJobWithSafety(QueueJob $job, DateTimeImmutable $now): bool
    {
        $jobId = $job->getId();
        $jobType = $job->getJobType();
        $attempt = $job->getAttempts() > 0 ? $job->getAttempts() : null;

        if (!isset($this->handlers[$jobType])) {
            $errMsg = "No registered handler found for job type '{$jobType}'.";
            $this->queueRepository->markFailed($jobId, $errMsg, $now, $attempt);
            $this->publishJobOutcome($job, false, $errMsg, null, $now);

            return false;
        }

        $handler = $this->handlers[$jobType];
        $hadOuterTransaction = $this->queueRepository instanceof SqlQueueRepository
            && $this->queueRepository->isInTransaction();

        try {
            $outcome = $handler->handle($job, $this->queueRepository);
            $this->abortLeakedWorkerTransaction($hadOuterTransaction);
            $outputLog = $outcome instanceof QueueJobExecutionResult ? $outcome->outputLog : $outcome;
            $resultUrl = $outcome instanceof QueueJobExecutionResult ? $outcome->resultUrl : $job->resultUrl;
            $completionNow = new DateTimeImmutable();
            $this->queueRepository->markCompleted($jobId, $completionNow, $outputLog, $attempt, $resultUrl);
            $this->publishJobOutcome($job, true, $outputLog, $resultUrl, $completionNow);

            return true;
        } catch (Exception|Error $e) {
            $this->abortLeakedWorkerTransaction($hadOuterTransaction);
            $failureNow = new DateTimeImmutable();
            $this->queueRepository->markFailed($jobId, $e->getMessage(), $failureNow, $attempt);
            $this->publishJobOutcome($job, false, $e->getMessage(), null, $failureNow);

            return false;
        }
    }

    private function publishJobOutcome(
        QueueJob $job,
        bool $succeeded,
        string $detail,
        ?string $resultUrl,
        DateTimeImmutable $finishedAt,
    ): void {
        $event = new QueueJobFinishedEvent($job, $succeeded, $detail, $resultUrl, $finishedAt);
        $this->eventDispatcher?->dispatch($event);
        $this->notificationBridge?->notifyJobFinished($event);
    }

    private function abortLeakedWorkerTransaction(bool $hadOuterTransaction = false): void
    {
        if (!$hadOuterTransaction && $this->queueRepository instanceof SqlQueueRepository) {
            $this->queueRepository->rollbackDanglingTransaction();
        }
    }

    public function recoverZombies(int $staleSeconds = 300, ?DateTimeImmutable $now = null): int
    {
        $currentNow = $now ?? new DateTimeImmutable();

        return $this->queueRepository->recoverStaleJobs($staleSeconds, $currentNow);
    }
}
