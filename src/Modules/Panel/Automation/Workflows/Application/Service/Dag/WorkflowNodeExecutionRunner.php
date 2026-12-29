<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Service\Dag;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\WorkflowValidationException;
use App\Modules\Panel\Automation\Workflows\Application\Security\WorkflowOwnerContextResolver;
use App\Modules\Panel\Automation\Workflows\Domain\Exception\WorkflowAbortedException;
use App\Modules\Panel\Automation\Workflows\Domain\Model\Workflow;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionContext;
use App\Modules\Panel\Automation\Workflows\Domain\Repository\WorkflowRepositoryInterface;
use App\Modules\Panel\Automation\Workflows\Domain\Service\WorkflowNodeTypeRegistry;
use Closure;
use Exception;

/**
 * Executes individual workflow DAG nodes with retry/error-branch resilience and bounded sub-workflow recursion.
 */
final readonly class WorkflowNodeExecutionRunner
{
    public const string OUTPUT_2 = 'output_2';
    public const string OUTPUT_ERROR = 'output_error';
    public const int MAX_SUBWORKFLOW_DEPTH = 5;

    public function __construct(
        private WorkflowRepositoryInterface $workflowRepo,
        private WorkflowDagParser $parser,
        private WorkflowConditionEvaluator $conditionEvaluator,
        private WorkflowActionExecutor $actionExecutor,
        private WorkflowOwnerContextResolver $ownerResolver,
    ) {
    }

    /**
     * @param array<string, mixed> $node
     * @param Closure $traverseCallback
     * @param array{ancestors?: array<int, bool>, depth?: int} $traversalState
     */
    public function executeWithResilience(
        string $nodeType,
        array $node,
        WorkflowExecutionContext $execContext,
        Workflow $workflow,
        string &$branchToFollow,
        Closure $traverseCallback,
        array $traversalState = [],
    ): WorkflowExecutionContext {
        $nodeId = (string) ($node['id'] ?? $nodeType);
        $params = is_array($node['data'] ?? null) ? $node['data'] : [];
        $maxRetries = max(0, min(5, (int) ($params['retry_count'] ?? ($params['max_retries'] ?? 0))));
        $onError = (string) ($params['on_error'] ?? 'stop');
        $attempts = 0;

        while (true) {
            $attempts++;
            $attemptBranch = $branchToFollow;
            try {
                $resultCtx = $this->executeNode(
                    $nodeType, $node, $execContext, $workflow, $attemptBranch, $traverseCallback, $traversalState
                );
            } catch (WorkflowValidationException|WorkflowAbortedException $immediateEx) {
                throw $immediateEx;
            } catch (Exception $e) {
                if ($attempts <= $maxRetries) {
                    continue;
                }

                return $this->resolveThrownErrorOutcome(
                    $node, $nodeId, $onError, $attempts, $e, $execContext, $branchToFollow
                );
            }

            $nodeOut = is_array($resultCtx->nodeOutputs[$nodeId] ?? null) ? $resultCtx->nodeOutputs[$nodeId] : [];
            if (($nodeOut['status'] ?? null) !== 'failed') {
                $branchToFollow = $attemptBranch;

                return $resultCtx;
            }
            if ($attempts <= $maxRetries) {
                continue;
            }

            return $this->resolveReturnedFailureOutcome(
                $node, $nodeId, $onError, $attempts, $nodeOut, $resultCtx, $branchToFollow
            );
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param Closure $traverseCallback
     * @param array{ancestors?: array<int, bool>, depth?: int} $traversalState
     */
    private function executeNode(
        string $nodeType,
        array $node,
        WorkflowExecutionContext $execContext,
        Workflow $workflow,
        string &$branchToFollow,
        Closure $traverseCallback,
        array $traversalState,
    ): WorkflowExecutionContext {
        if (WorkflowNodeTypeRegistry::isTrigger($nodeType)) {
            return $execContext;
        }
        if (WorkflowNodeTypeRegistry::isSubWorkflow($nodeType)) {
            $ancestors = $traversalState['ancestors'] ?? [];
            $depth = $traversalState['depth'] ?? 0;

            return $this->executeSubWorkflowNode($node, $execContext, $traverseCallback, $ancestors, $depth);
        }

        return WorkflowNodeTypeRegistry::isCondition($nodeType)
            ? $this->conditionEvaluator->executeConditionNode($nodeType, $node, $execContext, $branchToFollow)
            : $this->actionExecutor->executeActionNode($nodeType, $node, $execContext, $workflow);
    }

    /**
     * @param array<string, mixed> $node
     */
    private function resolveThrownErrorOutcome(
        array $node,
        string $nodeId,
        string $onError,
        int $attempts,
        Exception $e,
        WorkflowExecutionContext $execContext,
        string &$branchToFollow,
    ): WorkflowExecutionContext {
        if ($onError !== 'continue' && $onError !== 'error_branch') {
            throw $e;
        }
        if ($onError === 'error_branch') {
            $branchToFollow = $this->resolveErrorBranchPort($node);
        }
        $errStatus = $onError === 'error_branch' ? 'routed_to_error_branch' : 'continued_on_error';

        return $execContext->withNodeOutput($nodeId, [
            'status'        => $errStatus,
            'error'         => $e->getMessage(),
            'error_message' => $e->getMessage(),
            'attempts'      => $attempts,
        ]);
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $nodeOut
     */
    private function resolveReturnedFailureOutcome(
        array $node,
        string $nodeId,
        string $onError,
        int $attempts,
        array $nodeOut,
        WorkflowExecutionContext $resultCtx,
        string &$branchToFollow,
    ): WorkflowExecutionContext {
        $errMsg = (string) ($nodeOut['error'] ?? ($nodeOut['error_message'] ?? 'Workflow node execution failed.'));
        if ($onError !== 'continue' && $onError !== 'error_branch') {
            return $resultCtx->withNodeOutput($nodeId, array_merge($nodeOut, [
                'status'        => 'failed',
                'error'         => $errMsg,
                'error_message' => $errMsg,
                'attempts'      => $attempts,
            ]));
        }
        if ($onError === 'error_branch') {
            $branchToFollow = $this->resolveErrorBranchPort($node);
        }
        $errStatus = $onError === 'error_branch' ? 'routed_to_error_branch' : 'continued_on_error';

        return $resultCtx->withNodeOutput($nodeId, array_merge($nodeOut, [
            'status'        => $errStatus,
            'error'         => $errMsg,
            'error_message' => $errMsg,
            'attempts'      => $attempts,
        ]));
    }

    /**
     * @param array<string, mixed> $node
     */
    private function resolveErrorBranchPort(array $node): string
    {
        $outputs = is_array($node['outputs'] ?? null) ? $node['outputs'] : [];
        if (!empty($outputs[self::OUTPUT_ERROR]['connections'])) {
            return self::OUTPUT_ERROR;
        }
        if (!empty($outputs[self::OUTPUT_2]['connections'])) {
            return self::OUTPUT_2;
        }

        return isset($outputs[self::OUTPUT_ERROR]) ? self::OUTPUT_ERROR : self::OUTPUT_2;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<int, bool> $ancestors
     * @param Closure $traverseCallback
     */
    private function executeSubWorkflowNode(
        array $node,
        WorkflowExecutionContext $execContext,
        Closure $traverseCallback,
        array $ancestors,
        int $depth,
    ): WorkflowExecutionContext {
        $nodeId = (string) ($node['id'] ?? 'sub_workflow');
        $subId = (int) ($node['data']['sub_workflow_id'] ?? 0);
        $subWf = ($subId > 0 && !isset($ancestors[$subId]) && $depth < self::MAX_SUBWORKFLOW_DEPTH)
            ? $this->workflowRepo->findById($subId)
            : null;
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
            $execContext->runId . '_sub_' . $subId,
            $subId,
            'sub_workflow',
            $subWf->targetModule,
            $execContext->recordId,
            $execContext->currentData,
            $execContext->previousSnapshot,
            $subWf->owner,
            [],
            $execContext->dryRun
        );
        if ($subNodes !== []) {
            $subCtx = $traverseCallback($subNodes, $subCtx, $subWf, $ancestors + [$subId => true], $depth + 1);
        }

        return $execContext->withCurrentData($subCtx->currentData)->withNodeOutput($nodeId, [
            'status' => 'success', 'sub_workflow_id' => $subId, 'target_payload' => $subCtx->currentData,
        ]);
    }
}
