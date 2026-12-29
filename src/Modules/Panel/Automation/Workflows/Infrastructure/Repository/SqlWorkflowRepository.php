<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Workflows\Domain\Model\Workflow;
use App\Modules\Panel\Automation\Workflows\Domain\Repository\WorkflowRepositoryInterface;
use PDO;

/**
 * SQL Workflow Persistence Repository.
 *
 * Implements database operations for workflow records and workflow runs records.
 *
 * @package App\Modules\Panel\Automation\Workflows\Infrastructure\Repository
 */
final readonly class SqlWorkflowRepository implements WorkflowRepositoryInterface
{
    private string $tablePrefix;

    /**
     * SqlWorkflowRepository constructor.
     *
     * @param PDO         $pdo         Active PDO database connection.
     * @param string|null $tablePrefix Optional table prefix.
     */
    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $raw = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($raw);
    }

    /**
     * {@inheritdoc}
     */
    public function findById(int $id): ?Workflow
    {
        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_workflows_records');
        $sql = "SELECT `id`, `name`, `target_module`, `trigger_type`, `execution_frequency`,
                       `execution_mode`, `status`, `special_access`, `description`, `graph_data`,
                       `compiled_flow`, `total_runs`, `last_run_at`, `owner`, `created_by`
                FROM {$table}
                WHERE `id` = :id AND `special_access` = 1
                LIMIT 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? Workflow::fromRow($row) : null;
    }

    /**
     * {@inheritdoc}
     */
    public function findActiveByTrigger(string $moduleName, string $triggerType): array
    {
        $table = $this->tablePrefix . 'mod_workflows_records';
        $sql = "SELECT `id`, `name`, `target_module`, `trigger_type`, `execution_frequency`,
                       `execution_mode`, `status`, `special_access`, `description`, `graph_data`,
                       `compiled_flow`, `total_runs`, `last_run_at`, `owner`, `created_by`
                FROM `{$table}`
                WHERE `target_module` = :module
                  AND `trigger_type` = :trigger
                  AND `status` = 'active'
                  AND `execution_mode` = 'automatic'
                  AND `special_access` = 1
                ORDER BY `id` ASC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':module'  => $moduleName,
            ':trigger' => $triggerType,
        ]);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $results = [];
        foreach ($rows as $row) {
            $results[] = Workflow::fromRow($row);
        }

        return $results;
    }

    /**
     * {@inheritdoc}
     */
    public function saveGraph(int $id, string $graphData, string $compiledFlow): void
    {
        $table = $this->tablePrefix . 'mod_workflows_records';
        $sql = "UPDATE `{$table}`
                SET `graph_data` = :graph,
                    `compiled_flow` = :compiled,
                    `updated_at` = CURRENT_TIMESTAMP(6)
                WHERE `id` = :id";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':graph'    => $graphData,
            ':compiled' => $compiledFlow,
            ':id'       => $id,
        ]);
    }

    /**
     * {@inheritdoc}
     */
    public function incrementRuns(int $id): void
    {
        $table = $this->tablePrefix . 'mod_workflows_records';
        $sql = "UPDATE `{$table}`
                SET `total_runs` = `total_runs` + 1,
                    `last_run_at` = CURRENT_TIMESTAMP(6)
                WHERE `id` = :id";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $id]);
    }

    /**
     * {@inheritdoc}
     */
    public function hasRunForRecord(int $workflowId, int $recordId): bool
    {
        $table = $this->tablePrefix . 'mod_workflow_runs_records';
        $sql = "SELECT COUNT(*)
                FROM `{$table}`
                WHERE `workflow_id` = :wid
                  AND `record_id` = :rid
                  AND `status` = 'success'
                LIMIT 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':wid' => $workflowId,
            ':rid' => $recordId,
        ]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * {@inheritdoc}
     */
    public function recordRun(
        int     $workflowId,
        ?int    $recordId,
        string  $triggerType,
        string  $status,
        int     $executionTimeMs,
        ?string $errorMessage = null,
        ?array  $contextSnapshot = null
    ): void {
        $table = $this->tablePrefix . 'mod_workflow_runs_records';
        $sql = "INSERT INTO `{$table}`
                (`workflow_id`, `record_id`, `trigger_type`, `status`,
                 `execution_time_ms`, `error_message`, `context_snapshot`, `executed_at`)
                VALUES
                (:wid, :rid, :trigger, :status, :ms, :err, :snapshot, CURRENT_TIMESTAMP(6))";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':wid'      => $workflowId,
            ':rid'      => $recordId,
            ':trigger'  => $triggerType,
            ':status'   => $status,
            ':ms'       => $executionTimeMs,
            ':err'      => $errorMessage,
            ':snapshot' => $contextSnapshot !== null ? json_encode($contextSnapshot) : null,
        ]);
    }

    /**
     * {@inheritdoc}
     */
    public function findRecentRuns(int $workflowId, int $limit = 20): array
    {
        $table = $this->tablePrefix . 'mod_workflow_runs_records';
        $safeLimit = max(1, min(100, $limit));
        $sql = "SELECT `id`, `workflow_id`, `record_id`, `trigger_type`, `status`,
                       `execution_time_ms`, `error_message`, `context_snapshot`, `executed_at`
                FROM `{$table}`
                WHERE `workflow_id` = :wid
                ORDER BY `id` DESC
                LIMIT {$safeLimit}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':wid' => $workflowId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            if (!empty($row['context_snapshot']) && is_string($row['context_snapshot'])) {
                $decoded = json_decode($row['context_snapshot'], true);
                $row['context_snapshot_decoded'] = is_array($decoded) ? $decoded : [];
            } else {
                $row['context_snapshot_decoded'] = [];
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * {@inheritdoc}
     */
    public function findRunById(int $workflowId, int $runId): ?array
    {
        $table = $this->tablePrefix . 'mod_workflow_runs_records';
        $sql = "SELECT `id`, `workflow_id`, `record_id`, `trigger_type`, `status`,
                       `execution_time_ms`, `error_message`, `context_snapshot`, `executed_at`
                FROM `{$table}`
                WHERE `workflow_id` = :wid AND `id` = :rid
                LIMIT 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':wid' => $workflowId, ':rid' => $runId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $row : null;
    }

    /**
     * {@inheritdoc}
     */
    public function saveWorkflowDefinition(array $data, ?int $id = null): int
    {
        $table = $this->tablePrefix . 'mod_workflows_records';
        $name = (string) ($data['name'] ?? 'Workflow');
        $targetModule = (string) ($data['target_module'] ?? 'tickets');
        $triggerType = (string) ($data['trigger_type'] ?? 'after_create');
        $frequency = (string) ($data['execution_frequency'] ?? 'always');
        $execMode = (string) ($data['execution_mode'] ?? 'automatic');
        $status = $execMode === 'disabled' ? 'inactive' : 'active';
        $description = (string) ($data['description'] ?? '');
        $graphData = (string) ($data['graph_data'] ?? '{}');
        $compiledFlow = (string) ($data['compiled_flow'] ?? '{}');
        $actorId = (int) ($data['actor_id'] ?? 1);

        if ($id !== null && $id > 0 && $this->findById($id) !== null) {
            $sql = "UPDATE `{$table}`
                    SET `name` = :name,
                        `target_module` = :module,
                        `trigger_type` = :trigger,
                        `execution_frequency` = :freq,
                        `execution_mode` = :mode,
                        `status` = :status,
                        `description` = :desc,
                        `graph_data` = :graph,
                        `compiled_flow` = :compiled,
                        `updated_at` = :now
                    WHERE `id` = :id AND `special_access` = 1";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':name'     => $name,
                ':module'   => $targetModule,
                ':trigger'  => $triggerType,
                ':freq'     => $frequency,
                ':mode'     => $execMode,
                ':status'   => $status,
                ':desc'     => $description,
                ':graph'    => $graphData,
                ':compiled' => $compiledFlow,
                ':now'      => gmdate('Y-m-d H:i:s'),
                ':id'       => $id,
            ]);

            return $id;
        }

        $sql = "INSERT INTO `{$table}`
                (`name`, `target_module`, `trigger_type`, `execution_frequency`, `execution_mode`,
                 `status`, `special_access`, `description`, `graph_data`, `compiled_flow`,
                 `total_runs`, `owner`, `created_by`)
                VALUES
                (:name, :module, :trigger, :freq, :mode, :status, 1, :desc, :graph, :compiled,
                 0, :owner, :created_by)";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':name'       => $name,
            ':module'     => $targetModule,
            ':trigger'    => $triggerType,
            ':freq'       => $frequency,
            ':mode'       => $execMode,
            ':status'     => $status,
            ':desc'       => $description,
            ':graph'      => $graphData,
            ':compiled'   => $compiledFlow,
            ':owner'      => $actorId,
            ':created_by' => $actorId,
        ]);

        return (int) $this->pdo->lastInsertId();
    }
}
