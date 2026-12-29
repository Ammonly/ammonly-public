<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionMode;

/**
 * Persistence contract for workflow execution mode updates, live run heartbeats, and cooperative aborts.
 *
 * @package App\Modules\Panel\Automation\Workflows\Domain\Repository
 */
interface WorkflowRunLifecycleRepositoryInterface
{
    /**
     * Updates the workflow execution mode (`disabled`, `manual`, `automatic`) and synchronized `status`.
     */
    public function updateExecutionMode(int $workflowId, WorkflowExecutionMode $mode): void;

    /**
     * Returns the currently active (`running` or `abort_requested`) execution run for a workflow, if any.
     *
     * @return array<string, mixed>|null
     */
    public function findActiveRun(int $workflowId): ?array;

    /**
     * Creates a new `running` execution row with initial heartbeat and step label.
     *
     * @return int Newly created run primary key.
     */
    public function startRun(int $workflowId, ?int $recordId, string $triggerType, string $initialStep): int;

    /**
     * Refreshes `heartbeat_at` and `progress_step` on an active run and reports whether abort was requested.
     *
     * @return bool True when operator requested abort (`abort_requested` or `aborted`).
     */
    public function touchHeartbeat(int $runId, string $progressStep): bool;

    /**
     * Checks whether an active run has been flagged for cancellation.
     */
    public function isAbortRequested(int $runId): bool;

    /**
     * Flags an active run as `abort_requested` or force-closes stale/hung runs (`aborted`).
     *
     * @return array{aborted: bool, run_id: int|null, status: string, was_stale: bool}
     */
    public function requestAbort(
        int $workflowId,
        int $actorUserId,
        bool $forceClose = false,
        int $staleSeconds = 120
    ): array;

    /**
     * Finalizes a live execution run with terminal status, duration, optional error, and trace snapshot.
     *
     * @param array<string, mixed>|null $contextSnapshot
     */
    public function finishRun(
        int $runId,
        int $workflowId,
        string $status,
        int $durationMs,
        ?string $errorMessage = null,
        ?array $contextSnapshot = null
    ): void;
}
