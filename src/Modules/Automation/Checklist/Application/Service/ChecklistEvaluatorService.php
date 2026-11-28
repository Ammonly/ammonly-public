<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Automation\Checklist\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\SqlFieldPicklistNameResolver;
use App\Core\Engine\Infrastructure\Metadata\SqlPicklistSemanticsRepository;
use App\Core\Sync\Application\Service\SyncConditionEvaluator;
use App\Modules\Automation\Checklist\Domain\Model\ChecklistItemDefinition;
use App\Modules\Automation\Checklist\Domain\Model\ChecklistRelationRecord;
use App\Modules\Automation\Checklist\Domain\Repository\ChecklistRepositoryInterface;
use PDO;

/**
 * Evaluates configured Checklist stages, weighted progress, next-stage readiness,
 * and persistent execution relations for a target module record.
 *
 * @package App\Modules\Automation\Checklist\Application\Service
 */
final readonly class ChecklistEvaluatorService
{
    private const string DEFAULT_ICON = 'bi bi-circle';
    private const string DEFAULT_COLOR = 'secondary';
    private const array CANONICAL_STATUS_PICKLISTS = [
        'opportunity_status', 'quote_stage', 'order_status', 'project_status', 'ticket_status',
    ];

    private ChecklistItemStateAssembler $itemAssembler;
    private SqlPicklistSemanticsRepository $picklistSemantics;

    public function __construct(
        private ChecklistRepositoryInterface $checklistRepo,
        ?SyncConditionEvaluator $conditionEvaluator = null,
        ?ChecklistItemStateAssembler $itemAssembler = null,
        ?SqlPicklistSemanticsRepository $picklistSemantics = null,
        private ?PDO $pdo = null,
    ) {
        $this->itemAssembler = $itemAssembler ?? new ChecklistItemStateAssembler($conditionEvaluator);
        $this->picklistSemantics = $picklistSemantics ?? ($pdo !== null
            ? new SqlPicklistSemanticsRepository($pdo)
            : SqlPicklistSemanticsRepository::fromActiveConnection());
    }

    /**
     * Evaluates the complete checklist state for a single module record.
     *
     * @param array<string, mixed>  $recordData
     * @param array<string, string> $fieldLabels
     * @return array<string, mixed>
     */
    public function evaluateRecord(
        string $targetModule,
        int $targetRecordId,
        array $recordData,
        array $fieldLabels = [],
        bool $canUpdateRecord = true,
        ?string $prefixOverride = null
    ): array {
        $allItems = $this->checklistRepo->findItemsByModule($targetModule, true, $prefixOverride);
        $relationsByChkId = $targetRecordId > 0
            ? $this->checklistRepo->findRelationsForRecord($targetModule, $targetRecordId, $prefixOverride)
            : [];

        if ($allItems === []) {
            return $this->emptyEvaluation($targetModule, $targetRecordId, $relationsByChkId);
        }

        $stageField = $allItems[0]->stageField !== '' ? $allItems[0]->stageField : 'status';
        $stageOptions = $this->checklistRepo->findStageOptionsForModuleField(
            $targetModule, $stageField, $prefixOverride
        );
        $skipStages = $this->resolveSkipStageValues($stageField, $stageOptions, $targetModule, $prefixOverride);
        $currentStageVal = trim((string) ($recordData[$stageField] ?? ''));
        if ($currentStageVal === '' && $stageOptions !== []) {
            $currentStageVal = $stageOptions[0]['value'];
        }
        $visibleItems = $this->itemAssembler->filterVisibleItems($allItems, $recordData);
        $evaluatedItems = $this->itemAssembler->assembleItems(
            $visibleItems, $relationsByChkId, $recordData, $fieldLabels
        );
        $stageMap = $this->indexStages($stageOptions, $visibleItems);
        $currentStageMeta = $stageMap[$currentStageVal] ?? [
            'value' => $currentStageVal,
            'label' => $currentStageVal !== '' ? ucfirst(str_replace('_', ' ', $currentStageVal)) : 'Open',
            'sort_order' => 0, 'color' => self::DEFAULT_COLOR, 'icon_class' => self::DEFAULT_ICON,
        ];
        $stagesPayload = $this->groupItemsIntoStages($stageMap, $evaluatedItems, $currentStageMeta, $skipStages);
        $progress = $this->calculateProgress($evaluatedItems, $stagesPayload);
        $nextStage = $this->resolveNextStage(
            $stageOptions, $currentStageMeta['sort_order'], $currentStageVal, $skipStages
        );

        return [
            'has_checklist'             => true,
            'target_module'             => $targetModule,
            'target_record_id'          => $targetRecordId,
            'stage_field'               => $stageField,
            'stage_field_label'         => $fieldLabels[$stageField] ?? ucfirst(str_replace('_', ' ', $stageField)),
            'current_stage'             => $currentStageMeta,
            'next_stage'                => $nextStage,
            'can_advance_current_stage' => $nextStage !== null && $progress['required_remaining_up_to_current'] === 0,
            'can_update_record'         => $canUpdateRecord,
            'progress'                  => $progress,
            'stages'                    => $stagesPayload,
            'stage_options'             => array_values($stageMap),
            'relations'                 => $this->serializeRelations($relationsByChkId, $allItems, $stageMap),
        ];
    }

    /**
     * @param array<string, mixed>  $recordData
     * @param array<string, string> $fieldLabels
     * @return list<string>
     */
    public function describeUnmetCompletionConditions(
        ChecklistItemDefinition $item,
        array $recordData,
        array $fieldLabels = []
    ): array {
        return $this->itemAssembler->describeUnmetCompletionConditions($item, $recordData, $fieldLabels);
    }

    /**
     * Evaluates whether a checklist item is visible for the given record payload.
     *
     * @param array<string, mixed> $recordData
     */
    public function isItemVisible(ChecklistItemDefinition $item, array $recordData): bool
    {
        return $this->itemAssembler->filterVisibleItems([$item], $recordData) !== [];
    }

    /**
     * Resolves non-happy-path terminal stages (`stage_category IN ('lost', 'cancelled')`) from picklist metadata.
     *
     * @param list<array<string, mixed>> $options
     * @return list<string>
     */
    public function resolveSkipStageValues(
        string $stageField,
        array $options,
        string $targetModule = '',
        ?string $prefixOverride = null,
    ): array {
        $skip = [];
        foreach ($options as $opt) {
            $cat = strtolower(trim((string) ($opt['stage_category'] ?? '')));
            if (in_array($cat, ['lost', 'cancelled'], true) && !empty($opt['value'])) {
                $skip[] = strtolower((string) $opt['value']);
            }
        }

        $resolvedPicklist = SqlFieldPicklistNameResolver::resolvePicklistName(
            $this->pdo, $targetModule, $stageField, $prefixOverride
        );
        $semantics = ($this->pdo !== null && $prefixOverride !== null)
            ? new SqlPicklistSemanticsRepository($this->pdo, $prefixOverride)
            : $this->picklistSemantics;
        $candidates = $resolvedPicklist !== null
            ? [$resolvedPicklist]
            : array_filter([$stageField, ...self::CANONICAL_STATUS_PICKLISTS]);

        foreach (array_unique($candidates) as $picklistName) {
            foreach ($semantics->getValuesByCategories((string) $picklistName, ['lost', 'cancelled']) as $val) {
                $skip[] = strtolower($val);
            }
        }

        return array_values(array_unique($skip));
    }

    /**
     * @param list<array<string, mixed>>    $options
     * @param list<ChecklistItemDefinition> $items
     * @return array<string, array{value: string, label: string, sort_order: int, color: string, icon_class: string}>
     */
    private function indexStages(array $options, array $items): array
    {
        $map = [];
        foreach ($options as $opt) {
            $val = (string) ($opt['value'] ?? '');
            if ($val !== '') {
                $map[$val] = [
                    'value' => $val, 'label' => (string) ($opt['label'] ?? $val),
                    'sort_order' => (int) ($opt['sort_order'] ?? 0),
                    'color' => (string) ($opt['color'] ?? self::DEFAULT_COLOR),
                    'icon_class' => (string) ($opt['icon_class'] ?? self::DEFAULT_ICON),
                ];
            }
        }
        $fallbackSort = 1000;
        foreach ($items as $item) {
            if ($item->stageValue !== '' && !isset($map[$item->stageValue])) {
                $map[$item->stageValue] = [
                    'value' => $item->stageValue, 'label' => ucfirst(str_replace('_', ' ', $item->stageValue)),
                    'sort_order' => $fallbackSort, 'color' => self::DEFAULT_COLOR, 'icon_class' => self::DEFAULT_ICON,
                ];
                $fallbackSort += 10;
            }
        }

        return $map;
    }

    /**
     * @param array<string, array{
     *     value: string, label: string, sort_order: int, color: string, icon_class: string
     * }> $stageMap
     * @param list<array<string, mixed>> $evaluatedItems
     * @param array{value: string, label: string, sort_order: int, color: string, icon_class: string} $currentStage
     * @param list<string> $skipStages
     * @return list<array<string, mixed>>
     */
    private function groupItemsIntoStages(
        array $stageMap,
        array $evaluatedItems,
        array $currentStage,
        array $skipStages
    ): array {
        $grouped = [];
        foreach ($evaluatedItems as $ev) {
            $grouped[(string) $ev['stage_value']][] = $ev;
        }

        $stages = [];
        foreach ($stageMap as $stageKey => $meta) {
            $stageItems = $grouped[$stageKey] ?? [];
            $isHiddenTerminal = $stageItems === []
                && in_array(strtolower($stageKey), $skipStages, true)
                && $stageKey !== $currentStage['value'];
            if (!$isHiddenTerminal) {
                $stages[] = $this->buildStageSummary($stageKey, $meta, $stageItems, $currentStage);
            }
        }

        return $stages;
    }

    /**
     * @param array{value: string, label: string, sort_order: int, color: string, icon_class: string} $meta
     * @param list<array<string, mixed>>                                                              $stageItems
     * @param array{value: string, label: string, sort_order: int, color: string, icon_class: string} $currentStage
     * @return array<string, mixed>
     */
    private function buildStageSummary(string $stageKey, array $meta, array $stageItems, array $currentStage): array
    {
        $doneCount = 0;
        $reqRemaining = 0;
        $stageHint = null;
        foreach ($stageItems as $it) {
            $doneCount += !empty($it['is_completed']) ? 1 : 0;
            $reqRemaining += (!empty($it['is_required']) && empty($it['is_completed'])) ? 1 : 0;
            $stageHint ??= $it['stage_hint_text'] ?? null;
        }
        $total = count($stageItems);

        return [
            'value' => $stageKey, 'label' => $meta['label'], 'color' => $meta['color'],
            'icon_class' => $meta['icon_class'], 'sort_order' => $meta['sort_order'], 'stage_hint_text' => $stageHint,
            'is_current' => $stageKey === $currentStage['value'],
            'is_past' => $meta['sort_order'] < $currentStage['sort_order'],
            'is_complete' => $total > 0 && $doneCount === $total, 'total_count' => $total,
            'completed_count' => $doneCount, 'required_remaining_count' => $reqRemaining, 'items' => $stageItems,
        ];
    }

    /**
     * @param list<array<string, mixed>> $evaluatedItems
     * @param list<array<string, mixed>> $stagesPayload
     * @return array<string, int>
     */
    private function calculateProgress(array $evaluatedItems, array $stagesPayload): array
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
     * @param list<array<string, mixed>> $options
     * @param list<string>               $skipStages
     * @return array{value: string, label: string, sort_order: int, color: string, icon_class: string}|null
     */
    private function resolveNextStage(array $options, int $currentSort, string $currentVal, array $skipStages): ?array
    {
        foreach ($options as $opt) {
            $val = (string) ($opt['value'] ?? '');
            $sort = (int) ($opt['sort_order'] ?? 0);
            if (
                !in_array(strtolower($val), $skipStages, true)
                && $val !== ''
                && $val !== $currentVal
                && $sort > $currentSort
            ) {
                return [
                    'value' => $val, 'label' => (string) ($opt['label'] ?? $val), 'sort_order' => $sort,
                    'color' => (string) ($opt['color'] ?? self::DEFAULT_COLOR),
                    'icon_class' => (string) ($opt['icon_class'] ?? self::DEFAULT_ICON),
                ];
            }
        }

        return null;
    }

    /**
     * @param array<int, ChecklistRelationRecord> $relations
     * @param list<ChecklistItemDefinition>       $allItems
     * @param array<string, array<string, mixed>> $stageMap
     * @return list<array<string, mixed>>
     */
    private function serializeRelations(array $relations, array $allItems, array $stageMap): array
    {
        $defsById = [];
        foreach ($allItems as $def) {
            $defsById[$def->id] = $def;
        }
        $rows = [];
        foreach ($relations as $rel) {
            $def = $defsById[$rel->checklistId] ?? null;
            $stageInfo = $stageMap[$rel->stageValue] ?? null;
            $row = $rel->toArray();
            $row['current_item_name'] = $def !== null ? $def->name : $rel->itemTitleSnapshot;
            $row['stage_label'] = $stageInfo['label'] ?? ucfirst(str_replace('_', ' ', $rel->stageValue));
            $row['stage_color'] = $stageInfo['color'] ?? self::DEFAULT_COLOR;
            $row['enforcement_mode'] = $def !== null ? $def->enforcementMode->value : 'optional';
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param array<int, ChecklistRelationRecord> $relations
     * @return array<string, mixed>
     */
    private function emptyEvaluation(string $targetModule, int $targetRecordId, array $relations): array
    {
        return [
            'has_checklist' => false, 'target_module' => $targetModule, 'target_record_id' => $targetRecordId,
            'stage_field' => 'status', 'stage_field_label' => 'Status',
            'current_stage' => [
                'value' => '', 'label' => '', 'sort_order' => 0,
                'color' => self::DEFAULT_COLOR, 'icon_class' => self::DEFAULT_ICON,
            ],
            'next_stage' => null, 'can_advance_current_stage' => false, 'can_update_record' => false,
            'progress' => [
                'percent' => 0, 'total_count' => 0, 'completed_count' => 0, 'total_weight' => 0,
                'completed_weight' => 0, 'required_remaining_current' => 0,
                'required_remaining_up_to_current' => 0, 'required_remaining_total' => 0,
            ],
            'stages' => [], 'stage_options' => [],
            'relations' => $this->serializeRelations($relations, [], []),
        ];
    }
}
