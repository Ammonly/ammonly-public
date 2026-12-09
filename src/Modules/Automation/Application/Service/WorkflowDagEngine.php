<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Automation\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\{
    Exception\WorkflowValidationException, Model\PermissionContext, Service\WorkflowEngineInterface
};
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Automation\Application\Security\{WorkflowGraphDefinitionGuard, WorkflowOwnerContextResolver};
use App\Modules\Automation\Application\Service\Dag\{
    WorkflowActionExecutor, WorkflowConditionEvaluator, WorkflowDagParser
};
use App\Modules\Automation\Domain\{
    Exception\WorkflowAbortedException, Model\Workflow,
    Model\WorkflowExecutionContext, Repository\WorkflowRepositoryInterface
};
use Closure;
use Exception;
use PDO;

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
        'password', 'password_hash', 'mfa_secret', 'mfa_recovery_codes',
        'api_key_hash', 'token_hash', 'secret', 'client_secret', 'smtp_password',
    ];

    private string $tablePrefix;
    private WorkflowDagParser $parser;
    private WorkflowConditionEvaluator $conditionEvaluator;
    private WorkflowActionExecutor $actionExecutor;
    private WorkflowOwnerContextResolver $ownerResolver;

    public function __construct(
        private WorkflowRepositoryInterface $workflowRepo,
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?WorkflowDagParser $parser = null,
        ?WorkflowConditionEvaluator $conditionEvaluator = null,
        ?WorkflowActionExecutor $actionExecutor = null,
        ?WorkflowOwnerContextResolver $ownerResolver = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->parser = $parser ?? new WorkflowDagParser();
        $this->conditionEvaluator = $conditionEvaluator
            ?? new WorkflowConditionEvaluator($this->pdo, $this->tablePrefix);
        $this->actionExecutor = $actionExecutor ?? new WorkflowActionExecutor($this->pdo, $this->tablePrefix);
        $this->ownerResolver = $ownerResolver ?? new WorkflowOwnerContextResolver($this->pdo, $this->tablePrefix);
    }

    /** {@inheritdoc} */
    public function executeBeforeHook(
        string $moduleName, string $triggerType, array $data, ?array $snapshot, PermissionContext $context
    ): array {
        $recordIdRaw = $snapshot['id'] ?? $data['id'] ?? null;
        $recordId = $recordIdRaw !== null ? (int) $recordIdRaw : null;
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

    /** @param array<string, mixed> $inputData @param (Closure(string, string): void)|null $stepObserver */
    public function executeOnDemand(
        Workflow $workflow, ?int $recordId, array $inputData,
        PermissionContext $context, ?Closure $stepObserver = null, bool $dryRun = false
    ): array {
        if ($this->ownerResolver->resolveOwnerContext($workflow) === null) {
            return [
                'record_id' => $recordId, 'status' => self::STATUS_BLOCKED,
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
        return [
            'record_id' => $recordId, 'input_data' => $this->redactSnapshot($inputData),
            'final_data' => $this->redactSnapshot($execContext->currentData),
            'node_executions' => $execContext->nodeOutputs, 'health_check' => $this->parser->validateGraph($workflow),
        ];
    }

    /** @param array<string, mixed> $historicalRun @return array<string, mixed> */
    public function replayWorkflowRun(Workflow $workflow, array $historicalRun, PermissionContext $context): array
    {
        $decoded = $this->decodeContextSnapshot($historicalRun['context_snapshot'] ?? null);
        $recordId = isset($historicalRun['record_id']) ? (int) $historicalRun['record_id'] : null;
        $inputData = is_array($decoded['input_data'] ?? null)
            ? $decoded['input_data'] : ['status' => 'replayed', 'special_access' => 1];
        $startTime = microtime(true);
        $wfId = (int) $workflow->id;
        $trace = $this->executeOnDemand($workflow, $recordId, $inputData, $context);
        $trace['replayed_from'] = $historicalRun['id'] ?? null;
        $ms = (int) round((microtime(true) - $startTime) * 1000);
        $this->workflowRepo->recordRun($wfId, $recordId, 'replay', self::STATUS_SUCCESS, $ms, null, $trace);
        $this->workflowRepo->incrementRuns($wfId);

        return $trace;
    }

    private function shouldSkipExecution(Workflow $workflow, ?int $recordId): bool
    {
        return $workflow->executionFrequency === 'once_per_record'
            && $recordId !== null
            && $this->workflowRepo->hasRunForRecord((int) $workflow->id, $recordId);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $snapshot
     * @param array<int, bool> $errorAncestors
     */
    private function runSingleWorkflow(
        Workflow $workflow, string $triggerType, ?int $recordId,
        array $data, ?array $snapshot, PermissionContext $context, array $errorAncestors = []
    ): array {
        $wfId = (int) $workflow->id;
        if ($this->ownerResolver->resolveOwnerContext($workflow) === null) {
            $this->workflowRepo->recordRun(
                $wfId, $recordId, $triggerType, self::STATUS_BLOCKED, 0, 'Workflow owner is missing or inactive.'
            );
            return $data;
        }
        $startTime = microtime(true);
        $execContext = new WorkflowExecutionContext(
            bin2hex(random_bytes(8)), $wfId, $triggerType, $workflow->targetModule,
            $recordId, $data, $snapshot, $workflow->owner
        );
        $nodes = $this->parser->parseGraphNodes($workflow);
        if ($nodes === []) { return $data; }
        $ancestors = $wfId > 0 ? ($errorAncestors + [$wfId => true]) : $errorAncestors;
        try {
            $execContext = $this->traverseDag($nodes, $execContext, $workflow, $ancestors, 0);
            $ms = (int) round((microtime(true) - $startTime) * 1000);
            $snap = [
                'record_id' => $recordId, 'input_data' => $this->redactSnapshot($data),
                'final_data' => $this->redactSnapshot($execContext->currentData),
                'node_executions' => $execContext->nodeOutputs,
            ];
            $this->workflowRepo->recordRun($wfId, $recordId, $triggerType, self::STATUS_SUCCESS, $ms, null, $snap);
            $this->workflowRepo->incrementRuns($wfId);
            return $execContext->currentData;
        } catch (WorkflowValidationException $e) {
            $ms = (int) round((microtime(true) - $startTime) * 1000);
            $this->workflowRepo->recordRun($wfId, $recordId, $triggerType, self::STATUS_BLOCKED, $ms, $e->getMessage());
            throw $e;
        } catch (WorkflowAbortedException $abortEx) {
            throw $abortEx;
        } catch (Exception $e) {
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
            $node = $nodes[$nodeId];
            $node['id'] = (string) ($node['id'] ?? $nodeId);
            $nodeType = (string) ($node['name'] ?? ($node['data']['node_type'] ?? ''));
            if ($stepObserver !== null) { $stepObserver($nodeId, $nodeType); }
            $nodeStart = microtime(true);
            $inputSnapshot = $this->redactSnapshot($execContext->currentData);
            $branchToFollow = self::OUTPUT_1;
            if (isset($pinData[$nodeId]) && is_array($pinData[$nodeId]) && $pinData[$nodeId] !== []) {
                $safePin = WorkflowGraphDefinitionGuard::sanitizePinPayload($pinData[$nodeId]) ?? [];
                $execContext = $execContext->withCurrentData(array_merge($execContext->currentData, $safePin))
                    ->withNodeOutput($nodeId, [
                        'status' => 'pinned', 'pinned_data_used' => true, 'target_payload' => $safePin,
                    ]);
            } else {
                $execContext = $this->executeNodeWithResilience(
                    $nodeType, $node, $execContext, $workflow, $branchToFollow, $ancestors, $depth
                );
            }
            $prev = is_array($execContext->nodeOutputs[$nodeId] ?? null) ? $execContext->nodeOutputs[$nodeId] : [];
            $execContext = $execContext->withNodeOutput($nodeId, array_merge($prev, [
                'node_id' => $nodeId, 'node_type' => $nodeType,
                'status' => (string) ($prev['status'] ?? self::STATUS_SUCCESS), 'branch_followed' => $branchToFollow,
                'duration_ms' => (int) round((microtime(true) - $nodeStart) * 1000),
                'input_snapshot' => $inputSnapshot,
                'output_snapshot' => $this->redactSnapshot($execContext->currentData),
            ]));
            $this->parser->enqueueNextNodes($node, $branchToFollow, $visited, $queue);
        }

        return $execContext;
    }

    /** @return array<string, mixed> */
    private function decodeContextSnapshot(mixed $raw): array
    {
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, mixed> $node @param array<int, bool> $ancestors */
    private function executeNodeWithResilience(
        string $nodeType, array $node, WorkflowExecutionContext $execContext,
        Workflow $workflow, string &$branchToFollow, array $ancestors = [], int $depth = 0
    ): WorkflowExecutionContext {
        $params = is_array($node['data'] ?? null) ? $node['data'] : [];
        $maxRetries = max(0, min(5, (int) ($params['retry_count'] ?? ($params['max_retries'] ?? 0))));
        $onError = (string) ($params['on_error'] ?? 'stop');
        $attempts = 0;
        while (true) {
            $attempts++;
            try {
                return $this->executeNode(
                    $nodeType, $node, $execContext, $workflow, $branchToFollow, $ancestors, $depth
                );
            } catch (WorkflowValidationException|WorkflowAbortedException $immediateEx) {
                throw $immediateEx;
            } catch (Exception $e) {
                if ($attempts <= $maxRetries) {
                    continue;
                }

                return $this->resolveNodeErrorOutcome($node, $onError, $attempts, $e, $execContext, $branchToFollow);
            }
        }
    }

    /** @param array<string, mixed> $node */
    private function resolveNodeErrorOutcome(
        array $node, string $onError, int $attempts, Exception $e,
        WorkflowExecutionContext $execContext, string &$branchToFollow
    ): WorkflowExecutionContext {
        if ($onError !== 'continue' && $onError !== 'error_branch') {
            throw $e;
        }
        if ($onError === 'error_branch') {
            $outputs = is_array($node['outputs'] ?? null) ? $node['outputs'] : [];
            $branchToFollow = isset($outputs[self::OUTPUT_ERROR]) ? self::OUTPUT_ERROR : self::OUTPUT_2;
        }
        $errStatus = $onError === 'error_branch' ? 'routed_to_error_branch' : 'continued_on_error';

        return $execContext->withNodeOutput((string) ($node['id'] ?? ''), [
            'status' => $errStatus, 'error_message' => $e->getMessage(), 'attempts' => $attempts,
        ]);
    }

    /** @param array<string, mixed> $node @param array<int, bool> $ancestors */
    private function executeNode(
        string $nodeType, array $node, WorkflowExecutionContext $execContext,
        Workflow $workflow, string &$branchToFollow, array $ancestors = [], int $depth = 0
    ): WorkflowExecutionContext {
        if ($nodeType === 'action_execute_workflow' || $nodeType === 'node_sub_workflow') {
            return $this->executeSubWorkflowNode($node, $execContext, $ancestors, $depth);
        }
        if (str_contains($nodeType, 'condition') || $nodeType === 'condition_if' || $nodeType === 'node_switch') {
            return $this->conditionEvaluator->executeConditionNode($nodeType, $node, $execContext, $branchToFollow);
        }

        return $this->actionExecutor->executeActionNode($nodeType, $node, $execContext, $workflow);
    }

    /** @param array<string, mixed> $node @param array<int, bool> $ancestors */
    private function executeSubWorkflowNode(
        array $node, WorkflowExecutionContext $execContext, array $ancestors, int $depth
    ): WorkflowExecutionContext {
        $nodeId = (string) ($node['id'] ?? 'sub_workflow');
        $subId = (int) ($node['data']['sub_workflow_id'] ?? 0);
        if ($subId <= 0 || isset($ancestors[$subId]) || $depth >= self::MAX_SUBWORKFLOW_DEPTH) {
            return $execContext->withNodeOutput($nodeId, ['status' => 'skipped', 'sub_workflow_id' => $subId]);
        }
        $subWf = $this->workflowRepo->findById($subId);
        if (
            $subWf === null
            || !$subWf->isActive
            || $subWf->specialAccess !== 1
            || $this->ownerResolver->resolveOwnerContext($subWf) === null
        ) {
            return $execContext->withNodeOutput($nodeId, ['status' => 'skipped', 'sub_workflow_id' => $subId]);
        }
        $subNodes = $this->parser->parseGraphNodes($subWf);
        $subCtx = new WorkflowExecutionContext(
            $execContext->runId . '_sub_' . $subId, $subId, 'sub_workflow', $subWf->targetModule,
            $execContext->recordId, $execContext->currentData, $execContext->previousSnapshot,
            $subWf->owner, [], $execContext->dryRun
        );
        if ($subNodes !== []) {
            $subCtx = $this->traverseDag($subNodes, $subCtx, $subWf, $ancestors + [$subId => true], $depth + 1);
        }

        return $execContext->withCurrentData($subCtx->currentData)->withNodeOutput($nodeId, [
            'status' => 'success', 'sub_workflow_id' => $subId, 'target_payload' => $subCtx->currentData,
        ]);
    }

    /** @param array<string, mixed> $data @param array<int, bool> $ancestors */
    private function dispatchErrorWorkflowIfConfigured(
        Workflow $failedWf, ?int $recordId, array $data, string $errorMessage,
        PermissionContext $context, array $ancestors = []
    ): void {
        $errWfId = (int) ($this->parser->extractSettings($failedWf)['error_workflow_id'] ?? 0);
        if ($errWfId <= 0 || isset($ancestors[$errWfId]) || count($ancestors) >= self::MAX_SUBWORKFLOW_DEPTH) {
            return;
        }
        $errWf = $this->workflowRepo->findById($errWfId);
        if ($errWf === null || !$errWf->isActive || $errWf->specialAccess !== 1) {
            return;
        }
        $errData = array_merge($data, [
            '_error_message' => $errorMessage, '_failed_workflow_id' => $failedWf->id,
            '_failed_workflow_name' => $failedWf->name,
        ]);
        try {
            $this->runSingleWorkflow(
                $errWf, 'error_trigger', $recordId, $errData,
                null, $context, $ancestors + [$errWfId => true]
            );
        } catch (Exception $errEx) {
            error_log('Error workflow dispatch failed: ' . $errEx->getMessage());
        }
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function redactSnapshot(array $data): array
    {
        foreach (self::SENSITIVE_SNAPSHOT_KEYS as $key) {
            unset($data[$key]);
        }

        return $data;
    }
}
