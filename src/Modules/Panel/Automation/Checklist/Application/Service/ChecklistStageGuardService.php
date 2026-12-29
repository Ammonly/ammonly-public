<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Checklist\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\SyncConditionEvaluator;
use App\Modules\Panel\Automation\Checklist\Domain\Model\ChecklistEnforcementMode;
use App\Modules\Panel\Automation\Checklist\Domain\Model\ChecklistItemDefinition;
use App\Modules\Panel\Automation\Checklist\Domain\Repository\ChecklistRepositoryInterface;
use PDOException;

/**
 * Enforces `hard_block` and evaluates `soft_warning` Checklist policies whenever
 * a record advances forward along its configured dictionary stage pipeline.
 *
 * @package App\Modules\Panel\Automation\Checklist\Application\Service
 */
final readonly class ChecklistStageGuardService
{
    private SyncConditionEvaluator $conditionEvaluator;

    public function __construct(
        private ChecklistRepositoryInterface $checklistRepo,
        ?SyncConditionEvaluator $conditionEvaluator = null
    ) {
        $this->conditionEvaluator = $conditionEvaluator ?? new SyncConditionEvaluator();
    }

    /**
     * Evaluates a proposed stage transition and returns blocking and warning items.
     *
     * @param array<string, mixed> $newData
     * @param array<string, mixed> $existingData
     * @return array{
     *     stage_field: string,
     *     blocked_items: list<array{id: int, name: string, stage_value: string}>,
     *     warning_items: list<array{id: int, name: string, stage_value: string}>
     * }
     */
    public function evaluateTransition(
        string $targetModule,
        int $targetRecordId,
        array $newData,
        array $existingData,
        ?string $prefixOverride = null
    ): array {
        $empty = ['stage_field' => 'status', 'blocked_items' => [], 'warning_items' => []];
        $items = $this->checklistRepo->hasActiveItemsForModule($targetModule, $prefixOverride)
            ? $this->checklistRepo->findItemsByModule($targetModule, true, $prefixOverride)
            : [];
        if ($items === []) {
            return $empty;
        }

        $stageField = $items[0]->stageField !== '' ? $items[0]->stageField : 'status';
        $transition = $this->extractForwardTransition(
            $stageField,
            $newData,
            $existingData,
            $targetModule,
            $prefixOverride
        );
        if ($transition === null) {
            return ['stage_field' => $stageField, 'blocked_items' => [], 'warning_items' => []];
        }

        return $this->collectUnfinishedGateItems(
            $stageField,
            $targetModule,
            $targetRecordId,
            $items,
            array_merge($existingData, $newData),
            $transition,
            $prefixOverride
        );
    }

    /**
     * Returns field-keyed validation errors (`[$stageField => '...']`) when `hard_block` items remain uncompleted.
     *
     * @param array<string, mixed> $newData
     * @param array<string, mixed> $existingData
     * @return array<string, string>
     */
    public function validateStageAdvancement(
        string $targetModule,
        int $targetRecordId,
        array $newData,
        array $existingData,
        ?string $prefixOverride = null
    ): array {
        try {
            $result = $this->evaluateTransition(
                $targetModule,
                $targetRecordId,
                $newData,
                $existingData,
                $prefixOverride
            );
        } catch (PDOException $e) {
            if (!self::isMissingSchemaException($e)) {
                throw $e;
            }
            return [];
        }

        if ($result['blocked_items'] === []) {
            return [];
        }

        $names = array_map(
            static fn(array $item): string => '"' . $item['name'] . '"',
            array_slice($result['blocked_items'], 0, 3)
        );
        $moreCount = count($result['blocked_items']) - count($names);
        $suffix = $moreCount > 0 ? sprintf(' (+%d more)', $moreCount) : '';

        return [
            $result['stage_field'] => sprintf(
                'Complete required checklist items before advancing stage: %s%s.',
                implode(', ', $names),
                $suffix
            ),
        ];
    }

    /**
     * @param array<string, mixed> $newData
     * @param array<string, mixed> $existingData
     * @return array{new_sort: int, sort_by_stage: array<string, int>}|null
     */
    private function extractForwardTransition(
        string $stageField,
        array $newData,
        array $existingData,
        string $targetModule,
        ?string $prefixOverride
    ): ?array {
        $newVal = array_key_exists($stageField, $newData) ? trim((string) $newData[$stageField]) : '';
        $oldVal = trim((string) ($existingData[$stageField] ?? ''));
        if ($newVal === '' || $newVal === $oldVal) {
            return null;
        }

        $stageOptions = $this->checklistRepo->findStageOptionsForModuleField(
            $targetModule,
            $stageField,
            $prefixOverride
        );
        $skipStages = (new ChecklistEvaluatorService($this->checklistRepo))
            ->resolveSkipStageValues($stageField, $stageOptions, $targetModule, $prefixOverride);
        if (in_array(strtolower($newVal), $skipStages, true)) {
            return null;
        }

        $sortByStage = [];
        foreach ($stageOptions as $opt) {
            $sortByStage[$opt['value']] = $opt['sort_order'];
        }
        $oldSort = $sortByStage[$oldVal] ?? 0;
        $newSort = $sortByStage[$newVal] ?? 0;

        return $newSort > $oldSort ? ['new_sort' => $newSort, 'sort_by_stage' => $sortByStage] : null;
    }

    /**
     * @param list<ChecklistItemDefinition>                            $items
     * @param array<string, mixed>                                     $mergedPayload
     * @param array{new_sort: int, sort_by_stage: array<string, int>} $transition
     * @return array{
     *     stage_field: string,
     *     blocked_items: list<array{id: int, name: string, stage_value: string}>,
     *     warning_items: list<array{id: int, name: string, stage_value: string}>
     * }
     */
    private function collectUnfinishedGateItems(
        string $stageField,
        string $targetModule,
        int $targetRecordId,
        array $items,
        array $mergedPayload,
        array $transition,
        ?string $prefixOverride
    ): array {
        $relations = $this->checklistRepo->findRelationsForRecord($targetModule, $targetRecordId, $prefixOverride);
        $sortByStage = $transition['sort_by_stage'];
        $newSort = $transition['new_sort'];
        $blocked = [];
        $warnings = [];

        foreach ($items as $item) {
            $itemStageSort = $sortByStage[$item->stageValue] ?? PHP_INT_MAX;
            $isCompleted = isset($relations[$item->id]) && $relations[$item->id]->isCompleted;
            if ($itemStageSort >= $newSort || $isCompleted) {
                continue;
            }
            if (!$this->conditionEvaluator->evaluate($mergedPayload, $item->visibilityConditions)) {
                continue;
            }

            $entry = ['id' => $item->id, 'name' => $item->name, 'stage_value' => $item->stageValue];
            if ($item->enforcementMode === ChecklistEnforcementMode::HardBlock) {
                $blocked[] = $entry;
            } elseif ($item->enforcementMode === ChecklistEnforcementMode::SoftWarning) {
                $warnings[] = $entry;
            }
        }

        return ['stage_field' => $stageField, 'blocked_items' => $blocked, 'warning_items' => $warnings];
    }

    private static function isMissingSchemaException(PDOException $e): bool
    {
        $msg = strtolower($e->getMessage());

        return $e->getCode() === '42S02' || str_contains($msg, 'no such table') || str_contains($msg, "doesn't exist");
    }
}
