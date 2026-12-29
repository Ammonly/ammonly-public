<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Checklist\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\SyncConditionEvaluator;
use App\Modules\Panel\Automation\Checklist\Domain\Model\ChecklistEnforcementMode;
use App\Modules\Panel\Automation\Checklist\Domain\Model\ChecklistItemDefinition;
use App\Modules\Panel\Automation\Checklist\Domain\Model\ChecklistRelationRecord;

/**
 * Evaluates visibility, field completion rules, prerequisite locks, and parent-child rollups
 * for configured Checklist item definitions.
 *
 * @package App\Modules\Panel\Automation\Checklist\Application\Service
 */
final readonly class ChecklistItemStateAssembler
{
    private SyncConditionEvaluator $conditionEvaluator;

    public function __construct(?SyncConditionEvaluator $conditionEvaluator = null)
    {
        $this->conditionEvaluator = $conditionEvaluator ?? new SyncConditionEvaluator();
    }

    /**
     * @param list<ChecklistItemDefinition> $items
     * @param array<string, mixed>          $recordData
     * @return list<ChecklistItemDefinition>
     */
    public function filterVisibleItems(array $items, array $recordData): array
    {
        $visible = [];
        foreach ($items as $item) {
            if ($this->conditionEvaluator->evaluate($recordData, $item->visibilityConditions)) {
                $visible[] = $item;
            }
        }

        return $visible;
    }

    /**
     * @param list<ChecklistItemDefinition>       $visibleItems
     * @param array<int, ChecklistRelationRecord> $relationsByChkId
     * @param array<string, mixed>                $recordData
     * @param array<string, string>               $fieldLabels
     * @return list<array<string, mixed>>
     */
    public function assembleItems(
        array $visibleItems,
        array $relationsByChkId,
        array $recordData,
        array $fieldLabels = []
    ): array {
        [$itemsById, $childCounts] = $this->indexAndCountChildren($visibleItems, $relationsByChkId);
        $ordered = $this->orderParentAndChildren($visibleItems, $itemsById);

        $evaluated = [];
        foreach ($ordered as $item) {
            $evaluated[] = $this->buildSingleItemState(
                $item,
                $itemsById,
                $relationsByChkId,
                $childCounts[$item->id] ?? ['total' => 0, 'done' => 0, 'req_pending' => 0],
                $recordData,
                $fieldLabels
            );
        }

        return $evaluated;
    }

    /**
     * Checks whether a single item's `completion_conditions` pass and returns human-readable blockers.
     *
     * @param array<string, mixed>  $recordData
     * @param array<string, string> $fieldLabels
     * @return list<string>
     */
    public function describeUnmetCompletionConditions(
        ChecklistItemDefinition $item,
        array $recordData,
        array $fieldLabels = []
    ): array {
        $cond = $item->completionConditions;
        if ($cond === null || $this->conditionEvaluator->evaluate($recordData, $cond)) {
            return [];
        }

        $normalized = $this->conditionEvaluator->normalizeCriteria($cond);
        $missing = [];
        foreach ($normalized['rules'] as $rule) {
            if (!$this->conditionEvaluator->evaluate($recordData, ['logic' => 'AND', 'rules' => [$rule]])) {
                $missing[] = $this->formatRuleDescription($rule, $fieldLabels);
            }
        }

        return $missing !== [] ? $missing : ['Record field conditions are not satisfied yet.'];
    }

    /**
     * @param list<ChecklistItemDefinition>       $visibleItems
     * @param array<int, ChecklistRelationRecord> $relationsByChkId
     * @return array{
     *     0: array<int, ChecklistItemDefinition>,
     *     1: array<int, array{total: int, done: int, req_pending: int}>
     * }
     */
    private function indexAndCountChildren(array $visibleItems, array $relationsByChkId): array
    {
        $itemsById = [];
        $childCounts = [];
        foreach ($visibleItems as $item) {
            $itemsById[$item->id] = $item;
            if ($item->parentId !== null) {
                $done = isset($relationsByChkId[$item->id]) && $relationsByChkId[$item->id]->isCompleted;
                $isReqPending = !$done && $item->enforcementMode === ChecklistEnforcementMode::HardBlock;
                $prev = $childCounts[$item->parentId] ?? ['total' => 0, 'done' => 0, 'req_pending' => 0];
                $childCounts[$item->parentId] = [
                    'total'       => $prev['total'] + 1,
                    'done'        => $prev['done'] + ($done ? 1 : 0),
                    'req_pending' => $prev['req_pending'] + ($isReqPending ? 1 : 0),
                ];
            }
        }

        return [$itemsById, $childCounts];
    }

    /**
     * @param array<int, ChecklistItemDefinition>               $itemsById
     * @param array<int, ChecklistRelationRecord>               $relationsByChkId
     * @param array{total: int, done: int, req_pending: int}    $childStat
     * @param array<string, mixed>                              $recordData
     * @param array<string, string>                             $fieldLabels
     * @return array<string, mixed>
     */
    private function buildSingleItemState(
        ChecklistItemDefinition $item,
        array $itemsById,
        array $relationsByChkId,
        array $childStat,
        array $recordData,
        array $fieldLabels
    ): array {
        $rel = $relationsByChkId[$item->id] ?? null;
        $isCompleted = $rel !== null && $rel->isCompleted;
        $prereq = $item->dependsOnId !== null ? ($itemsById[$item->dependsOnId] ?? null) : null;
        $prereqDone = $prereq === null
            || (isset($relationsByChkId[$prereq->id]) && $relationsByChkId[$prereq->id]->isCompleted);
        $unmetFields = $this->describeUnmetCompletionConditions($item, $recordData, $fieldLabels);
        $hasVisibleParent = $item->parentId !== null && isset($itemsById[$item->parentId]);
        $reqSubtasks = $childStat['req_pending'];

        return [
            'id'                       => $item->id,
            'task_code'                => $item->taskCode,
            'name'                     => $item->name,
            'stage_value'              => $item->stageValue,
            'parent_id'                => $hasVisibleParent ? $item->parentId : null,
            'depth'                    => $hasVisibleParent ? 1 : 0,
            'depends_on_id'            => $item->dependsOnId,
            'enforcement_mode'         => $item->enforcementMode->value,
            'is_required'              => $item->enforcementMode === ChecklistEnforcementMode::HardBlock,
            'is_warning'               => $item->enforcementMode === ChecklistEnforcementMode::SoftWarning,
            'weight'                   => $item->weight,
            'sort_order'               => $item->sortOrder,
            'hint_text'                => $item->hintText,
            'stage_hint_text'          => $item->stageHintText,
            'is_completed'             => $isCompleted,
            'was_revoked'              => $rel !== null && !$isCompleted && $rel->revokedAt !== null,
            'has_relation'             => $rel !== null,
            'completion_note'          => $rel?->completionNote,
            'completed_by_name'        => $rel?->completedByName,
            'completed_at'             => $rel?->completedAt,
            'revoked_by_name'          => $rel?->revokedByName,
            'revoked_at'               => $rel?->revokedAt,
            'locked_by_task_id'        => !$prereqDone && $prereq !== null ? $prereq->id : null,
            'locked_by_task_name'      => !$prereqDone && $prereq !== null ? $prereq->name : null,
            'locked_by_subtasks_count' => $reqSubtasks,
            'missing_conditions'       => $unmetFields,
            'can_complete'             => $prereqDone && $unmetFields === [] && $reqSubtasks === 0,
            'children_total'           => $childStat['total'],
            'children_completed'       => $childStat['done'],
        ];
    }

    /**
     * @param list<ChecklistItemDefinition>       $visibleItems
     * @param array<int, ChecklistItemDefinition> $itemsById
     * @return list<ChecklistItemDefinition>
     */
    private function orderParentAndChildren(array $visibleItems, array $itemsById): array
    {
        $childrenByParent = [];
        $roots = [];
        foreach ($visibleItems as $item) {
            if ($item->parentId !== null && isset($itemsById[$item->parentId])) {
                $childrenByParent[$item->parentId][] = $item;
            } else {
                $roots[] = $item;
            }
        }

        $result = [];
        foreach ($roots as $root) {
            $result[] = $root;
            foreach ($childrenByParent[$root->id] ?? [] as $child) {
                $result[] = $child;
            }
        }

        return $result;
    }

    /**
     * @param array{field: string, operator: string, value: mixed} $rule
     * @param array<string, string>                                $fieldLabels
     */
    private function formatRuleDescription(array $rule, array $fieldLabels): string
    {
        $field = $rule['field'];
        $label = $fieldLabels[$field] ?? ucfirst(str_replace('_', ' ', $field));
        $valStr = is_array($rule['value']) ? implode(', ', $rule['value']) : (string) $rule['value'];

        return match (strtolower($rule['operator'])) {
            'is_not_null', 'not_empty' => sprintf('"%s" must be filled in.', $label),
            'is_null', 'empty'         => sprintf('"%s" must be empty.', $label),
            'equals', '='              => sprintf('"%s" must equal "%s".', $label, $valStr),
            'not_equals', '!='         => sprintf('"%s" must not equal "%s".', $label, $valStr),
            'greater_than', '>'        => sprintf('"%s" must be > %s.', $label, $valStr),
            'greater_or_equal', '>='   => sprintf('"%s" must be >= %s.', $label, $valStr),
            'less_than', '<'           => sprintf('"%s" must be < %s.', $label, $valStr),
            'less_or_equal', '<='      => sprintf('"%s" must be <= %s.', $label, $valStr),
            default                    => sprintf('"%s" (%s %s).', $label, $rule['operator'], $valStr),
        };
    }

    /**
     * @param list<array<string, mixed>> $evaluatedItems
     * @param list<array<string, mixed>> $stagesPayload
     * @return array<string, int>
     */
    public function calculateOverallProgress(array $evaluatedItems, array $stagesPayload): array
    {
        $doneCount = 0;
        $totalWeight = 0;
        $doneWeight = 0;
        $reqTotal = 0;
        foreach ($evaluatedItems as $it) {
            $w = max(1, (int) ($it['weight'] ?? 10));
            $totalWeight += $w;
            if (!empty($it['is_completed'])) {
                $doneCount++;
                $doneWeight += $w;
            } elseif (!empty($it['is_required'])) {
                $reqTotal++;
            }
        }

        $reqCurrent = 0;
        $reqUpToCurrent = 0;
        foreach ($stagesPayload as $st) {
            $rem = (int) ($st['required_remaining_count'] ?? 0);
            if (!empty($st['is_current'])) {
                $reqCurrent += $rem;
                $reqUpToCurrent += $rem;
            } elseif (!empty($st['is_past'])) {
                $reqUpToCurrent += $rem;
            }
        }

        return [
            'percent' => $totalWeight > 0 ? (int) round(($doneWeight / $totalWeight) * 100) : 0,
            'total_count' => count($evaluatedItems),
            'completed_count' => $doneCount,
            'total_weight' => $totalWeight,
            'completed_weight' => $doneWeight,
            'required_remaining_current' => $reqCurrent,
            'required_remaining_up_to_current' => $reqUpToCurrent,
            'required_remaining_total' => $reqTotal,
        ];
    }

    /**
     * @param list<array<string, mixed>> $evaluatedItems
     * @return array{percent: int, total_count: int, completed_count: int, required_remaining: int}
     */
    public function calculateCurrentStageProgress(array $evaluatedItems, string $currentStageVal): array
    {
        $total = 0;
        $done = 0;
        $totalW = 0;
        $doneW = 0;
        $reqRem = 0;
        foreach ($evaluatedItems as $it) {
            if ((string) ($it['stage_value'] ?? '') !== $currentStageVal) {
                continue;
            }
            $total++;
            $w = max(1, (int) ($it['weight'] ?? 10));
            $totalW += $w;
            if (!empty($it['is_completed'])) {
                $done++;
                $doneW += $w;
            } elseif (!empty($it['is_required'])) {
                $reqRem++;
            }
        }

        return [
            'percent' => $totalW > 0 ? (int) round(($doneW / $totalW) * 100) : 0,
            'total_count' => $total,
            'completed_count' => $done,
            'required_remaining' => $reqRem,
        ];
    }
}
