<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Domain\Repository\SyncQueueRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * SQL Implementation of SyncQueueRepositoryInterface.
 *
 * Uses ANSI_QUOTES-safe single-quoted SQL string literals, atomic claiming, and lock clearing.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlSyncQueueRepository implements SyncQueueRepositoryInterface
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';
    private const string SELECT_COLUMNS = '`id`, `profile_id`, `trace_id`, `source_tier`, `target_tier`, '
        . '`module_name`, `source_record_id`, `operation`, `status`, `retry_count`, `max_retries`, '
        . '`error_message`, `scheduled_at`, `created_at`, `processed_at`';

    public function __construct(
        private PDO $pdo
    ) {
    }

    private static function table(): string
    {
        return AppTier::panel()->coreTable('sync_queue_records');
    }

    private static function updateTable(): string
    {
        return 'UPDATE `' . self::table() . '`';
    }

    public function enqueue(array $item): int
    {
        $sql = 'INSERT INTO `' . self::table() . '`
            (`profile_id`, `trace_id`, `source_tier`, `target_tier`, `module_name`,
             `source_record_id`, `operation`, `status`, `retry_count`, `max_retries`,
             `error_message`, `scheduled_at`, `created_at`)
            VALUES
            (:pid, :tid, :st, :tt, :mod, :srid, :op, :status, :rc, :mr, :err, :sched, :created)';

        $now = date(self::DATETIME_FORMAT);
        $sched = isset($item['scheduled_at']) ? (string) $item['scheduled_at'] : $now;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':pid'     => $item['profile_id'] ?? null,
            ':tid'     => $item['trace_id'] ?? bin2hex(random_bytes(16)),
            ':st'      => $item['source_tier'] ?? 'crm',
            ':tt'      => $item['target_tier'] ?? 'helpdesk',
            ':mod'     => $item['module_name'] ?? 'tickets',
            ':srid'    => (int) ($item['source_record_id'] ?? 0),
            ':op'      => $item['operation'] ?? 'update',
            ':status'  => 'pending',
            ':rc'      => (int) ($item['retry_count'] ?? 0),
            ':mr'      => (int) ($item['max_retries'] ?? 5),
            ':err'     => $item['error_message'] ?? null,
            ':sched'   => $sched,
            ':created' => $now,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function fetchPendingBatch(int $limit = 50): array
    {
        $safeLimit = max(1, min(500, $limit));
        $now = date(self::DATETIME_FORMAT);
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::SELECT_COLUMNS . ' FROM `' . self::table() . "`
             WHERE `status` = 'pending' AND `scheduled_at` <= :now
             ORDER BY `id` ASC LIMIT {$safeLimit}"
        );
        $stmt->execute([':now' => $now]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Atomically claims up to `$limit` pending queue items and transitions them to `'processing'`.
     *
     * @return list<array<string, mixed>>
     */
    public function claimPendingBatch(int $limit = 50): array
    {
        $safeLimit = max(1, min(500, $limit));
        $now = date(self::DATETIME_FORMAT);
        $isMysql = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql';
        $lockSuffix = $isMysql ? ' FOR UPDATE SKIP LOCKED' : '';

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $stmt = $this->pdo->prepare(
                'SELECT ' . self::SELECT_COLUMNS . ' FROM `' . self::table() . "`
                 WHERE `status` = 'pending' AND `scheduled_at` <= :now
                 ORDER BY `id` ASC LIMIT {$safeLimit}{$lockSuffix}"
            );
            $stmt->execute([':now' => $now]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            $claimStmt = $this->pdo->prepare(
                self::updateTable() . "
                 SET `status` = 'processing'
                 WHERE `id` = :id AND `status` = 'pending'"
            );
            $claimed = [];
            foreach ($rows as $row) {
                $id = (int) ($row['id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                $claimStmt->execute([':id' => $id]);
                if ($claimStmt->rowCount() === 1) {
                    $row['status'] = 'processing';
                    $claimed[] = $row;
                }
            }

            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $claimed;
        } catch (Exception $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    public function markProcessing(int $queueId): void
    {
        $stmt = $this->pdo->prepare(self::updateTable() . " SET `status` = 'processing' WHERE `id` = :id");
        $stmt->execute([':id' => $queueId]);
    }

    public function markCompleted(int $queueId): void
    {
        $now = date(self::DATETIME_FORMAT);
        $lockReset = $this->buildLockResetClause();
        $stmt = $this->pdo->prepare(
            self::updateTable() . " SET `status` = 'completed', `processed_at` = :now{$lockReset} WHERE `id` = :id"
        );
        $stmt->execute([':now' => $now, ':id' => $queueId]);
    }

    public function markFailed(int $queueId, string $errorMessage, int $retryDelaySeconds = 60): void
    {
        $nextScheduled = date(self::DATETIME_FORMAT, time() + $retryDelaySeconds);
        $lockReset = $this->buildLockResetClause();

        $stmt = $this->pdo->prepare(
            self::updateTable() . "
             SET `retry_count` = `retry_count` + 1,
                 `status` = CASE WHEN `retry_count` + 1 >= `max_retries` THEN 'failed' ELSE 'pending' END,
                 `error_message` = :err,
                 `scheduled_at` = :nextSched{$lockReset}
             WHERE `id` = :id"
        );
        $stmt->execute([
            ':err'       => mb_substr($errorMessage, 0, 1000),
            ':nextSched' => $nextScheduled,
            ':id'        => $queueId,
        ]);
    }

    public function countPending(): int
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM `' . self::table() . "` WHERE `status` = 'pending'");

        return $stmt ? (int) $stmt->fetchColumn() : 0;
    }

    private function buildLockResetClause(): string
    {
        $table = self::table();
        $clauses = [];
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'worker_lock_token')) {
            $clauses[] = '`worker_lock_token` = NULL';
        }
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'locked_at')) {
            $clauses[] = '`locked_at` = NULL';
        }

        return $clauses !== [] ? ', ' . implode(', ', $clauses) : '';
    }
}
