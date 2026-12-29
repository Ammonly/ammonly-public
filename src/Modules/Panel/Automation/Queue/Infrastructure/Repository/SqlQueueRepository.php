<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Transaction\SqlTransactionManager;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Queue\Domain\Model\QueueJob;
use App\Modules\Panel\Automation\Queue\Domain\Model\QueueJobExecutionResult;
use App\Modules\Panel\Automation\Queue\Domain\Repository\QueueRepositoryInterface;
use DateTimeImmutable;
use Exception;
use PDO;

/**
 * SQL Persistence Implementation for Background Queue Tasks (`FOR UPDATE SKIP LOCKED` + Heartbeat Fencing).
 */
final readonly class SqlQueueRepository implements QueueRepositoryInterface
{
    private const string DATE_FORMAT = 'Y-m-d H:i:s.u';
    private const string PARAM_PENDING = ':pending';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $raw = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($raw);
    }

    /** Checks whether the underlying PDO connection currently holds an active transaction. */
    public function isInTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    /** Rolls back any leaked open transaction on the worker PDO connection after a job failure. */
    public function rollbackDanglingTransaction(): bool
    {
        $rolledBack = false;
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
            $rolledBack = true;
        }
        SqlTransactionManager::clearPendingCallbacks($this->pdo);

        return $rolledBack;
    }

    public function enqueue(
        string $jobType,
        string $label,
        array $payload,
        int $createdBy = 1,
        int $owner = 1,
    ): int {
        $tableName = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_queue_records');
        $sql = "INSERT INTO {$tableName}
                (job_type, label, status, payload, progress_percent, total_items,
                 processed_items, attempts, max_attempts, created_by, owner)
                VALUES (:job_type, :label, :status, :payload, 0, 0, 0, 0, 3, :created_by, :owner)";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':job_type'   => $jobType,
            ':label'      => $label,
            ':status'     => QueueJob::STATUS_PENDING,
            ':payload'    => (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ':created_by' => $createdBy,
            ':owner'      => $owner,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function fetchNextPending(DateTimeImmutable $now): ?QueueJob
    {
        $rawTable = $this->tablePrefix . 'mod_queue_records';
        $tableName = SqlIdentifierValidator::quote($rawTable);
        $saClause = $this->specialAccessClause($rawTable);
        $isMySql = $this->isMySqlDriver();
        $skipLocked = $isMySql ? ' FOR UPDATE SKIP LOCKED' : '';
        $ownsTransaction = $isMySql && !$this->pdo->inTransaction();
        if ($ownsTransaction) {
            $this->pdo->beginTransaction();
        }

        try {
            $row = $this->selectNextPendingRow($rawTable, $tableName, $saClause, $skipLocked);
            if ($row === false) {
                $this->commitIfOwned($ownsTransaction);

                return null;
            }
            $jobId = (int) $row['id'];
            $nowStr = $now->format(self::DATE_FORMAT);
            $claimed = $this->claimPendingRow($tableName, $saClause, $jobId, $nowStr);
            $this->commitIfOwned($ownsTransaction);
            if (!$claimed) {
                return null;
            }
            $row['status'] = QueueJob::STATUS_RUNNING;
            $row['started_at'] = $nowStr;
            $row['heartbeat_at'] = $nowStr;
            $row['attempts'] = (int) $row['attempts'] + 1;

            return $this->hydrateJob($row);
        } catch (Exception $e) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function isMySqlDriver(): bool
    {
        try {
            return str_contains(strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)), 'mysql');
        } catch (Exception $e) {
            error_log($e->getMessage());

            return false;
        }
    }

    private function commitIfOwned(bool $ownsTransaction): void
    {
        if ($ownsTransaction && $this->pdo->inTransaction()) {
            $this->pdo->commit();
        }
    }

    private function specialAccessClause(string $rawTable): string
    {
        return SqlTableSchemaHelper::hasColumn($this->pdo, $rawTable, 'special_access')
            ? ' AND `special_access` = 1'
            : '';
    }

    /** @return array<string, mixed>|false */
    private function selectNextPendingRow(
        string $rawTable,
        string $tableName,
        string $saClause,
        string $skipLocked,
    ): array|false {
        $cols = $this->selectColumnsList($rawTable);
        $stmt = $this->pdo->prepare(
            "SELECT {$cols} FROM {$tableName} WHERE status = :pending{$saClause} ORDER BY id ASC LIMIT 1{$skipLocked}"
        );
        $stmt->bindValue(self::PARAM_PENDING, QueueJob::STATUS_PENDING);
        $stmt->execute();

        /** @var array<string, mixed>|false */
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function claimPendingRow(string $tableName, string $saClause, int $jobId, string $nowStr): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE {$tableName} SET status = :running, started_at = :started_at, "
            . "heartbeat_at = :heartbeat_at, attempts = attempts + 1 WHERE id = :id AND status = :pending{$saClause}"
        );
        $stmt->execute([
            ':running'          => QueueJob::STATUS_RUNNING,
            ':started_at'       => $nowStr,
            ':heartbeat_at'     => $nowStr,
            ':id'               => $jobId,
            self::PARAM_PENDING => QueueJob::STATUS_PENDING,
        ]);

        return $stmt->rowCount() > 0;
    }

    public function recoverStaleJobs(int $staleSeconds, DateTimeImmutable $now): int
    {
        $tableName = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_queue_records');
        $cutoffStr = $now->modify("-{$staleSeconds} seconds")->format(self::DATE_FORMAT);
        $nowStr = $now->format(self::DATE_FORMAT);
        $lock = $this->isMySqlDriver() ? ' FOR UPDATE' : '';
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $stmt = $this->pdo->prepare(
                "SELECT id, attempts, max_attempts FROM {$tableName} "
                . "WHERE status = :running AND (heartbeat_at IS NULL OR heartbeat_at < :cutoff){$lock}"
            );
            $stmt->bindValue(':running', QueueJob::STATUS_RUNNING);
            $stmt->bindValue(':cutoff', $cutoffStr);
            $stmt->execute();
            /** @var array<int, array{id: int|string, attempts: int|string, max_attempts: int|string}> $staleRows */
            $staleRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $recoveredCount = 0;
            foreach ($staleRows as $staleRow) {
                $recoveredCount += $this->recoverSingleStaleRow($tableName, $staleRow, $nowStr, $cutoffStr);
            }
            $this->commitIfOwned($ownTx);

            return $recoveredCount;
        } catch (Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @param array{id: int|string, attempts: int|string, max_attempts: int|string} $staleRow */
    private function recoverSingleStaleRow(
        string $tableName,
        array $staleRow,
        string $nowStr,
        string $cutoffStr,
    ): int {
        $id = (int) $staleRow['id'];
        $where = 'WHERE id = :id AND status = :running AND (heartbeat_at IS NULL OR heartbeat_at < :cutoff)';
        if ((int) $staleRow['attempts'] >= (int) $staleRow['max_attempts']) {
            $upd = $this->pdo->prepare(
                "UPDATE {$tableName} SET status = :failed, failed_at = :failed_at, error_message = :err {$where}"
            );
            $upd->execute([
                ':failed'    => QueueJob::STATUS_FAILED,
                ':failed_at' => $nowStr,
                ':err'       => 'Task heartbeat timed out and exceeded max retry attempts.',
                ':id'        => $id,
                ':running'   => QueueJob::STATUS_RUNNING,
                ':cutoff'    => $cutoffStr,
            ]);
        } else {
            $upd = $this->pdo->prepare(
                "UPDATE {$tableName} SET status = :pending, started_at = NULL, heartbeat_at = NULL, "
                . "error_message = :err {$where}"
            );
            $upd->execute([
                ':pending' => QueueJob::STATUS_PENDING,
                ':err'     => 'Recovered from stale running state (heartbeat timeout).',
                ':id'      => $id,
                ':running' => QueueJob::STATUS_RUNNING,
                ':cutoff'  => $cutoffStr,
            ]);
        }

        return $upd->rowCount();
    }

    public function updateProgress(
        int $jobId,
        int $processedItems,
        int $totalItems,
        DateTimeImmutable $now,
        ?int $expectedAttempt = null,
    ): void {
        $tableName = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_queue_records');
        $progress = $totalItems > 0 ? (int) min(100, round(($processedItems / $totalItems) * 100)) : 100;
        $fence = $this->buildFenceClause($expectedAttempt);
        $stmt = $this->pdo->prepare(
            "UPDATE {$tableName} SET processed_items = :processed, total_items = :total, "
            . "progress_percent = :progress, heartbeat_at = :heartbeat_at WHERE id = :id "
            . "AND status = :running{$fence['sql']}"
        );
        $stmt->execute([
            ':processed' => $processedItems, ':total' => $totalItems, ':progress' => $progress,
            ':heartbeat_at' => $now->format(self::DATE_FORMAT), ':id' => $jobId, ':running' => QueueJob::STATUS_RUNNING,
        ] + $fence['params']);
    }

    public function markCompleted(
        int $jobId, DateTimeImmutable $now, ?string $outputLog = null,
        ?int $expectedAttempt = null, ?string $resultUrl = null,
    ): void {
        $rawTable = $this->tablePrefix . 'mod_queue_records';
        $tableName = SqlIdentifierValidator::quote($rawTable);
        $fence = $this->buildFenceClause($expectedAttempt);
        $cleanUrl = QueueJobExecutionResult::sanitizeRelativeUrl($resultUrl);
        $hasUrlCol = $cleanUrl !== null && SqlTableSchemaHelper::hasColumn($this->pdo, $rawTable, 'result_url');
        $urlAssignment = $hasUrlCol ? ', result_url = :result_url' : '';
        $stmt = $this->pdo->prepare(
            "UPDATE {$tableName} SET status = :completed, completed_at = :completed_at, "
            . "progress_percent = 100, output_log = :output_log{$urlAssignment} WHERE id = :id "
            . "AND status = :running{$fence['sql']}"
        );
        $stmt->execute([
            ':completed' => QueueJob::STATUS_COMPLETED, ':completed_at' => $now->format(self::DATE_FORMAT),
            ':output_log' => $outputLog, ':id' => $jobId, ':running' => QueueJob::STATUS_RUNNING,
        ] + ($hasUrlCol ? [':result_url' => $cleanUrl] : []) + $fence['params']);
    }

    public function markFailed(
        int $jobId, string $errorMessage, DateTimeImmutable $now, ?int $expectedAttempt = null,
    ): void {
        $tableName = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_queue_records');
        $fence = $this->buildFenceClause($expectedAttempt);
        $stmt = $this->pdo->prepare(
            "UPDATE {$tableName} SET status = :failed, failed_at = :failed_at, error_message = :err "
            . "WHERE id = :id AND status = :running{$fence['sql']}"
        );
        $stmt->execute([
            ':failed' => QueueJob::STATUS_FAILED, ':failed_at' => $now->format(self::DATE_FORMAT),
            ':err' => $errorMessage, ':id' => $jobId, ':running' => QueueJob::STATUS_RUNNING,
        ] + $fence['params']);
    }

    /** @return array{sql: string, params: array<string, int>} */
    private function buildFenceClause(?int $expectedAttempt): array
    {
        if ($expectedAttempt === null) {
            return ['sql' => '', 'params' => []];
        }
        $paramName = ':' . 'expected_attempt';

        return [
            'sql'    => ' AND attempts = ' . $paramName,
            'params' => [$paramName => $expectedAttempt],
        ];
    }

    public function findById(int $jobId): ?QueueJob
    {
        $rawTable = $this->tablePrefix . 'mod_queue_records';
        $tableName = SqlIdentifierValidator::quote($rawTable);
        $saClause = $this->specialAccessClause($rawTable);
        $cols = $this->selectColumnsList($rawTable);
        $stmt = $this->pdo->prepare("SELECT {$cols} FROM {$tableName} WHERE id = :id{$saClause}");
        $stmt->bindValue(':id', $jobId, PDO::PARAM_INT);
        $stmt->execute();

        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $this->hydrateJob($row) : null;
    }

    private function selectColumnsList(string $rawTable): string
    {
        $resultCol = SqlTableSchemaHelper::hasColumn($this->pdo, $rawTable, 'result_url') ? ', result_url' : '';

        return "id, job_type, label, status, payload, progress_percent, total_items, processed_items, "
            . "attempts, max_attempts, heartbeat_at, started_at, completed_at, failed_at, "
            . "error_message, output_log{$resultCol}, created_at, updated_at, created_by, owner";
    }

    /** @param array<string, mixed> $row */
    private function hydrateJob(array $row): QueueJob
    {
        /** @var array<string, mixed> $payload */
        $payload = is_string($row['payload'] ?? null) ? (array) json_decode($row['payload'], true) : [];
        $rawUrl = isset($row['result_url']) && is_string($row['result_url']) ? $row['result_url'] : null;

        return new QueueJob(
            (int) $row['id'], (string) $row['job_type'], (string) $row['label'], (string) $row['status'], $payload,
            (int) ($row['progress_percent'] ?? 0), (int) ($row['total_items'] ?? 0),
            (int) ($row['processed_items'] ?? 0), (int) ($row['attempts'] ?? 0), (int) ($row['max_attempts'] ?? 3),
            $this->parseDateTime($row['heartbeat_at'] ?? null), $this->parseDateTime($row['started_at'] ?? null),
            $this->parseDateTime($row['completed_at'] ?? null), $this->parseDateTime($row['failed_at'] ?? null),
            isset($row['error_message']) ? (string) $row['error_message'] : null,
            isset($row['output_log']) ? (string) $row['output_log'] : null,
            $this->parseDateTime($row['created_at'] ?? null), $this->parseDateTime($row['updated_at'] ?? null),
            (int) ($row['created_by'] ?? 1), (int) ($row['owner'] ?? 1),
            QueueJobExecutionResult::sanitizeRelativeUrl($rawUrl),
        );
    }

    private function parseDateTime(mixed $val): ?DateTimeImmutable
    {
        return (is_string($val) && $val !== '') ? new DateTimeImmutable($val) : null;
    }
}
