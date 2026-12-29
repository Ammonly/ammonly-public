<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Service\Dag;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Workflows\Domain\Model\Workflow;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionContext;

/**
 * n8n-Inspired Data Transformation & Flow Control Action Handler.
 *
 * Implements:
 * - `action_edit_fields` / `node_set`: Multi-field assignment with expressions, `remove_fields`, and `keep_only_set`
 * - `action_merge_branches` / `node_merge`: Combines outputs from multiple upstream DAG nodes
 * - `action_split_batches` / `node_split_in_batches`: Splits collection fields into deterministic batches
 * - `action_code_transform` / `node_code`: Safe declarative field renaming, picking, and SHA-256 hashing
 *
 * @package App\Modules\Panel\Automation\Workflows\Application\Service\Dag
 */
final readonly class WorkflowDataTransformActionHandler
{
    private WorkflowExpressionResolver $expressionResolver;

    public function __construct(?WorkflowExpressionResolver $expressionResolver = null)
    {
        $this->expressionResolver = $expressionResolver ?? new WorkflowExpressionResolver();
    }

    /**
     * Executes n8n "Edit Fields (Set)" node (`action_edit_fields` / `node_set`).
     *
     * @param array<string, mixed> $params
     */
    public function executeEditFields(
        string                   $nodeId,
        array                    $params,
        WorkflowExecutionContext $execContext,
        ?Workflow                $workflow = null
    ): WorkflowExecutionContext {
        $keepOnlySet = !empty($params['keep_only_set']);
        $current = $keepOnlySet
            ? array_intersect_key($execContext->currentData, ['id' => true])
            : $execContext->currentData;

        $fieldsMap = $this->resolveFieldsMap($params);

        $appliedDiff = [];
        foreach ($fieldsMap as $k => $v) {
            if (is_array($v) && isset($v['field'])) {
                $fieldKey = (string) $v['field'];
                $rawVal = $v['value'] ?? null;
            } else {
                $fieldKey = (string) $k;
                $rawVal = $v;
            }
            if (
                $fieldKey === ''
                || preg_match('/^[a-z0-9_]+$/i', $fieldKey) !== 1
                || self::isProtectedField($fieldKey)
            ) {
                continue;
            }
            $previousVal = $execContext->currentData[$fieldKey] ?? null;
            $resolvedVal = $this->expressionResolver->resolveValue($rawVal, $execContext, $workflow);
            $current[$fieldKey] = $resolvedVal;
            $appliedDiff[$fieldKey] = [
                'from'         => $previousVal,
                'to'           => $resolvedVal,
                'target_field' => $fieldKey,
                'transform'    => 'edit_fields_set',
            ];
        }

        $removeFields = is_array($params['remove_fields'] ?? null) ? $params['remove_fields'] : [];
        foreach ($removeFields as $rmField) {
            unset($current[(string) $rmField]);
        }

        $keepFlag = $keepOnlySet ? 'true' : 'false';
        $detailMsg = sprintf('Assigned %d field(s) (keep_only_set=%s).', count($appliedDiff), $keepFlag);

        return $execContext
            ->withCurrentData($current)
            ->withNodeOutput($nodeId, [
                'node_type'          => 'action_edit_fields',
                'status'             => 'success',
                'mapped_fields_diff' => $appliedDiff,
                'steps_executed'     => [[
                    'step'   => 'edit_fields_set',
                    'status' => 'completed',
                    'detail' => $detailMsg,
                ]],
            ]);
    }

    /**
     * Executes n8n "Merge" node (`action_merge_branches` / `node_merge`).
     *
     * @param array<string, mixed> $params
     */
    public function executeMergeBranches(
        string                   $nodeId,
        array                    $params,
        WorkflowExecutionContext $execContext
    ): WorkflowExecutionContext {
        $mode = (string) ($params['mode'] ?? 'combine');
        $sourceNodes = is_array($params['source_nodes'] ?? null)
            ? array_map('strval', $params['source_nodes'])
            : array_keys($execContext->nodeOutputs);

        $mergedPayloads = $this->collectUpstreamPayloads($nodeId, $sourceNodes, $execContext->nodeOutputs);
        $current = $this->applyMergeMode($mode, $execContext->currentData, $mergedPayloads);

        $mergeMsg = sprintf('Merged %d upstream branch(es) using mode "%s".', count($mergedPayloads), $mode);

        return $execContext
            ->withCurrentData($current)
            ->withNodeOutput($nodeId, [
                'node_type'      => 'action_merge_branches',
                'status'         => 'success',
                'steps_executed' => [[
                    'step'   => 'merge_branches',
                    'status' => 'completed',
                    'detail' => $mergeMsg,
                ]],
            ]);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<int|string, mixed>
     */
    private function resolveFieldsMap(array $params): array
    {
        if (is_array($params['fields'] ?? null)) {
            return $params['fields'];
        }

        return is_array($params['assignments'] ?? null) ? $params['assignments'] : [];
    }

    /**
     * @param list<string>         $sourceNodes
     * @param array<string, mixed> $nodeOutputs
     * @return array<string, array<string, mixed>>
     */
    private function collectUpstreamPayloads(string $nodeId, array $sourceNodes, array $nodeOutputs): array
    {
        $mergedPayloads = [];
        foreach ($sourceNodes as $srcNodeId) {
            $out = $srcNodeId !== $nodeId ? ($nodeOutputs[$srcNodeId] ?? null) : null;
            if (!is_array($out)) {
                continue;
            }
            $payload = $this->extractBranchPayload($out);
            if ($payload !== []) {
                $mergedPayloads[$srcNodeId] = $payload;
            }
        }

        return $mergedPayloads;
    }

    /**
     * @param array<string, mixed> $out
     * @return array<string, mixed>
     */
    private function extractBranchPayload(array $out): array
    {
        if (is_array($out['target_payload'] ?? null)) {
            return $out['target_payload'];
        }

        return is_array($out['output_snapshot'] ?? null) ? $out['output_snapshot'] : [];
    }

    /**
     * @param array<string, mixed>                $current
     * @param array<string, array<string, mixed>> $mergedPayloads
     * @return array<string, mixed>
     */
    private function applyMergeMode(string $mode, array $current, array $mergedPayloads): array
    {
        if ($mode === 'keep_first' && $mergedPayloads !== []) {
            $first = self::stripProtectedKeys(reset($mergedPayloads));

            return array_merge($current, $first);
        }
        if ($mode === 'append_summary') {
            $current['_merged_branches'] = $mergedPayloads;

            return $current;
        }
        foreach ($mergedPayloads as $payload) {
            $current = array_merge($current, self::stripProtectedKeys($payload));
        }

        return $current;
    }

    /**
     * Executes n8n "Split In Batches / Loop" node (`action_split_batches` / `node_split_in_batches`).
     *
     * @param array<string, mixed> $params
     */
    public function executeSplitBatches(
        string                   $nodeId,
        array                    $params,
        WorkflowExecutionContext $execContext
    ): WorkflowExecutionContext {
        $sourceField = (string) ($params['source_field'] ?? 'co_owners');
        $batchSize = max(1, (int) ($params['batch_size'] ?? 10));
        $rawItems = $execContext->currentData[$sourceField] ?? [];

        if (is_string($rawItems)) {
            $decoded = json_decode($rawItems, true);
            $items = is_array($decoded)
                ? array_values($decoded)
                : array_filter(array_map('trim', explode(',', $rawItems)));
        } elseif (is_array($rawItems)) {
            $items = array_values($rawItems);
        } else {
            $items = [$rawItems];
        }

        $batches = $items !== [] ? array_chunk($items, $batchSize) : [];
        $current = $execContext->currentData;
        $current['_batch_meta'] = [
            'source_field' => $sourceField,
            'total_items'  => count($items),
            'batch_size'   => $batchSize,
            'batch_count'  => count($batches),
            'batches'      => $batches,
        ];

        return $execContext
            ->withCurrentData($current)
            ->withNodeOutput($nodeId, [
                'node_type'      => 'action_split_batches',
                'status'         => 'success',
                'steps_executed' => [[
                    'step'   => 'split_in_batches',
                    'status' => 'completed',
                    'detail' => sprintf(
                        'Split %d item(s) from "%s" into %d batch(es) of max %d.',
                        count($items),
                        $sourceField,
                        count($batches),
                        $batchSize
                    ),
                ]],
            ]);
    }

    /**
     * Executes n8n declarative "Code / Transform" node (`action_code_transform` / `node_code`).
     *
     * @param array<string, mixed> $params
     */
    public function executeCodeTransform(
        string                   $nodeId,
        array                    $params,
        WorkflowExecutionContext $execContext,
        ?Workflow                $workflow = null
    ): WorkflowExecutionContext {
        $renameMap = is_array($params['rename_fields'] ?? null) ? $params['rename_fields'] : [];
        $current = $this->applyFieldRenames($execContext->currentData, $renameMap);

        $computed = is_array($params['computed_fields'] ?? null) ? $params['computed_fields'] : [];
        foreach ($computed as $targetKey => $expr) {
            if (is_string($targetKey) && $targetKey !== '' && !self::isProtectedField($targetKey)) {
                $current[$targetKey] = $this->expressionResolver->resolveValue($expr, $execContext, $workflow);
            }
        }

        if (!empty($params['compute_checksum'])) {
            $copy = $current;
            ksort($copy);
            $current['_payload_sha256'] = hash('sha256', (string) json_encode($copy));
        }

        return $execContext
            ->withCurrentData($current)
            ->withNodeOutput($nodeId, [
                'node_type'      => 'action_code_transform',
                'status'         => 'success',
                'steps_executed' => [[
                    'step'   => 'declarative_code_transform',
                    'status' => 'completed',
                    'detail' => sprintf(
                        'Transformed payload (%d renamed, %d computed).',
                        count($renameMap),
                        count($computed)
                    ),
                ]],
            ]);
    }

    /**
     * @param array<string, mixed> $current
     * @param array<mixed, mixed>  $renameMap
     * @return array<string, mixed>
     */
    private function applyFieldRenames(array $current, array $renameMap): array
    {
        foreach ($renameMap as $from => $to) {
            $fromKey = (string) $from;
            $toKey = (string) $to;
            if (
                $fromKey === ''
                || $toKey === ''
                || self::isProtectedField($toKey)
                || !array_key_exists($fromKey, $current)
            ) {
                continue;
            }
            $current[$toKey] = $current[$fromKey];
            if ($fromKey !== $toKey && !self::isProtectedField($fromKey)) {
                unset($current[$fromKey]);
            }
        }

        return $current;
    }

    private static function isProtectedField(string $fieldKey): bool
    {
        return in_array(strtolower(trim($fieldKey)), WorkflowActionExecutor::PROTECTED_COLUMNS, true);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function stripProtectedKeys(array $payload): array
    {
        foreach (array_keys($payload) as $key) {
            if (self::isProtectedField((string) $key)) {
                unset($payload[$key]);
            }
        }

        return $payload;
    }
}
