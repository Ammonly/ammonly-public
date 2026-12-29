<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Concurrency\Application\Service\DistributedLockService;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Sync\Application\Service\WorkflowCrossTierSyncExecutor;
use App\Modules\Panel\Automation\Workflows\Application\DTO\AbortWorkflowRequestDto;
use App\Modules\Panel\Automation\Workflows\Application\DTO\RunWorkflowRequestDto;
use App\Modules\Panel\Automation\Workflows\Domain\Exception\WorkflowAbortedException;
use App\Modules\Panel\Automation\Workflows\Domain\Model\Workflow;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionMode;
use App\Modules\Panel\Automation\Workflows\Domain\Repository\WorkflowRepositoryInterface;
use App\Modules\Panel\Automation\Workflows\Domain\Repository\WorkflowRunLifecycleRepositoryInterface;
use Exception;
use InvalidArgumentException;
use LogicException;

/**
 * Coordinates workflow execution mode switching, CBAC capability evaluation, immediate/dry-run execution,
 * live heartbeat tracking, and cooperative/forced cancellation of hung workflow runs.
 *
 * @package App\Modules\Panel\Automation\Workflows\Application\Service
 */
final readonly class WorkflowExecutionControlService
{
    private const string MODULE_NAME = 'workflows';
    private const int STALE_HEARTBEAT_SECONDS = 120;

    private WorkflowPackageSerializer $serializer;

    public function __construct(
        private WorkflowRepositoryInterface $workflowRepo,
        private WorkflowRunLifecycleRepositoryInterface $lifecycleRepo,
        private WorkflowDagEngine $dagEngine,
        private PermissionGuard $permissionGuard,
        private ?UniversalCrudServiceInterface $crudService = null,
        private ?WorkflowCrossTierSyncExecutor $syncExecutor = null,
        private ?DistributedLockService $lockService = null,
    ) {
        $this->serializer = new WorkflowPackageSerializer();
    }

    /**
     * Evaluates CBAC capabilities for the current actor on a given workflow record.
     *
     * @return array{can_change_mode: bool, can_execute: bool, can_abort: bool, can_edit: bool}
     */
    public function evaluateCapabilities(Workflow $workflow, PermissionContext $context): array
    {
        $recordSubject = [
            'module'         => self::MODULE_NAME,
            'id'             => $workflow->id,
            'owner'          => $workflow->owner,
            'created_by'     => $workflow->createdBy,
            'special_access' => $workflow->specialAccess,
        ];
        $canEditAction = $this->permissionGuard->canAction($context, 'edit', self::MODULE_NAME);
        $canRecordEdit = $this->permissionGuard->canRecord($context, $recordSubject, 'edit');
        $canRecordRead = $this->permissionGuard->canRecord($context, $recordSubject, 'read');
        $canFieldWrite = $this->permissionGuard->canField(
            $context,
            self::MODULE_NAME,
            'execution_mode',
            'write'
        );
        $canExecAction = $canEditAction || $this->permissionGuard->canAction($context, 'execute', self::MODULE_NAME);

        return [
            'can_change_mode' => $canEditAction && $canRecordEdit && $canFieldWrite,
            'can_execute'     => $canExecAction && $canRecordRead,
            'can_abort'       => $canExecAction && $canRecordEdit,
            'can_edit'        => $canEditAction && $canRecordEdit,
        ];
    }

    /**
     * Builds live runtime status payload including active run heartbeat and staleness telemetry.
     *
     * @return array<string, mixed>
     */
    public function buildLiveStatus(Workflow $workflow, PermissionContext $context): array
    {
        $wfId = (int) $workflow->id;
        $activeRun = $wfId > 0 ? $this->lifecycleRepo->findActiveRun($wfId) : null;
        $activeMeta = $this->normalizeActiveRun($activeRun);

        return [
            'workflow_id'    => $wfId,
            'execution_mode' => $workflow->executionMode,
            'is_active'      => $workflow->isActive,
            'active_run'     => $activeMeta,
            'capabilities'   => $this->evaluateCapabilities($workflow, $context),
        ];
    }

    /**
     * Updates the execution mode (`disabled`, `manual`, `automatic`) after strict CBAC verification.
     *
     * @return array<string, mixed>
     */
    public function updateMode(int $workflowId, WorkflowExecutionMode $mode, PermissionContext $context): array
    {
        $workflow = $this->requireWorkflow($workflowId);
        $caps = $this->evaluateCapabilities($workflow, $context);
        if (!$caps['can_change_mode']) {
            throw PermissionDeniedException::superuserRequired(self::MODULE_NAME);
        }

        $this->lifecycleRepo->updateExecutionMode($workflowId, $mode);

        return [
            'workflow_id'    => $workflowId,
            'execution_mode' => $mode->value,
            'is_active'      => $mode->isRunnable(),
            'status'         => $mode->toRecordStatus(),
        ];
    }

    /**
     * Executes a workflow immediately (or in dry-run mode) with heartbeat updates and cooperative abort checks.
     *
     * @return array<string, mixed>
     */
    public function runNow(int $workflowId, RunWorkflowRequestDto $req, PermissionContext $context): array
    {
        $workflow = $this->requireWorkflow($workflowId);
        $caps = $this->evaluateCapabilities($workflow, $context);
        if (!$caps['can_execute']) {
            throw PermissionDeniedException::superuserRequired(self::MODULE_NAME);
        }
        if ($workflow->executionMode === WorkflowExecutionMode::Disabled->value || $workflow->specialAccess !== 1) {
            throw new LogicException('Workflow is currently disabled. Switch mode to Manual or Automatic first.');
        }

        $existingActive = $this->lifecycleRepo->findActiveRun($workflowId);
        if ($existingActive !== null && !$this->isRunStale($existingActive)) {
            throw new LogicException('Workflow already has an active run in progress.');
        }

        $lockKey = 'workflow_exec:' . $workflowId;
        if ($this->lockService !== null) {
            $locked = $this->lockService->tryExecute(
                $lockKey,
                fn(): array => $this->performRunLifecycle($workflow, $req, $context),
                0,
                null
            );
            if ($locked === null) {
                throw new LogicException('Workflow execution lock is currently held by another process.');
            }

            /** @var array<string, mixed> $locked */
            return $locked;
        }

        return $this->performRunLifecycle($workflow, $req, $context);
    }

    /**
     * Requests cooperative cancellation (or forced stale closure) of an active workflow run.
     *
     * @return array<string, mixed>
     */
    public function abortRun(int $workflowId, AbortWorkflowRequestDto $req, PermissionContext $context): array
    {
        $workflow = $this->requireWorkflow($workflowId);
        $caps = $this->evaluateCapabilities($workflow, $context);
        if (!$caps['can_abort']) {
            throw PermissionDeniedException::superuserRequired(self::MODULE_NAME);
        }

        return $this->lifecycleRepo->requestAbort(
            $workflowId,
            $context->actorUserId,
            $req->force,
            self::STALE_HEARTBEAT_SECONDS
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function performRunLifecycle(
        Workflow $workflow,
        RunWorkflowRequestDto $req,
        PermissionContext $context
    ): array {
        $wfId = (int) $workflow->id;
        $triggerLabel = $req->dryRun ? 'dry_run' : 'manual_run';
        $rawRecordId = (int) ($req->recordId ?? 0);
        $recordId = $rawRecordId > 0 ? $rawRecordId : null;
        $runId = $this->lifecycleRepo->startRun($wfId, $recordId, $triggerLabel, 'Initializing execution');
        $t0 = microtime(true);

        $stepObserver = function (string $stepKey, string $stepLabel) use ($wfId, $runId): void {
            $abortRequested = $this->lifecycleRepo->touchHeartbeat($runId, $stepKey . ': ' . $stepLabel);
            if ($abortRequested) {
                throw WorkflowAbortedException::byOperator($wfId, $runId);
            }
        };

        try {
            $trace = $this->dispatchExecutionBody($workflow, $req, $context, $stepObserver);
            $ms = max(1, (int) round((microtime(true) - $t0) * 1000));
            $status = is_string($trace['status'] ?? null) && $trace['status'] !== '' ? $trace['status'] : 'success';
            $errorMessage = $status === 'success' ? null : $this->extractFirstTraceError($trace, $status);
            $this->lifecycleRepo->finishRun($runId, $wfId, $status, $ms, $errorMessage, $trace);

            return [
                'run_id'       => $runId,
                'workflow_id'  => $wfId,
                'status'       => $status,
                'error'        => $errorMessage,
                'dry_run'      => $req->dryRun,
                'duration_ms'  => $ms,
                'trace'        => $trace,
            ];
        } catch (WorkflowAbortedException $abortedEx) {
            $ms = max(1, (int) round((microtime(true) - $t0) * 1000));
            $this->lifecycleRepo->finishRun($runId, $wfId, 'aborted', $ms, $abortedEx->getMessage());

            return [
                'run_id'      => $runId,
                'workflow_id' => $wfId,
                'status'      => 'aborted',
                'dry_run'     => $req->dryRun,
                'duration_ms' => $ms,
                'message'     => $abortedEx->getMessage(),
            ];
        } catch (Exception $ex) {
            $ms = max(1, (int) round((microtime(true) - $t0) * 1000));
            $this->lifecycleRepo->finishRun($runId, $wfId, 'failed', $ms, $ex->getMessage());
            throw $ex;
        }
    }

    /**
     * @param \Closure(string, string): void $stepObserver
     * @return array<string, mixed>
     */
    private function dispatchExecutionBody(
        Workflow $workflow,
        RunWorkflowRequestDto $req,
        PermissionContext $context,
        \Closure $stepObserver
    ): array {
        $spec = $this->serializer->exportToArray($workflow);
        $syncSpec = is_array($spec['sync_specification'] ?? null) ? $spec['sync_specification'] : [];
        $isSyncWorkflow = (bool) ($syncSpec['is_sync_workflow'] ?? (!empty($syncSpec['scripts'])));

        $reqRecordId = (int) ($req->recordId ?? 0);
        if ($isSyncWorkflow && !$req->dryRun && $reqRecordId <= 0 && $this->syncExecutor !== null) {
            $dstTier = strtolower((string) ($syncSpec['target_tier'] ?? 'cms'));
            $syncResult = $this->syncExecutor->executeSingleSyncWorkflow((int) $workflow->id, $dstTier, $stepObserver);
            $dagTrace = $this->dagEngine->executeOnDemand(
                $workflow,
                null,
                ['special_access' => 1, 'sync_live' => true],
                $context,
                $stepObserver,
                false
            );
            $dagTrace['sync_execution'] = $syncResult;

            return $dagTrace;
        }

        $inputData = $this->resolveInputRecordPayload($workflow, $req, $context);

        return $this->dagEngine->executeOnDemand(
            $workflow,
            $reqRecordId > 0 ? $reqRecordId : null,
            $inputData,
            $context,
            $stepObserver,
            $req->dryRun
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveInputRecordPayload(
        Workflow $workflow,
        RunWorkflowRequestDto $req,
        PermissionContext $context
    ): array {
        $reqRecordId = (int) ($req->recordId ?? 0);
        if ($reqRecordId > 0) {
            if ($this->crudService === null) {
                throw PermissionDeniedException::superuserRequired($workflow->targetModule);
            }
            $requiredAction = $req->dryRun ? 'read' : 'edit';
            if (!$this->permissionGuard->canAction($context, $requiredAction, $workflow->targetModule)) {
                throw PermissionDeniedException::superuserRequired($workflow->targetModule);
            }
            $record = $this->crudService->read($workflow->targetModule, $reqRecordId, $context);
            $subject = [
                'module'         => $workflow->targetModule,
                'id'             => $reqRecordId,
                'owner'          => (int) ($record['owner'] ?? 0),
                'created_by'     => (int) ($record['created_by'] ?? 0),
                'special_access' => (int) ($record['special_access'] ?? 1),
            ];
            if (!$this->permissionGuard->canRecord($context, $subject, $requiredAction)) {
                throw PermissionDeniedException::superuserRequired($workflow->targetModule);
            }

            return $record;
        }

        return [
            'status'         => $req->dryRun ? 'dry_run' : 'manual_run',
            'special_access' => 1,
        ];
    }

    private function requireWorkflow(int $workflowId): Workflow
    {
        $workflow = $this->workflowRepo->findById($workflowId);
        if ($workflow === null) {
            throw new InvalidArgumentException('Workflow not found.');
        }

        return $workflow;
    }

    /**
     * @param array<string, mixed>|null $activeRun
     * @return array<string, mixed>|null
     */
    private function normalizeActiveRun(?array $activeRun): ?array
    {
        if ($activeRun === null) {
            return null;
        }
        $startedRaw = (string) ($activeRun['started_at'] ?? $activeRun['executed_at'] ?? '');
        $startedTs = $startedRaw !== '' ? strtotime($startedRaw . ' UTC') : false;
        $elapsed = $startedTs !== false ? max(0, time() - $startedTs) : 0;

        return [
            'run_id'          => (int) $activeRun['id'],
            'status'          => (string) $activeRun['status'],
            'progress_step'   => (string) ($activeRun['progress_step'] ?? ''),
            'started_at'      => $startedRaw,
            'heartbeat_at'    => (string) ($activeRun['heartbeat_at'] ?? ''),
            'elapsed_seconds' => $elapsed,
            'is_stale'        => $this->isRunStale($activeRun),
        ];
    }

    /**
     * @param array<string, mixed> $run
     */
    private function isRunStale(array $run): bool
    {
        $hbRaw = (string) ($run['heartbeat_at'] ?? $run['started_at'] ?? $run['executed_at'] ?? '');
        if ($hbRaw === '') {
            return true;
        }
        $ts = strtotime($hbRaw . ' UTC');

        return $ts === false || (time() - $ts) >= self::STALE_HEARTBEAT_SECONDS;
    }

    /** @param array<string, mixed> $trace */
    private function extractFirstTraceError(array $trace, string $status): string
    {
        if (is_string($trace['error'] ?? null) && trim($trace['error']) !== '') {
            return $trace['error'];
        }
        $nodes = is_array($trace['node_executions'] ?? null) ? $trace['node_executions'] : [];
        foreach ($nodes as $out) {
            if (is_array($out) && ($out['status'] ?? null) === 'failed') {
                return (string) ($out['error'] ?? ($out['error_message'] ?? 'Workflow node execution failed.'));
            }
        }

        return $status === 'blocked_by_guard'
            ? 'Workflow owner is missing or inactive.'
            : 'Workflow execution failed.';
    }
}
