<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use PDO;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Domain\Repository\SyncQueueRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;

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
            ':st'      => $item['source_tier'] ?? 'workspace',
            ':tt'      => $item['target_tier'] ?? 'cms',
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
    public function claimPendingBatch(int $limit = 50, ?string $workerToken = null): array
    {
        $safeLimit = max(1, min(500, $limit));
        $now = date(self::DATETIME_FORMAT);
        $token = $workerToken ?? ('wrk_' . bin2hex(random_bytes(8)));
        $isMysql = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql';
        $lockSuffix = $isMysql ? ' FOR UPDATE SKIP LOCKED' : '';
        $hasTokenCol = SqlTableSchemaHelper::hasColumn($this->pdo, self::table(), 'worker_lock_token');
        $hasLockedCol = SqlTableSchemaHelper::hasColumn($this->pdo, self::table(), 'locked_at');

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

            $claimed = $this->markRowsAsClaimed($rows, $token, $now, $hasTokenCol, $hasLockedCol);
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

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function markRowsAsClaimed(
        array $rows,
        string $token,
        string $now,
        bool $hasTokenCol,
        bool $hasLockedCol,
    ): array {
        $ids = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }
        $setClauses = array_values(array_filter([
            "`status` = 'processing'",
            $hasTokenCol ? '`worker_lock_token` = :token' : null,
            $hasLockedCol ? '`locked_at` = :lockedAt' : null,
        ]));
        $placeholders = [];
        $params = array_filter([
            ':token'    => $hasTokenCol ? $token : null,
            ':lockedAt' => $hasLockedCol ? $now : null,
        ], static fn(?string $v): bool => $v !== null);
        foreach ($ids as $idx => $id) {
            $key = ':qid' . $idx;
            $placeholders[] = $key;
            $params[$key] = $id;
        }
        $inSql = implode(', ', $placeholders);
        $claimStmt = $this->pdo->prepare(
            self::updateTable() . ' SET ' . implode(', ', $setClauses)
            . " WHERE `id` IN ({$inSql}) AND `status` = 'pending'"
        );
        $claimStmt->execute($params);
        $claimedCount = $claimStmt->rowCount();
        if ($claimedCount === 0) {
            return [];
        }
        $verified = $claimedCount === count($ids)
            ? array_fill_keys($ids, true)
            : $this->fetchClaimedQueueIds($inSql, $params, $token, $now, $hasTokenCol, $hasLockedCol);

        $claimed = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if (isset($verified[$id])) {
                $claimed[] = $this->enrichClaimedRow($row, $token, $now, $hasTokenCol, $hasLockedCol);
            }
        }

        return $claimed;
    }

    /**
     * @param array<string, int|string> $baseParams
     * @return array<int, true>
     */
    private function fetchClaimedQueueIds(
        string $inSql,
        array $baseParams,
        string $token,
        string $now,
        bool $hasTokenCol,
        bool $hasLockedCol,
    ): array {
        $idParams = array_filter(
            $baseParams,
            static fn(string $k): bool => str_starts_with($k, ':qid'),
            ARRAY_FILTER_USE_KEY
        );
        $extraWhere = '';
        if ($hasTokenCol) {
            $extraWhere .= ' AND `worker_lock_token` = :v_token';
            $idParams[':v_token'] = $token;
        } elseif ($hasLockedCol) {
            $extraWhere .= ' AND `locked_at` = :v_now';
            $idParams[':v_now'] = $now;
        }
        $stmt = $this->pdo->prepare(
            'SELECT `id` FROM `' . self::table() . "` WHERE `id` IN ({$inSql}) AND `status` = 'processing'{$extraWhere}"
        );
        $stmt->execute($idParams);
        $set = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $rawId) {
            $set[(int) $rawId] = true;
        }

        return $set;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function enrichClaimedRow(
        array $row,
        string $token,
        string $now,
        bool $hasTokenCol,
        bool $hasLockedCol,
    ): array {
        $row['status'] = 'processing';
        if ($hasTokenCol) {
            $row['worker_lock_token'] = $token;
        }
        if ($hasLockedCol) {
            $row['locked_at'] = $now;
        }

        return $row;
    }

    /**
     * Reclaims stale `processing` rows whose lease expired or were left without `locked_at`.
     */
    public function reclaimStaleLocks(int $staleSeconds = 300): int
    {
        $ttl = max(30, $staleSeconds);
        $cutoff = date(self::DATETIME_FORMAT, time() - $ttl);
        $table = self::table();
        $hasLockedCol = SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'locked_at');
        $lockReset = $this->buildLockResetClause();
        $whereExpiry = $hasLockedCol
            ? '((`locked_at` IS NOT NULL AND `locked_at` < :cutoff) '
                . 'OR (`locked_at` IS NULL AND `scheduled_at` < :cutoffLegacy))'
            : '`scheduled_at` < :cutoff';

        $stmt = $this->pdo->prepare(
            self::updateTable() . "
             SET `status` = 'pending',
                 `error_message` = :reason{$lockReset}
             WHERE `status` = 'processing' AND {$whereExpiry}"
        );
        $params = [
            ':reason' => 'Reclaimed stale worker lock after lease expiration',
            ':cutoff' => $cutoff,
        ];
        if ($hasLockedCol) {
            $params[':cutoffLegacy'] = $cutoff;
        }
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    /**
     * Renews the lease timestamp on a `processing` job fenced by `$workerToken` when supported by schema.
     */
    public function renewJobLease(int $queueId, ?string $workerToken = null): bool
    {
        $table = self::table();
        if ($queueId <= 0 || !SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'locked_at')) {
            return true;
        }
        $now = date(self::DATETIME_FORMAT);
        $hasToken = $workerToken !== null && $workerToken !== ''
            && SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'worker_lock_token');
        $fenceSql = $hasToken ? ' AND `worker_lock_token` = :token' : '';
        $stmt = $this->pdo->prepare(
            self::updateTable() . " SET `locked_at` = :now WHERE `id` = :id AND `status` = 'processing'{$fenceSql}"
        );
        $params = [':now' => $now, ':id' => $queueId];
        if ($hasToken) {
            $params[':token'] = $workerToken;
        }
        $stmt->execute($params);

        return $stmt->rowCount() === 1;
    }

    public function markProcessing(int $queueId): void
    {
        $stmt = $this->pdo->prepare(self::updateTable() . " SET `status` = 'processing' WHERE `id` = :id");
        $stmt->execute([':id' => $queueId]);
    }

    public function markCompleted(int $queueId, ?string $workerToken = null): void
    {
        $now = date(self::DATETIME_FORMAT);
        $lockReset = $this->buildLockResetClause();
        [$fenceSql, $fenceParams] = $this->buildWorkerTokenFence($workerToken);
        $stmt = $this->pdo->prepare(
            self::updateTable()
            . " SET `status` = 'completed', `processed_at` = :now{$lockReset} WHERE `id` = :id{$fenceSql}"
        );
        $stmt->execute([':now' => $now, ':id' => $queueId, ...$fenceParams]);
    }

    public function markFailed(
        int $queueId,
        string $errorMessage,
        int $retryDelaySeconds = 60,
        ?string $workerToken = null,
    ): void {
        $nextScheduled = date(self::DATETIME_FORMAT, time() + $retryDelaySeconds);
        $lockReset = $this->buildLockResetClause();
        [$fenceSql, $fenceParams] = $this->buildWorkerTokenFence($workerToken);

        $stmt = $this->pdo->prepare(
            self::updateTable() . "
             SET `retry_count` = `retry_count` + 1,
                 `status` = CASE WHEN `retry_count` + 1 >= `max_retries` THEN 'failed' ELSE 'pending' END,
                 `error_message` = :err,
                 `scheduled_at` = :nextSched{$lockReset}
             WHERE `id` = :id{$fenceSql}"
        );
        $stmt->execute([
            ':err'       => mb_substr($errorMessage, 0, 1000),
            ':nextSched' => $nextScheduled,
            ':id'        => $queueId,
            ...$fenceParams,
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

    /**
     * @return array{0: string, 1: array<string, string>}
     */
    private function buildWorkerTokenFence(?string $workerToken): array
    {
        if ($workerToken === null || $workerToken === '') {
            return ['', []];
        }
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, self::table(), 'worker_lock_token')) {
            return ['', []];
        }

        return [
            " AND `status` = 'processing' AND `worker_lock_token` = :workerToken",
            [':workerToken' => $workerToken],
        ];
    }
}
