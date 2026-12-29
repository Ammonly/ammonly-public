<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionMode;
use App\Modules\Panel\Automation\Workflows\Domain\Repository\WorkflowRunLifecycleRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL Persistence Repository for workflow execution mode updates, live run heartbeats, and cooperative aborts.
 *
 * @package App\Modules\Panel\Automation\Workflows\Infrastructure\Repository
 */
final readonly class SqlWorkflowRunLifecycleRepository implements WorkflowRunLifecycleRepositoryInterface
{
    private const string STATUS_RUNNING = 'running';
    private const string STATUS_ABORT_REQUESTED = 'abort_requested';
    private const string STATUS_ABORTED = 'aborted';
    private const string SQL_DT_FORMAT = 'Y-m-d H:i:s';
    private const string SQL_WHERE_ID = 'WHERE `id` = :id';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $rawPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($rawPrefix);
    }

    public function updateExecutionMode(int $workflowId, WorkflowExecutionMode $mode): void
    {
        $now = gmdate(self::SQL_DT_FORMAT);
        $status = $mode->toRecordStatus();
        $primaryTable = $this->workflowsTable($this->tablePrefix);

        $stmt = $this->pdo->prepare(
            "UPDATE `{$primaryTable}` "
            . 'SET `execution_mode` = :mode, `status` = :status, `updated_at` = :now '
            . self::SQL_WHERE_ID . ' AND `special_access` = 1'
        );
        $stmt->execute([
            ':mode'   => $mode->value,
            ':status' => $status,
            ':now'    => $now,
            ':id'     => $workflowId,
        ]);
    }

    public function findActiveRun(int $workflowId): ?array
    {
        $runsTable = $this->runsTable();
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `workflow_id`, `record_id`, `trigger_type`, `status`, "
            . '`started_at`, `heartbeat_at`, `progress_step`, `aborted_by`, `executed_at` '
            . "FROM `{$runsTable}` "
            . 'WHERE `workflow_id` = :wid AND `status` IN (:running, :abort_req) '
            . 'ORDER BY `id` DESC LIMIT 1'
        );
        $stmt->execute([
            ':wid'       => $workflowId,
            ':running'   => self::STATUS_RUNNING,
            ':abort_req' => self::STATUS_ABORT_REQUESTED,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function startRun(int $workflowId, ?int $recordId, string $triggerType, string $initialStep): int
    {
        $runsTable = $this->runsTable();
        $now = gmdate(self::SQL_DT_FORMAT);
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$runsTable}` "
            . '(`workflow_id`, `record_id`, `trigger_type`, `status`, `execution_time_ms`, '
            . '`started_at`, `heartbeat_at`, `progress_step`, `executed_at`) '
            . 'VALUES (:wid, :rid, :trig, :status, 0, :started, :heartbeat, :step, :executed)'
        );
        $stmt->execute([
            ':wid'    => $workflowId,
            ':rid'    => $recordId,
            ':trig'   => $triggerType,
            ':status' => self::STATUS_RUNNING,
            ':started' => $now,
            ':heartbeat' => $now,
            ':step'   => mb_substr($initialStep, 0, 160),
            ':executed' => $now,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function touchHeartbeat(int $runId, string $progressStep): bool
    {
        if ($this->isAbortRequested($runId)) {
            return true;
        }

        $runsTable = $this->runsTable();
        $stmt = $this->pdo->prepare(
            "UPDATE `{$runsTable}` "
            . 'SET `heartbeat_at` = :now, `progress_step` = :step '
            . self::SQL_WHERE_ID . ' AND `status` = :running'
        );
        $stmt->execute([
            ':now'     => gmdate(self::SQL_DT_FORMAT),
            ':step'    => mb_substr($progressStep, 0, 160),
            ':id'      => $runId,
            ':running' => self::STATUS_RUNNING,
        ]);

        return $this->isAbortRequested($runId);
    }

    public function isAbortRequested(int $runId): bool
    {
        $runsTable = $this->runsTable();
        $stmt = $this->pdo->prepare("SELECT `status` FROM `{$runsTable}` " . self::SQL_WHERE_ID . ' LIMIT 1');
        $stmt->execute([':id' => $runId]);
        $status = (string) $stmt->fetchColumn();

        return in_array($status, [self::STATUS_ABORT_REQUESTED, self::STATUS_ABORTED], true);
    }

    public function requestAbort(
        int $workflowId,
        int $actorUserId,
        bool $forceClose = false,
        int $staleSeconds = 120
    ): array {
        $activeRun = $this->findActiveRun($workflowId);
        $this->cancelPendingQueueJobs($workflowId);
        if ($activeRun === null) {
            return ['aborted' => false, 'run_id' => null, 'status' => 'idle', 'was_stale' => false];
        }

        $runId = (int) $activeRun['id'];
        $wasStale = $this->isHeartbeatStale($activeRun, $staleSeconds);
        $targetStatus = ($forceClose || $wasStale) ? self::STATUS_ABORTED : self::STATUS_ABORT_REQUESTED;
        $message = $wasStale
            ? 'Aborted hung execution (stale heartbeat detected).'
            : 'Abort requested by operator.';

        $runsTable = $this->runsTable();
        $stmt = $this->pdo->prepare(
            "UPDATE `{$runsTable}` "
            . 'SET `status` = :status, `aborted_by` = :actor, `error_message` = :msg, `heartbeat_at` = :now '
            . self::SQL_WHERE_ID
        );
        $stmt->execute([
            ':status' => $targetStatus,
            ':actor'  => $actorUserId,
            ':msg'    => $message,
            ':now'    => gmdate(self::SQL_DT_FORMAT),
            ':id'     => $runId,
        ]);

        return ['aborted' => true, 'run_id' => $runId, 'status' => $targetStatus, 'was_stale' => $wasStale];
    }

    public function finishRun(
        int $runId,
        int $workflowId,
        string $status,
        int $durationMs,
        ?string $errorMessage = null,
        ?array $contextSnapshot = null
    ): void {
        $runsTable = $this->runsTable();
        $now = gmdate(self::SQL_DT_FORMAT);
        $stmt = $this->pdo->prepare(
            "UPDATE `{$runsTable}` "
            . 'SET `status` = :status, `execution_time_ms` = :ms, `heartbeat_at` = :now, '
            . '`error_message` = :err, `context_snapshot` = :snap '
            . self::SQL_WHERE_ID
        );
        $stmt->execute([
            ':status' => $status,
            ':ms'     => max(0, $durationMs),
            ':now'    => $now,
            ':err'    => $errorMessage,
            ':snap'   => $contextSnapshot !== null ? (string) json_encode($contextSnapshot) : null,
            ':id'     => $runId,
        ]);

        if ($status === 'success') {
            $wfTable = $this->workflowsTable($this->tablePrefix);
            $this->pdo->prepare(
                "UPDATE `{$wfTable}` SET `total_runs` = `total_runs` + 1, `last_run_at` = :now WHERE `id` = :wid"
            )->execute([':now' => $now, ':wid' => $workflowId]);
        }
    }

    /**
     * @param array<string, mixed> $run
     */
    private function isHeartbeatStale(array $run, int $staleSeconds): bool
    {
        $hbRaw = (string) ($run['heartbeat_at'] ?? $run['started_at'] ?? $run['executed_at'] ?? '');
        if ($hbRaw === '') {
            return true;
        }
        $ts = strtotime($hbRaw . ' UTC');

        return $ts === false || (time() - $ts) >= max(10, $staleSeconds);
    }

    private function cancelPendingQueueJobs(int $workflowId): void
    {
        $queueTable = $this->tablePrefix . 'mod_queue_records';
        try {
            $stmt = $this->pdo->prepare(
                "UPDATE `{$queueTable}` "
                . "SET `status` = 'cancelled', `error_message` = 'Cancelled via workflow abort' "
                . "WHERE `status` = 'pending' AND `job_type` = 'workflow_run' AND `name` = :wf_key"
            );
            $stmt->execute([':wf_key' => 'workflow:' . $workflowId]);
        } catch (PDOException $e) {
            error_log('[SqlWorkflowRunLifecycleRepository] Queue cancel skipped: ' . $e->getMessage());
        }
    }

    private function workflowsTable(string $prefix): string
    {
        return SqlIdentifierValidator::assertIdentifier($prefix . 'mod_workflows_records');
    }

    private function runsTable(): string
    {
        return SqlIdentifierValidator::assertIdentifier($this->tablePrefix . 'mod_workflow_runs_records');
    }
}
