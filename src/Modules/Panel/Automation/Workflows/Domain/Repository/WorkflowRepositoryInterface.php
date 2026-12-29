<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Workflows\Domain\Model\Workflow;

/**
 * Workflow Repository Contract.
 *
 * Provides persistence and execution audit tracking for automation workflows.
 *
 * @package App\Modules\Panel\Automation\Workflows\Domain\Repository
 */
interface WorkflowRepositoryInterface
{
    /**
     * Finds a workflow by its primary key.
     *
     * @param int $id Primary key.
     * @return Workflow|null Entity instance or null.
     */
    public function findById(int $id): ?Workflow;

    /**
     * Finds all active workflows matching a specific module and trigger stage.
     *
     * @param string $moduleName  Module machine name.
     * @param string $triggerType Trigger type (e.g. before_create, after_update).
     * @return list<Workflow> List of active workflows.
     */
    public function findActiveByTrigger(string $moduleName, string $triggerType): array;

    /**
     * Persists updated Drawflow graph JSON and compiled DAG execution tree.
     *
     * @param int    $id           Workflow ID.
     * @param string $graphData    Raw Drawflow JSON.
     * @param string $compiledFlow Optimized execution tree JSON.
     */
    public function saveGraph(int $id, string $graphData, string $compiledFlow): void;

    /**
     * Increments the total execution counter and updates last_run_at timestamp.
     *
     * @param int $id Workflow ID.
     */
    public function incrementRuns(int $id): void;

    /**
     * Checks if a workflow has already executed for a specific record (idempotency check).
     *
     * @param int $workflowId Workflow ID.
     * @param int $recordId   Record ID.
     * @return bool True if already executed.
     */
    public function hasRunForRecord(int $workflowId, int $recordId): bool;

    /**
     * Logs an execution run into workflow runs table.
     *
     * @param int                       $workflowId      Workflow ID.
     * @param int|null                  $recordId        Record primary key.
     * @param string                    $triggerType     Trigger name.
     * @param string                    $status          Status ('success', 'failed', 'blocked_by_guard').
     * @param int                       $executionTimeMs Execution duration in milliseconds.
     * @param string|null               $errorMessage    Optional error trace.
     * @param array<string, mixed>|null $contextSnapshot Debug snapshot.
     */
    public function recordRun(
        int     $workflowId,
        ?int    $recordId,
        string  $triggerType,
        string  $status,
        int     $executionTimeMs,
        ?string $errorMessage = null,
        ?array  $contextSnapshot = null
    ): void;

    /**
     * Returns recent execution runs for a workflow ordered by newest first.
     *
     * @param int $workflowId Workflow ID.
     * @param int $limit      Max rows.
     * @return list<array<string, mixed>>
     */
    public function findRecentRuns(int $workflowId, int $limit = 20): array;

    /**
     * Finds a single execution run record by workflow ID and run ID.
     *
     * @param int $workflowId Workflow ID.
     * @param int $runId      Run primary key.
     * @return array<string, mixed>|null
     */
    public function findRunById(int $workflowId, int $runId): ?array;

    /**
     * Creates or updates a full workflow definition (used by Import and Wizard).
     *
     * @param array<string, mixed> $data Normalized workflow columns.
     * @param int|null             $id   Optional existing workflow ID to update.
     * @return int Persisted workflow ID.
     */
    public function saveWorkflowDefinition(array $data, ?int $id = null): int;
}
