<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Repository\SyncChangeJournalRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncQueueRepositoryInterface;
use App\Core\Sync\Infrastructure\Repository\SqlSyncChangeJournalRepository;
use PDO;

/**
 * Transactional Outbox Change Journal & rsync-Style SHA-256 Delta Engine.
 *
 * Separates change event recording (with SHA-256 checksum deduplication and watermark filtering)
 * from transactional worker consumption (`BEGIN ... COMMIT / ROLLBACK`), and provides live
 * telemetry for the Workflow & Sync Profile Monitor tab.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class SyncChangeJournalService
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    /** @var list<string> Volatile metadata columns excluded from rsync SHA-256 payload checksum */
    private const array IGNORED_HASH_COLUMNS = [
        'updated_at',
        'created_at',
        'last_synced_at',
        '_sync_origin',
    ];

    private SyncChangeJournalRepositoryInterface $journalRepo;

    public function __construct(
        SyncChangeJournalRepositoryInterface|PDO $pdo,
        private SyncQueueRepositoryInterface $queueRepo,
        private ?SyncIdentityMapRepositoryInterface $identityMapRepo = null,
    ) {
        $this->journalRepo = $pdo instanceof PDO
            ? new SqlSyncChangeJournalRepository($pdo)
            : $pdo;
    }

    /** @param array<string, mixed> $payload */
    public function computePayloadHash(array $payload): string
    {
        $normalized = [];
        foreach ($payload as $key => $val) {
            if (in_array((string) $key, self::IGNORED_HASH_COLUMNS, true)) {
                continue;
            }
            $normalized[(string) $key] = is_scalar($val) || $val === null
                ? (string) $val
                : json_encode($val);
        }
        ksort($normalized);

        return hash('sha256', (string) json_encode($normalized, JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param array<string, mixed>      $current
     * @param array<string, mixed>|null $previous
     * @return list<string>
     */
    public function computeChangedFields(array $current, ?array $previous = null): array
    {
        if ($previous === null || $previous === []) {
            $keys = array_map('strval', array_keys($current));

            return array_values(array_filter(
                $keys,
                static fn(string $k): bool => !in_array($k, self::IGNORED_HASH_COLUMNS, true)
            ));
        }

        $changed = [];
        foreach ($current as $key => $val) {
            if (!in_array((string) $key, self::IGNORED_HASH_COLUMNS, true)) {
                $prevStr = $this->stringifyFieldValue($previous[$key] ?? null);
                $currStr = $this->stringifyFieldValue($val);
                if ($prevStr !== $currStr) {
                    $changed[] = (string) $key;
                }
            }
        }

        return $changed;
    }

    /** @param array<string, mixed> $record */
    public function isEligibleByWatermark(
        array $record,
        string $watermarkMode,
        string $watermarkValue = '',
        ?string $activatedAt = null
    ): bool {
        return match ($watermarkMode) {
            'all_historical' => true,
            'from_record_id' => ((int) ($record['id'] ?? 0)) >= max(1, (int) $watermarkValue),
            'from_date'      => $this->isRecordNewerThanDate($record, $watermarkValue),
            default          => $activatedAt === null || $this->isRecordNewerThanDate($record, $activatedAt),
        };
    }

    /**
     * @param array<string, mixed>      $event
     * @param array<string, mixed>      $currentPayload
     * @param array<string, mixed>|null $previousSnapshot
     * @return array{status: string, queue_id: int, payload_hash: string, changed_fields: list<string>}
     */
    public function recordChangeEvent(
        array $event,
        array $currentPayload,
        ?array $previousSnapshot = null
    ): array {
        $sourceTier = (string) ($event['source_tier'] ?? 'workspace');
        $targetTier = (string) ($event['target_tier'] ?? 'cms');
        $moduleName = (string) ($event['module_name'] ?? 'tickets');
        $sourceRecordId = (int) ($event['source_record_id'] ?? ($currentPayload['id'] ?? 0));
        $profileId = isset($event['profile_id']) ? (int) $event['profile_id'] : null;
        $operation = (string) ($event['operation'] ?? 'update');

        $payloadHash = $this->computePayloadHash($currentPayload);
        $changedFields = $this->computeChangedFields($currentPayload, $previousSnapshot);

        if ($operation !== 'delete' && $this->identityMapRepo !== null) {
            $existingMap = $this->identityMapRepo->findMapping(
                $sourceTier,
                $moduleName,
                $sourceRecordId,
                $targetTier,
                $moduleName
            );
            if (is_array($existingMap) && ($existingMap['source_version_hash'] ?? '') === $payloadHash) {
                return [
                    'status'         => 'unchanged_skipped',
                    'queue_id'       => 0,
                    'payload_hash'   => $payloadHash,
                    'changed_fields' => [],
                ];
            }
        }

        $fieldsJson = (string) json_encode($changedFields);
        $existingQueueId = $this->journalRepo->findPendingQueueId($sourceTier, $moduleName, $sourceRecordId);
        if ($existingQueueId !== null) {
            $this->journalRepo->coalescePendingEntry($existingQueueId, $payloadHash, $fieldsJson, $operation);

            return [
                'status'         => 'coalesced',
                'queue_id'       => $existingQueueId,
                'payload_hash'   => $payloadHash,
                'changed_fields' => $changedFields,
            ];
        }

        $queueId = $this->queueRepo->enqueue([
            'profile_id'       => $profileId,
            'trace_id'         => $event['trace_id'] ?? bin2hex(random_bytes(16)),
            'source_tier'      => $sourceTier,
            'target_tier'      => $targetTier,
            'module_name'      => $moduleName,
            'source_record_id' => $sourceRecordId,
            'operation'        => $operation,
        ]);

        if ($queueId > 0) {
            $this->journalRepo->attachPayloadMetadata($queueId, $payloadHash, $fieldsJson);
        }

        return [
            'status'         => 'enqueued',
            'queue_id'       => $queueId,
            'payload_hash'   => $payloadHash,
            'changed_fields' => $changedFields,
        ];
    }

    /**
     * Atomically claims a batch of pending outbox jobs using a worker lock token.
     *
     * @return list<array<string, mixed>>
     */
    public function claimPendingBatch(int $limit = 25, ?string $workerToken = null): array
    {
        $token = $workerToken ?? ('wrk_' . bin2hex(random_bytes(8)));
        $now = date(self::DATETIME_FORMAT);
        $batch = $this->queueRepo->fetchPendingBatch($limit);

        $claimed = [];
        foreach ($batch as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0 && $this->journalRepo->claimJobForWorker($id, $token, $now)) {
                $row['status'] = 'processing';
                $row['worker_lock_token'] = $token;
                $claimed[] = $row;
            }
        }

        return $claimed;
    }

    /**
     * Releases stale `processing` worker leases older than `$staleSeconds` (default 5 minutes) back to `pending`.
     */
    public function reclaimStaleLocks(int $staleSeconds = 300): int
    {
        $ttl = max(30, $staleSeconds);
        $cutoff = date(self::DATETIME_FORMAT, time() - $ttl);

        return $this->journalRepo->reclaimStaleLocks($cutoff);
    }

    /**
     * Renews the lease timestamp on a claimed job before execution; returns false if lease was lost/stolen.
     */
    public function renewJobLease(int $queueId, string $workerToken): bool
    {
        if ($queueId <= 0 || $workerToken === '') {
            return false;
        }

        return $this->journalRepo->renewJobLease($queueId, $workerToken, date(self::DATETIME_FORMAT));
    }

    /**
     * Completes an outbox job and updates `p_core_sync_identity_map` atomically inside a DB transaction.
     *
     * @param array<string, mixed> $job
     */
    public function completeJobInTransaction(
        array $job,
        ?int $targetRecordId,
        ?string $payloadHash = null
    ): bool {
        $queueId = (int) ($job['id'] ?? 0);
        $workerToken = isset($job['worker_lock_token']) && is_string($job['worker_lock_token'])
            ? $job['worker_lock_token']
            : null;
        $now = date(self::DATETIME_FORMAT);

        return $this->journalRepo->completeJobAtomically(
            $queueId,
            $targetRecordId,
            $now,
            function () use ($job, $targetRecordId, $payloadHash): void {
                if ($targetRecordId === null || $targetRecordId <= 0 || $this->identityMapRepo === null) {
                    return;
                }
                $hash = $payloadHash ?? (string) ($job['payload_hash'] ?? '');
                $this->identityMapRepo->recordMapping(new SyncIdentityMapPayloadDto(
                    sourceTier: (string) ($job['source_tier'] ?? 'workspace'),
                    sourceModule: (string) ($job['module_name'] ?? 'tickets'),
                    sourceRecordId: (int) ($job['source_record_id'] ?? 0),
                    targetTier: (string) ($job['target_tier'] ?? 'cms'),
                    targetModule: (string) ($job['module_name'] ?? 'tickets'),
                    targetRecordId: $targetRecordId,
                    profileId: isset($job['profile_id']) ? (int) $job['profile_id'] : null,
                    sourceVersionHash: $hash !== '' ? $hash : null,
                    targetVersionHash: $hash !== '' ? $hash : null,
                ));
            },
            $workerToken
        );
    }

    /**
     * Returns live Outbox & Identity Map telemetry for the Monitor tab.
     *
     * @return array<string, mixed>
     */
    public function getOutboxMonitorSummary(?int $profileId = null): array
    {
        $telemetry = $this->journalRepo->fetchOutboxMonitorTelemetry();

        return [
            'profile_id'   => $profileId,
            'counts'       => $telemetry['counts'],
            'recent_queue' => $telemetry['recent_queue'],
        ];
    }

    /**
     * @param array<string, mixed> $record
     */
    private function isRecordNewerThanDate(array $record, string $dateThreshold): bool
    {
        $thresholdTs = trim($dateThreshold) !== '' ? strtotime($dateThreshold) : false;
        if ($thresholdTs === false) {
            return true;
        }

        $recordDate = (string) ($record['updated_at'] ?? $record['created_at'] ?? '');
        $recordTs = $recordDate !== '' ? strtotime($recordDate) : false;

        return $recordTs === false || $recordTs >= $thresholdTs;
    }

    private function stringifyFieldValue(mixed $value): string
    {
        return is_scalar($value) || $value === null ? (string) $value : (string) json_encode($value);
    }
}
