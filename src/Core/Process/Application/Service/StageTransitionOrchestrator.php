<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Process\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Process\Domain\Model\ModuleProcessConfig;
use App\Core\Process\Domain\Model\StageOptionMetadata;
use App\Core\Process\Domain\Repository\ProcessMetadataRepositoryInterface;

/**
 * Universal stage transition & process metrics orchestrator.
 *
 * Enforces metadata-driven transition reasons, updates `stage_entered_at`, recalculates
 * stage/checklist probability, weighted amount, and margin across any configured module.
 *
 * @package App\Core\Process\Application\Service
 */
final readonly class StageTransitionOrchestrator
{
    private ProcessMetricsCalculator $calculator;

    public function __construct(
        private ProcessMetadataRepositoryInterface $repository,
        ?ProcessMetricsCalculator $calculator = null,
    ) {
        $this->calculator = $calculator ?? new ProcessMetricsCalculator();
    }

    /**
     * Enriches record create/update `$data` in-place when the module declares `process_config_json`.
     *
     * @param array<string, mixed> $data     Mutable write payload.
     * @param array<string, mixed> $snapshot Existing record snapshot (`[]` on create).
     */
    public function enrichWritePayload(
        string $moduleName,
        ?int $recordId,
        array &$data,
        array $snapshot = [],
        ?string $tablePrefix = null,
    ): void {
        $config = $this->repository->findModuleProcessConfig($moduleName, $tablePrefix);
        if ($config === null) {
            return;
        }

        $isCreate = $snapshot === [];
        $merged = array_merge($snapshot, $data);
        $stageOptions = $this->repository->findStageOptions($moduleName, $config->stageField, $tablePrefix);
        $targetStage = $this->resolveCurrentStageValue($config, $merged, $stageOptions);
        $stageMeta = $stageOptions[$targetStage] ?? null;
        $stageChanged = $isCreate || $this->didFieldChange($config->stageField, $data, $snapshot);

        $this->applyStageTransitionSideEffects($config, $stageMeta, $stageChanged, $data);

        $manualProbSubmitted = !$stageChanged
            && $config->probabilityField !== null
            && array_key_exists($config->probabilityField, $data);
        $checklistPct = ($config->usesChecklistWeights() && $recordId !== null && $recordId > 0)
            ? $this->repository->computeChecklistWeightedCompletion($moduleName, $recordId, $tablePrefix)
            : null;

        $metrics = $this->calculator->computeRecordMetrics(
            $config,
            $merged,
            $stageMeta,
            $checklistPct,
            $manualProbSubmitted
        );
        foreach ($metrics as $col => $val) {
            $data[$col] = $val;
        }
    }

    /**
     * Validates stage transition requirements (e.g., `requires_reason_picklist_id`).
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $snapshot
     * @return array<string, string> Field-keyed validation errors (`[]` when valid).
     */
    public function validateTransition(
        string $moduleName,
        array $data,
        array $snapshot = [],
        ?string $tablePrefix = null,
    ): array {
        $config = $this->repository->findModuleProcessConfig($moduleName, $tablePrefix);
        $hasStageChange = $config !== null
            && array_key_exists($config->stageField, $data)
            && ($snapshot === [] || $this->didFieldChange($config->stageField, $data, $snapshot));
        if (!$hasStageChange) {
            return [];
        }

        $targetStage = trim((string) $data[$config->stageField]);
        $stageOptions = $this->repository->findStageOptions($moduleName, $config->stageField, $tablePrefix);
        $stageMeta = $stageOptions[$targetStage] ?? null;

        return ($stageMeta !== null && $stageMeta->requiresReasonPicklistId !== null)
            ? $this->validateRequiredReason($config, $stageMeta, array_merge($snapshot, $data), $tablePrefix)
            : [];
    }

    /**
     * Evaluates UI requirements (reason options, follow-up preset, stage hint) before/after entering a stage.
     *
     * @return array<string, mixed>
     */
    public function describeStageRequirements(
        string $moduleName,
        string $targetStageValue,
        ?string $tablePrefix = null,
    ): array {
        $config = $this->repository->findModuleProcessConfig($moduleName, $tablePrefix);
        if ($config === null) {
            return ['is_process_module' => false];
        }

        $stageOptions = $this->repository->findStageOptions($moduleName, $config->stageField, $tablePrefix);
        $meta = $stageOptions[trim($targetStageValue)] ?? null;
        $reasonOptions = ($meta !== null && $meta->requiresReasonPicklistId !== null)
            ? $this->repository->findPicklistOptionsById($meta->requiresReasonPicklistId, $tablePrefix)
            : [];

        return [
            'is_process_module' => true,
            'stage_field'       => $config->stageField,
            'reason_field'      => $config->transitionReasonField ?? $config->stageField,
            'requires_reason'   => $meta?->requiresReasonPicklistId !== null,
            'reason_options'    => $reasonOptions,
            'stage'             => $meta?->toArray(),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function applyStageTransitionSideEffects(
        ModuleProcessConfig $config,
        ?StageOptionMetadata $stageMeta,
        bool $stageChanged,
        array &$data,
    ): void {
        if (!$stageChanged) {
            return;
        }
        if ($config->stageEnteredAtField !== null && !isset($data[$config->stageEnteredAtField])) {
            $data[$config->stageEnteredAtField] = gmdate('Y-m-d H:i:s');
        }
        $reasonCol = $config->transitionReasonField;
        if ($reasonCol !== null
            && $stageMeta?->requiresReasonPicklistId === null
            && !array_key_exists($reasonCol, $data)
        ) {
            $data[$reasonCol] = null;
        }
        $this->applyStageCompletionFields($config, $stageMeta, $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function applyStageCompletionFields(
        ModuleProcessConfig $config,
        ?StageOptionMetadata $stageMeta,
        array &$data,
    ): void {
        if ($stageMeta === null) {
            return;
        }
        $isWonStage = $stageMeta->isWon();
        $isInitialStage = !$isWonStage
            && $stageMeta->stageCategory === StageOptionMetadata::CATEGORY_OPEN
            && $stageMeta->defaultProbability === 0;

        if ($config->progressField !== null && !array_key_exists($config->progressField, $data)) {
            if ($isWonStage) {
                $data[$config->progressField] = $stageMeta->defaultProbability ?? 100;
            } elseif ($isInitialStage) {
                $data[$config->progressField] = 0;
            }
        }
        if ($isWonStage && $config->completedAtField !== null && empty($data[$config->completedAtField])) {
            $data[$config->completedAtField] = gmdate('Y-m-d H:i:s');
        }
    }

    /**
     * @param array<string, mixed> $merged
     * @return array<string, string>
     */
    private function validateRequiredReason(
        ModuleProcessConfig $config,
        StageOptionMetadata $stageMeta,
        array $merged,
        ?string $tablePrefix,
    ): array {
        $errorKey = $config->transitionReasonField ?? $config->stageField;
        $provided = $config->transitionReasonField !== null
            ? trim((string) ($merged[$config->transitionReasonField] ?? ''))
            : '';
        if ($provided === '') {
            return [
                $errorKey => sprintf('A transition reason is required when setting stage "%s".', $stageMeta->label),
            ];
        }

        $allowed = $this->repository->findPicklistOptionsById((int) $stageMeta->requiresReasonPicklistId, $tablePrefix);
        $validCodes = array_map(static fn(array $opt): string => $opt['value'], $allowed);
        if ($validCodes !== [] && !in_array($provided, $validCodes, true)) {
            return [$errorKey => 'Invalid transition reason selected for the target stage.'];
        }

        return [];
    }

    /**
     * @param array<string, mixed>               $merged
     * @param array<string, StageOptionMetadata> $stageOptions
     */
    private function resolveCurrentStageValue(
        ModuleProcessConfig $config,
        array $merged,
        array $stageOptions,
    ): string {
        $current = trim((string) ($merged[$config->stageField] ?? ''));
        if ($current !== '' || $stageOptions === []) {
            return $current;
        }
        $first = reset($stageOptions);

        return $first instanceof StageOptionMetadata ? $first->value : '';
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $snapshot
     */
    private function didFieldChange(string $field, array $data, array $snapshot): bool
    {
        return array_key_exists($field, $data)
            && trim((string) $data[$field]) !== trim((string) ($snapshot[$field] ?? ''));
    }
}
