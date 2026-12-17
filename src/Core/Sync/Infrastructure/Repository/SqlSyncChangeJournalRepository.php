<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Repository\SyncChangeJournalRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * SQL implementation of Transactional Outbox Change Journal state transitions and telemetry.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlSyncChangeJournalRepository implements SyncChangeJournalRepositoryInterface
{
    public function __construct(
        private PDO $pdo
    ) {
    }

    /** {@inheritdoc} */
    public function findPendingQueueId(string $sourceTier, string $moduleName, int $sourceRecordId): ?int
    {
        $panelPrefix = AppTier::panel()->prefix();
        if ($sourceRecordId <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$panelPrefix}core_sync_queue_records`
             WHERE `source_tier` = :st AND `module_name` = :mod AND `source_record_id` = :srid
               AND `status` = :status
             ORDER BY `id` DESC LIMIT 1"
        );
        $stmt->execute([
            ':st'     => $sourceTier,
            ':mod'    => $moduleName,
            ':srid'   => $sourceRecordId,
            ':status' => 'pending',
        ]);
        $val = $stmt->fetchColumn();

        return $val !== false && is_numeric($val) ? (int) $val : null;
    }

    /** {@inheritdoc} */
    public function coalescePendingEntry(
        int $queueId,
        string $payloadHash,
        string $changedFieldsJson,
        string $operation
    ): void {
        $panelPrefix = AppTier::panel()->prefix();
        $stmt = $this->pdo->prepare(
            "UPDATE `{$panelPrefix}core_sync_queue_records`
             SET `payload_hash` = :hash,
                 `changed_fields_json` = :fields,
                 `operation` = :op
             WHERE `id` = :id"
        );
        $stmt->execute([
            ':hash'   => $payloadHash,
            ':fields' => $changedFieldsJson,
            ':op'     => $operation,
            ':id'     => $queueId,
        ]);
    }

    /** {@inheritdoc} */
    public function attachPayloadMetadata(int $queueId, string $payloadHash, string $changedFieldsJson): void
    {
        $panelPrefix = AppTier::panel()->prefix();
        $stmt = $this->pdo->prepare(
            "UPDATE `{$panelPrefix}core_sync_queue_records`
             SET `payload_hash` = :hash,
                 `changed_fields_json` = :fields
             WHERE `id` = :id"
        );
        $stmt->execute([
            ':hash'   => $payloadHash,
            ':fields' => $changedFieldsJson,
            ':id'     => $queueId,
        ]);
    }

    /** {@inheritdoc} */
    public function claimJobForWorker(int $queueId, string $workerToken, string $lockedAt): bool
    {
        $panelPrefix = AppTier::panel()->prefix();
        $stmt = $this->pdo->prepare(
            "UPDATE `{$panelPrefix}core_sync_queue_records`
             SET `status` = :processing,
                 `worker_lock_token` = :token,
                 `locked_at` = :now
             WHERE `id` = :id AND `status` = :pending"
        );
        $stmt->execute([
            ':processing' => 'processing',
            ':token'      => $workerToken,
            ':now'        => $lockedAt,
            ':id'         => $queueId,
            ':pending'    => 'pending',
        ]);

        return $stmt->rowCount() > 0;
    }

    /** {@inheritdoc} */
    public function reclaimStaleLocks(string $cutoffDatetime): int
    {
        $panelPrefix = AppTier::panel()->prefix();
        $stmt = $this->pdo->prepare(
            "UPDATE `{$panelPrefix}core_sync_queue_records`
             SET `status` = :pending,
                 `worker_lock_token` = NULL,
                 `locked_at` = NULL,
                 `error_message` = :reason
             WHERE `status` = :processing
               AND (
                   (`locked_at` IS NOT NULL AND `locked_at` < :cutoff)
                   OR (`locked_at` IS NULL AND `scheduled_at` < :cutoffLegacy)
               )"
        );
        $stmt->execute([
            ':pending'      => 'pending',
            ':reason'       => 'Reclaimed stale worker lock after lease expiration',
            ':processing'   => 'processing',
            ':cutoff'       => $cutoffDatetime,
            ':cutoffLegacy' => $cutoffDatetime,
        ]);

        return $stmt->rowCount();
    }

    /** {@inheritdoc} */
    public function renewJobLease(int $queueId, string $workerToken, string $lockedAt): bool
    {
        if ($queueId <= 0 || $workerToken === '') {
            return false;
        }
        $panelPrefix = AppTier::panel()->prefix();
        $stmt = $this->pdo->prepare(
            "UPDATE `{$panelPrefix}core_sync_queue_records`
             SET `locked_at` = :now
             WHERE `id` = :id
               AND `status` = :processing
               AND `worker_lock_token` = :token"
        );
        $stmt->execute([
            ':now'        => $lockedAt,
            ':id'         => $queueId,
            ':processing' => 'processing',
            ':token'      => $workerToken,
        ]);

        return $stmt->rowCount() === 1;
    }

    /** {@inheritdoc} */
    public function completeJobAtomically(
        int $queueId,
        ?int $targetRecordId,
        string $processedAt,
        ?callable $inTransactionCallback = null,
        ?string $workerToken = null,
    ): bool {
        $panelPrefix = AppTier::panel()->prefix();
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $hasToken = $workerToken !== null && $workerToken !== '';
            $fenceSql = $hasToken
                ? ' AND `status` = :processing AND `worker_lock_token` = :token'
                : '';
            $stmt = $this->pdo->prepare(
                "UPDATE `{$panelPrefix}core_sync_queue_records`
                 SET `status` = :completed,
                     `target_record_id` = :trid,
                     `processed_at` = :now,
                     `worker_lock_token` = NULL,
                     `locked_at` = NULL
                 WHERE `id` = :id{$fenceSql}"
            );
            $params = [
                ':completed' => 'completed',
                ':trid'      => $targetRecordId,
                ':now'       => $processedAt,
                ':id'        => $queueId,
            ];
            if ($hasToken) {
                $params[':processing'] = 'processing';
                $params[':token'] = $workerToken;
            }
            $stmt->execute($params);
            $updated = $stmt->rowCount() === 1;

            if ($updated && $inTransactionCallback !== null) {
                $inTransactionCallback();
            }

            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $updated;
        } catch (Exception $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** {@inheritdoc} */
    public function fetchOutboxMonitorTelemetry(): array
    {
        $counts = [
            'pending'           => 0,
            'processing'        => 0,
            'completed'         => 0,
            'failed'            => 0,
            'synced_identities' => 0,
        ];
        $recentQueue = [];

        try {
            $queueTable = SyncTierTableResolver::resolveAccessibleTable($this->pdo, 'core_sync_queue_records');
            if ($queueTable !== null) {
                $stmt = $this->pdo->query(
                    "SELECT `status`, COUNT(*) AS `cnt` FROM `{$queueTable}` GROUP BY `status`"
                );
                $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
                foreach ($rows as $row) {
                    $st = (string) ($row['status'] ?? '');
                    if (isset($counts[$st])) {
                        $counts[$st] = (int) $row['cnt'];
                    }
                }

                $qStmt = $this->pdo->prepare(
                    'SELECT `id`, `profile_id`, `trace_id`, `source_tier`, `target_tier`, `module_name`,
                            `source_record_id`, `target_record_id`, `operation`, `status`, `payload_hash`,
                            `changed_fields_json`, `worker_lock_token`, `retry_count`, `error_message`,
                            `scheduled_at`, `processed_at`, `created_at` '
                    . "FROM `{$queueTable}` ORDER BY `id` DESC LIMIT 20"
                );
                $qStmt->execute();
                /** @var list<array<string, mixed>> $fetched */
                $fetched = $qStmt->fetchAll(PDO::FETCH_ASSOC);
                $recentQueue = $fetched;
            }

            $mapTable = SyncTierTableResolver::resolveAccessibleTable($this->pdo, 'core_sync_identity_map');
            if ($mapTable !== null) {
                $mapStmt = $this->pdo->query("SELECT COUNT(*) FROM `{$mapTable}`");
                $counts['synced_identities'] = $mapStmt !== false ? (int) $mapStmt->fetchColumn() : 0;
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return [
            'counts'       => $counts,
            'recent_queue' => $recentQueue,
        ];
    }
}
