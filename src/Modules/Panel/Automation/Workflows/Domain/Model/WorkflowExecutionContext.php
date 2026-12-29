<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Workflow Execution Context Pipeline.
 *
 * Carries current record data, previous snapshot, diffs, actor details,
 * and outputs produced by preceding nodes in the DAG execution tree.
 *
 * @package App\Modules\Panel\Automation\Workflows\Domain\Model
 */
final readonly class WorkflowExecutionContext
{
    /**
     * WorkflowExecutionContext constructor.
     *
     * @param string                    $runId            Unique execution UUID.
     * @param int                       $workflowId       Target workflow identifier.
     * @param string                    $triggerType      Trigger category (before_save, after_create, etc.).
     * @param string                    $moduleName       Machine name of the active module.
     * @param int|null                  $recordId         Primary key of the active record.
     * @param array<string, mixed>      $currentData      Current data payload.
     * @param array<string, mixed>|null $previousSnapshot Previous database snapshot (for updates/deletions).
     * @param int|null                  $actorUserId      ID of the executing user.
     * @param array<string, mixed>      $nodeOutputs      Outputs keyed by node ID.
     */
    public function __construct(
        public string  $runId,
        public int     $workflowId,
        public string  $triggerType,
        public string  $moduleName,
        public ?int    $recordId,
        public array   $currentData,
        public ?array  $previousSnapshot = null,
        public ?int    $actorUserId = null,
        public array   $nodeOutputs = [],
        public bool    $dryRun = false
    ) {
    }

    /**
     * Returns a clone of this context enriched with output from a completed node.
     *
     * @param string               $nodeId Unique node ID on the canvas.
     * @param array<string, mixed> $output Result data produced by the node.
     * @return self New immutable context instance.
     */
    public function withNodeOutput(string $nodeId, array $output): self
    {
        $merged = $this->nodeOutputs;
        $merged[$nodeId] = $output;

        return new self(
            runId: $this->runId,
            workflowId: $this->workflowId,
            triggerType: $this->triggerType,
            moduleName: $this->moduleName,
            recordId: $this->recordId,
            currentData: $this->currentData,
            previousSnapshot: $this->previousSnapshot,
            actorUserId: $this->actorUserId,
            nodeOutputs: $merged,
            dryRun: $this->dryRun
        );
    }

    /**
     * Returns a clone of this context with modified current record data.
     *
     * @param array<string, mixed> $updatedData Modified data payload.
     * @return self New immutable context instance.
     */
    public function withCurrentData(array $updatedData): self
    {
        return new self(
            runId: $this->runId,
            workflowId: $this->workflowId,
            triggerType: $this->triggerType,
            moduleName: $this->moduleName,
            recordId: $this->recordId,
            currentData: $updatedData,
            previousSnapshot: $this->previousSnapshot,
            actorUserId: $this->actorUserId,
            nodeOutputs: $this->nodeOutputs,
            dryRun: $this->dryRun
        );
    }

    /**
     * Checks whether a specific field has changed between snapshot and current data.
     *
     * @param string $fieldKey Field name.
     * @return bool True if field value was altered.
     */
    public function hasFieldChanged(string $fieldKey): bool
    {
        if ($this->previousSnapshot === null) {
            return array_key_exists($fieldKey, $this->currentData);
        }

        $old = $this->previousSnapshot[$fieldKey] ?? null;
        $new = $this->currentData[$fieldKey] ?? null;

        return $old !== $new;
    }
}
