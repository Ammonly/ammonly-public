<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Repository\SyncQueueRepositoryInterface;
use App\Core\Sync\Infrastructure\Repository\SqlSyncQueueRepository;
use Exception;
use Yiisoft\Db\Exception\SerializationFailureException;

/**
 * Synchronization Queue Processor.
 *
 * Consumes pending deferred sync jobs with atomic claiming, immediate SQLSTATE 40001
 * serialization retry, per-job exception isolation, and exponential backoff scheduling.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class SyncQueueProcessor
{
    private const int SERIALIZATION_CONFLICT_DELAY_SECONDS = 5;
    private const int DEFAULT_LEASE_TIMEOUT_SECONDS = 300;

    public function __construct(
        private SyncQueueRepositoryInterface $queueRepo,
        private SyncOrchestratorServiceInterface $orchestrator,
        private ?SyncChangeJournalService $changeJournal = null,
        private ?SyncHandlerRegistry $handlerRegistry = null,
    ) {
    }

    /**
     * Processes pending sync queue batch with stale-lease recovery and atomic worker claiming.
     *
     * @param int $batchSize
     * @return array{processed: int, success: int, failed: int}
     */
    public function processBatch(int $batchSize = 50): array
    {
        $alreadyClaimed = false;
        if ($this->changeJournal !== null) {
            $this->changeJournal->reclaimStaleLocks(self::DEFAULT_LEASE_TIMEOUT_SECONDS);
            $batch = $this->changeJournal->claimPendingBatch($batchSize);
            $alreadyClaimed = true;
        } elseif ($this->queueRepo instanceof SqlSyncQueueRepository) {
            $batch = $this->queueRepo->claimPendingBatch($batchSize);
            $alreadyClaimed = true;
        } else {
            $batch = $this->queueRepo->fetchPendingBatch($batchSize);
        }

        $summary = ['processed' => 0, 'success' => 0, 'failed' => 0];
        foreach ($batch as $task) {
            $queueId = (int) ($task['id'] ?? 0);
            if ($queueId <= 0) {
                continue;
            }

            $summary['processed']++;
            if (!$alreadyClaimed) {
                $this->queueRepo->markProcessing($queueId);
            }

            $result = $this->executeJobSafely($task);
            $status = $result['status'] ?? 'failed';
            if ($status === 'success' || $status === 'skipped') {
                $this->markTaskCompleted($task, $result);
                $summary['success']++;
                continue;
            }

            $retryCount = (int) ($task['retry_count'] ?? 0);
            $delay = !empty($result['fast_retry'])
                ? self::SERIALIZATION_CONFLICT_DELAY_SECONDS
                : min(3600, 60 * (2 ** $retryCount));
            $errorMsg = (string) ($result['error'] ?? 'Sync execution failed');
            $this->queueRepo->markFailed($queueId, $errorMsg, $delay);
            $summary['failed']++;
        }

        return $summary;
    }

    /**
     * @param array<string, mixed> $task
     * @param array<string, mixed> $result
     */
    private function markTaskCompleted(array $task, array $result): void
    {
        $queueId = (int) ($task['id'] ?? 0);
        if ($this->changeJournal !== null) {
            $targetId = isset($result['target_record_id']) && is_numeric($result['target_record_id'])
                ? (int) $result['target_record_id']
                : null;
            $payloadHash = isset($task['payload_hash']) && is_string($task['payload_hash'])
                ? $task['payload_hash']
                : null;
            $this->changeJournal->completeJobInTransaction($task, $targetId, $payloadHash);

            return;
        }

        $this->queueRepo->markCompleted($queueId);
    }

    /**
     * Executes orchestrator/registry sync with immediate retry on SQLSTATE 40001 and per-job Throwable isolation.
     *
     * @param array<string, mixed> $task
     * @return array<string, mixed>
     */
    private function executeJobSafely(array $task): array
    {
        $sourceTier = (string) ($task['source_tier'] ?? 'crm');
        $moduleName = (string) ($task['module_name'] ?? '');
        $sourceRecordId = (int) ($task['source_record_id'] ?? 0);
        $profileId = isset($task['profile_id']) ? (int) $task['profile_id'] : null;
        $operation = (string) ($task['operation'] ?? 'update');
        $dispatcher = $this->handlerRegistry ?? $this->orchestrator;

        try {
            return $dispatcher->syncRecord($sourceTier, $moduleName, $sourceRecordId, $profileId, $operation);
        } catch (SerializationFailureException) {
            return $this->retryAfterSerializationConflict(
                $dispatcher,
                $sourceTier,
                $moduleName,
                $sourceRecordId,
                $profileId,
                $operation
            );
        } catch (Exception $e) {
            return [
                'status' => 'failed',
                'error'  => $e->getMessage() !== '' ? $e->getMessage() : $e::class,
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function retryAfterSerializationConflict(
        SyncOrchestratorServiceInterface $dispatcher,
        string $sourceTier,
        string $moduleName,
        int $sourceRecordId,
        ?int $profileId,
        string $operation,
    ): array {
        try {
            return $dispatcher->syncRecord($sourceTier, $moduleName, $sourceRecordId, $profileId, $operation);
        } catch (SerializationFailureException $retryException) {
            return [
                'status'     => 'failed',
                'error'      => 'SQLSTATE 40001 serialization conflict: ' . $retryException->getMessage(),
                'fast_retry' => true,
            ];
        } catch (Exception $e) {
            return [
                'status' => 'failed',
                'error'  => $e->getMessage() !== '' ? $e->getMessage() : $e::class,
            ];
        }
    }
}
