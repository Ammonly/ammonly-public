<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\WorkflowValidationException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Service\WorkflowEngineInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Workflows\Application\Security\WorkflowGraphDefinitionGuard;
use App\Modules\Panel\Automation\Workflows\Application\Security\WorkflowOwnerContextResolver;
use App\Modules\Panel\Automation\Workflows\Application\Service\Dag\WorkflowActionExecutor;
use App\Modules\Panel\Automation\Workflows\Application\Service\Dag\WorkflowConditionEvaluator;
use App\Modules\Panel\Automation\Workflows\Application\Service\Dag\WorkflowDagParser;
use App\Modules\Panel\Automation\Workflows\Application\Service\Dag\WorkflowNodeExecutionRunner;
use App\Modules\Panel\Automation\Workflows\Domain\Exception\WorkflowAbortedException;
use App\Modules\Panel\Automation\Workflows\Domain\Model\Workflow;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionContext;
use App\Modules\Panel\Automation\Workflows\Domain\Repository\WorkflowRepositoryInterface;
use Closure, Exception, PDO;
use App\Modules\Panel\Automation\Workflows\Application\Service\Dag\WorkflowSetFieldActionHandler;

/** Workflow Directed Acyclic Graph (DAG) Execution Engine (n8n-Inspired v2.0). */
final readonly class WorkflowDagEngine implements WorkflowEngineInterface
{
    public const string OUTPUT_1 = 'output_1';
    public const string OUTPUT_2 = 'output_2';
    public const string OUTPUT_ERROR = 'output_error';
    private const string STATUS_SUCCESS = 'success';
    private const string STATUS_FAILED = 'failed';
    private const string STATUS_BLOCKED = 'blocked_by_guard';
    private const int MAX_SUBWORKFLOW_DEPTH = 5;

    /** @var list<string> Sensitive credential keys stripped before persisting run context snapshots. */
    private const array SENSITIVE_SNAPSHOT_KEYS = [
        'password', 'password_hash', 'mfa_secret', 'mfa_recovery_codes', 'api_key_hash', 'token_hash', 'secret',
        'client_secret', 'smtp_password',
    ];

    private string $tablePrefix;
    private WorkflowDagParser $parser;
    private WorkflowConditionEvaluator $conditionEvaluator;
    private WorkflowActionExecutor $actionExecutor;
    private WorkflowOwnerContextResolver $ownerResolver;
    private WorkflowNodeExecutionRunner $nodeRunner;

    public function __construct(
        private WorkflowRepositoryInterface $workflowRepo, private ?PDO $pdo = null,
        ?string $tablePrefix = null, ?WorkflowDagParser $parser = null,
        ?WorkflowConditionEvaluator $conditionEvaluator = null, ?WorkflowActionExecutor $actionExecutor = null,
        ?WorkflowOwnerContextResolver $ownerResolver = null,
        ?UniversalCrudServiceInterface $crudService = null,
        ?Closure $crudServiceResolver = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->parser = $parser ?? new WorkflowDagParser();
        $this->conditionEvaluator = $conditionEvaluator
            ?? new WorkflowConditionEvaluator($this->pdo, $this->tablePrefix);
        $this->ownerResolver = $ownerResolver ?? new WorkflowOwnerContextResolver($this->pdo, $this->tablePrefix);
        $setFieldHandler = new WorkflowSetFieldActionHandler(
            $this->pdo,
            $this->tablePrefix,
            new \App\Modules\Panel\Automation\Workflows\Application\Service\Dag\WorkflowExpressionResolver(),
            $this->ownerResolver,
            $crudService,
            $crudServiceResolver
        );
        $this->actionExecutor = $actionExecutor ?? new WorkflowActionExecutor(
            $this->pdo,
            $this->tablePrefix,
            setFieldHandler: $setFieldHandler
        );
        $this->nodeRunner = new WorkflowNodeExecutionRunner(
            $this->workflowRepo, $this->parser, $this->conditionEvaluator, $this->actionExecutor, $this->ownerResolver
        );
    }

    /** {@inheritdoc} */
    public function executeBeforeHook(
        string $moduleName, string $triggerType, array $data, ?array $snapshot, PermissionContext $context
    ): array {
        $rawId = $snapshot['id'] ?? ($data['id'] ?? null);
        $recordId = $rawId !== null ? (int) $rawId : null;
        $currentData = $data;
        foreach ($this->workflowRepo->findActiveByTrigger($moduleName, $triggerType) as $wf) {
            if (!$this->shouldSkipExecution($wf, $recordId)) {
                $currentData = $this->runSingleWorkflow(
                    $wf, $triggerType, $recordId, $currentData, $snapshot, $context
                );
            }
        }
        return $currentData;
    }

    /** @param array<string, mixed> $data @param array<string, mixed>|null $snapshot */
    public function executeAfterHook(
        string $moduleName, string $triggerType, int $recordId,
        array $data, ?array $snapshot, PermissionContext $context
    ): void {
        foreach ($this->workflowRepo->findActiveByTrigger($moduleName, $triggerType) as $wf) {
            if (!$this->shouldSkipExecution($wf, $recordId)) {
                $this->runSingleWorkflow($wf, $triggerType, $recordId, $data, $snapshot, $context);
            }
        }
    }

    /** @param array<string, mixed> $data */
    public function executeManualWorkflow(
        Workflow $workflow, int $recordId, array $data, PermissionContext $context
    ): bool {
        $isRunnable = $workflow->isActive && $workflow->triggerType === 'manual'
            && !$this->shouldSkipExecution($workflow, $recordId);
        if ($isRunnable) { $this->runSingleWorkflow($workflow, 'manual', $recordId, $data, null, $context); }
        return $isRunnable;
    }

    /**
     * Executes an `external_hook` workflow via the run-recording path so run history,
     * `once_per_record`, and error workflows apply identically to record triggers.
     *
     * @param array<string, mixed> $payload
     * @return array{status: string, error: ?string, data: array<string, mixed>}
     */
    public function executeExternalHook(
        Workflow $workflow, ?int $recordId, array $payload, PermissionContext $context
    ): array {
        if ($this->shouldSkipExecution($workflow, $recordId)) {
            return ['status' => 'skipped', 'error' => null, 'data' => $payload];
        }
        return $this->runSingleWorkflowTracked($workflow, 'external_hook', $recordId, $payload, null, $context);
    }

    /** @param array<string, mixed> $inputData @param (Closure(string, string): void)|null $stepObserver */
    public function executeOnDemand(
        Workflow $workflow, ?int $recordId, array $inputData,
        PermissionContext $context, ?Closure $stepObserver = null, bool $dryRun = false
    ): array {
        if ($this->ownerResolver->resolveOwnerContext($workflow) === null) {
            return [
                'record_id' => $recordId, 'status' => self::STATUS_BLOCKED,
                'error' => 'Workflow owner is missing or inactive.',
                'input_data' => $this->redactSnapshot($inputData), 'final_data' => $this->redactSnapshot($inputData),
                'node_executions' => [], 'health_check' => $this->parser->validateGraph($workflow),
            ];
        }
        $wfId = (int) $workflow->id;
        $execContext = new WorkflowExecutionContext(
            bin2hex(random_bytes(8)), $wfId, $dryRun ? 'dry_run' : 'manual_run', $workflow->targetModule,
            $recordId, $inputData, null, $workflow->owner, [], $dryRun
        );
        $nodes = $this->parser->parseGraphNodes($workflow);
        if ($nodes !== []) {
            $execContext = $this->traverseDag(
                $nodes, $execContext, $workflow, $wfId > 0 ? [$wfId => true] : [], 0, $stepObserver
            );
        }
        $failedErr = $this->findFirstFailedNodeError($execContext->nodeOutputs);
        return [
            'record_id' => $recordId, 'status' => $failedErr !== null ? self::STATUS_FAILED : self::STATUS_SUCCESS,
            'error' => $failedErr,
            'input_data' => $this->redactSnapshot($inputData),
            'final_data' => $this->redactSnapshot($execContext->currentData),
            'node_executions' => $execContext->nodeOutputs, 'health_check' => $this->parser->validateGraph($workflow),
        ];
    }

    /** @param array<string, mixed> $historicalRun @return array<string, mixed> */
    public function replayWorkflowRun(Workflow $workflow, array $historicalRun, PermissionContext $context): array
    {
        $rawSnap = $historicalRun['context_snapshot'] ?? null;
        $decoded = [];
        if (is_array($rawSnap)) { $decoded = $rawSnap; }
        elseif (is_string($rawSnap)) { $decoded = (array) json_decode($rawSnap, true); }
        $recordId = isset($historicalRun['record_id']) ? (int) $historicalRun['record_id'] : null;
        $inputData = is_array($decoded['input_data'] ?? null)
            ? $decoded['input_data'] : ['status' => 'replayed', 'special_access' => 1];
        $startTime = microtime(true);
        $wfId = (int) $workflow->id;
        $trace = $this->executeOnDemand($workflow, $recordId, $inputData, $context);
        $trace['replayed_from'] = $historicalRun['id'] ?? null;
        $ms = (int) round((microtime(true) - $startTime) * 1000);
        $failedErr = $this->findFirstFailedNodeError((array) ($trace['node_executions'] ?? []));
        $status = $failedErr !== null ? self::STATUS_FAILED : self::STATUS_SUCCESS;
        $this->workflowRepo->recordRun($wfId, $recordId, 'replay', $status, $ms, $failedErr, $trace);
        $this->workflowRepo->incrementRuns($wfId);
        return $trace;
    }

    private function shouldSkipExecution(Workflow $wf, ?int $recordId): bool {
        return $wf->executionFrequency === 'once_per_record' && $recordId !== null
            && $this->workflowRepo->hasRunForRecord((int) $wf->id, $recordId);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $snapshot
     * @param array<int, bool> $errorAncestors
     */
    private function runSingleWorkflow(
        Workflow $workflow, string $triggerType, ?int $recordId, array $data,
        ?array $snapshot, PermissionContext $context, array $errorAncestors = []
    ): array {
        return $this->runSingleWorkflowTracked(
            $workflow, $triggerType, $recordId, $data, $snapshot, $context, $errorAncestors
        )['data'];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $snapshot
     * @param array<int, bool> $errorAncestors
     * @return array{status: string, error: ?string, data: array<string, mixed>}
     */
    private function runSingleWorkflowTracked(
        Workflow $workflow, string $triggerType, ?int $recordId, array $data,
        ?array $snapshot, PermissionContext $context, array $errorAncestors = []
    ): array {
        $wfId = (int) $workflow->id;
        if ($this->ownerResolver->resolveOwnerContext($workflow) === null) {
            $err = 'Workflow owner is missing or inactive.';
            $this->workflowRepo->recordRun($wfId, $recordId, $triggerType, self::STATUS_BLOCKED, 0, $err);
            return ['status' => self::STATUS_BLOCKED, 'error' => $err, 'data' => $data];
        }
        $startTime = microtime(true);
        $execContext = new WorkflowExecutionContext(
            bin2hex(random_bytes(8)), $wfId, $triggerType, $workflow->targetModule,
            $recordId, $data, $snapshot, $workflow->owner
        );
        $nodes = $this->parser->parseGraphNodes($workflow);
        if ($nodes === []) { return ['status' => self::STATUS_SUCCESS, 'error' => null, 'data' => $data]; }
        $ancestors = $wfId > 0 ? ($errorAncestors + [$wfId => true]) : $errorAncestors;
        try {
            $execContext = $this->traverseDag($nodes, $execContext, $workflow, $ancestors, 0);
            $ms = (int) round((microtime(true) - $startTime) * 1000);
            $snap = [
                'record_id' => $recordId, 'input_data' => $this->redactSnapshot($data),
                'final_data' => $this->redactSnapshot($execContext->currentData),
                'node_executions' => $execContext->nodeOutputs,
            ];
            $failedErr = $this->findFirstFailedNodeError($execContext->nodeOutputs);
            $status = $failedErr !== null ? self::STATUS_FAILED : self::STATUS_SUCCESS;
            $this->workflowRepo->recordRun($wfId, $recordId, $triggerType, $status, $ms, $failedErr, $snap);
            $this->workflowRepo->incrementRuns($wfId);
            if ($failedErr !== null) {
                $this->dispatchErrorWorkflowIfConfigured($workflow, $recordId, $data, $failedErr, $context, $ancestors);
            }
            return ['status' => $status, 'error' => $failedErr, 'data' => $execContext->currentData];
        } catch (WorkflowValidationException $e) {
            $ms = (int) round((microtime(true) - $startTime) * 1000);
            $this->workflowRepo->recordRun($wfId, $recordId, $triggerType, self::STATUS_BLOCKED, $ms, $e->getMessage());
            throw $e;
        } catch (WorkflowAbortedException $abortEx) { throw $abortEx; }
        catch (Exception $e) {
            $ms = (int) round((microtime(true) - $startTime) * 1000);
            $this->workflowRepo->recordRun($wfId, $recordId, $triggerType, self::STATUS_FAILED, $ms, $e->getMessage());
            $this->dispatchErrorWorkflowIfConfigured(
                $workflow, $recordId, $data, $e->getMessage(), $context, $ancestors
            );
            throw $e;
        }
    }

    /** @param array<string, array<string, mixed>> $nodes @param array<int, bool> $ancestors */
    private function traverseDag(
        array $nodes, WorkflowExecutionContext $execContext, Workflow $workflow,
        array $ancestors = [], int $depth = 0, ?Closure $stepObserver = null
    ): WorkflowExecutionContext {
        $triggerNodeId = $this->parser->findTriggerNodeId($nodes);
        if ($triggerNodeId === null) { return $execContext; }
        $pinData = $this->parser->extractPinData($workflow);
        $queue = [$triggerNodeId];
        $visited = [];
        while ($queue !== []) {
            $nodeId = (string) array_shift($queue);
            if (isset($visited[$nodeId]) || !isset($nodes[$nodeId])) { continue; }
            $visited[$nodeId] = true;
            $node = ['id' => (string) ($nodes[$nodeId]['id'] ?? $nodeId)] + $nodes[$nodeId];
            $nodeType = (string) ($node['name'] ?? ($node['data']['node_type'] ?? ''));
            if ($stepObserver !== null) { $stepObserver($nodeId, $nodeType); }
            $branchToFollow = self::OUTPUT_1;
            $execContext = $this->processVisitedDagNode(
                $node, $pinData, $execContext, $workflow, $branchToFollow, $ancestors, $depth
            );
            $nodeStatus = (string) ($execContext->nodeOutputs[$nodeId]['status'] ?? self::STATUS_SUCCESS);
            if ($nodeStatus !== self::STATUS_FAILED) {
                $this->parser->enqueueNextNodes($node, $branchToFollow, $visited, $queue);
            }
        }
        return $execContext;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, array<string, mixed>> $pinData
     * @param array<int, bool> $ancestors
     */
    private function processVisitedDagNode(
        array $node, array $pinData, WorkflowExecutionContext $execContext,
        Workflow $workflow, string &$branchToFollow, array $ancestors, int $depth
    ): WorkflowExecutionContext {
        $nodeId = (string) $node['id'];
        $nodeType = (string) ($node['name'] ?? ($node['data']['node_type'] ?? ''));
        $nodeStart = microtime(true);
        $inputSnapshot = $this->redactSnapshot($execContext->currentData);
        if (isset($pinData[$nodeId]) && is_array($pinData[$nodeId]) && $pinData[$nodeId] !== []) {
            $safePin = WorkflowGraphDefinitionGuard::sanitizePinPayload($pinData[$nodeId]) ?? [];
            $out = ['status' => 'pinned', 'pinned_data_used' => true, 'target_payload' => $safePin];
            $execContext = $execContext->withCurrentData(array_merge($execContext->currentData, $safePin))
                ->withNodeOutput($nodeId, $out);
        } else {
            $execContext = $this->nodeRunner->executeWithResilience(
                $nodeType, $node, $execContext, $workflow, $branchToFollow,
                fn(array $n, WorkflowExecutionContext $c, Workflow $w, array $a, int $d): WorkflowExecutionContext
                    => $this->traverseDag($n, $c, $w, $a, $d),
                ['ancestors' => $ancestors, 'depth' => $depth]
            );
        }
        $prev = is_array($execContext->nodeOutputs[$nodeId] ?? null) ? $execContext->nodeOutputs[$nodeId] : [];
        $nodeStatus = (string) ($prev['status'] ?? self::STATUS_SUCCESS);
        return $execContext->withNodeOutput($nodeId, array_merge($prev, [
            'node_id' => $nodeId, 'node_type' => $nodeType, 'status' => $nodeStatus,
            'branch_followed' => $branchToFollow,
            'duration_ms' => (int) round((microtime(true) - $nodeStart) * 1000),
            'input_snapshot' => $inputSnapshot, 'output_snapshot' => $this->redactSnapshot($execContext->currentData),
        ]));
    }

    /** @param array<string, mixed> $nodeOutputs */
    private function findFirstFailedNodeError(array $nodeOutputs): ?string {
        foreach ($nodeOutputs as $out) {
            if (is_array($out) && ($out['status'] ?? null) === self::STATUS_FAILED) {
                return (string) ($out['error'] ?? ($out['error_message'] ?? 'Workflow node execution failed.'));
            }
        }
        return null;
    }

    /** @param array<string, mixed> $data @param array<int, bool> $ancestors */
    private function dispatchErrorWorkflowIfConfigured(
        Workflow $failedWf, ?int $recordId, array $data, string $errorMessage,
        PermissionContext $context, array $ancestors = []
    ): void {
        $errWfId = (int) ($this->parser->extractSettings($failedWf)['error_workflow_id'] ?? 0);
        $errWf = ($errWfId > 0 && !isset($ancestors[$errWfId]) && count($ancestors) < self::MAX_SUBWORKFLOW_DEPTH)
            ? $this->workflowRepo->findById($errWfId) : null;
        if ($errWf === null || !$errWf->isActive || $errWf->specialAccess !== 1) { return; }
        $errData = array_merge($data, [
            '_error_message' => $errorMessage, '_failed_workflow_id' => $failedWf->id,
            '_failed_workflow_name' => $failedWf->name,
        ]);
        try {
            $this->runSingleWorkflow(
                $errWf, 'error_trigger', $recordId, $errData, null, $context, $ancestors + [$errWfId => true]
            );
        } catch (Exception $errEx) {
            error_log('Error workflow dispatch failed: ' . $errEx->getMessage());
        }
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function redactSnapshot(array $data): array
    {
        foreach (self::SENSITIVE_SNAPSHOT_KEYS as $key) { unset($data[$key]); }
        return $data;
    }
}
