<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Sync\Application\Service\SyncChangeJournalService;
use App\Core\Sync\Application\Service\SyncHandlerRegistry;
use App\Core\Sync\Application\Service\SyncOrchestratorServiceInterface;
use App\Core\Sync\Application\Service\SyncQueueProcessor;
use App\Core\Sync\Domain\Repository\SyncProfileRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncQueueRepositoryInterface;

/**
 * Background Cron Task for REST API Synchronization Queue & Profile Worker.
 *
 * Delegates batch claiming, SQLSTATE 40001 retry, per-job error isolation, and exponential backoff
 * directly to `SyncQueueProcessor`.
 *
 * @package App\Core\Sync\Application\Task
 */
final readonly class SyncQueueWorkerTask implements CronTaskInterface
{
    public function __construct(
        private ?SyncProfileRepositoryInterface $profileRepo = null,
        private ?SyncQueueRepositoryInterface $queueRepo = null,
        private ?SyncOrchestratorServiceInterface $orchestrator = null,
        private ?SyncChangeJournalService $changeJournal = null,
        private ?SyncHandlerRegistry $handlerRegistry = null,
    ) {
    }

    /**
     * Executes the sync worker and returns execution summary string.
     */
    public function run(): string
    {
        $startTime = microtime(true);
        $activeProfiles = $this->profileRepo !== null ? $this->profileRepo->findAllActive() : [];
        $profileCount = count($activeProfiles);

        $summary = $this->processPendingQueueJobs();
        $durationMs = (int) round((microtime(true) - $startTime) * 1000);

        return sprintf(
            'SyncQueueWorker finished in %d ms. Active profiles: %d. Jobs processed: %d, failed: %d.',
            $durationMs,
            $profileCount,
            $summary['success'],
            $summary['failed']
        );
    }

    /**
     * @return array{processed: int, success: int, failed: int}
     */
    private function processPendingQueueJobs(): array
    {
        $dispatcher = $this->handlerRegistry ?? $this->orchestrator;
        if ($this->queueRepo === null || $dispatcher === null) {
            return ['processed' => 0, 'success' => 0, 'failed' => 0];
        }

        $processor = new SyncQueueProcessor(
            $this->queueRepo,
            $dispatcher,
            $this->changeJournal,
            $this->handlerRegistry
        );

        return $processor->processBatch(25);
    }
}
