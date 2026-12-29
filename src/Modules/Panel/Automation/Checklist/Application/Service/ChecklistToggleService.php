<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Checklist\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Checklist\Domain\Model\ChecklistEnforcementMode;
use App\Modules\Panel\Automation\Checklist\Domain\Model\ChecklistItemDefinition;
use App\Modules\Panel\Automation\Checklist\Domain\Model\ChecklistRelationRecord;
use App\Modules\Panel\Automation\Checklist\Domain\Repository\ChecklistRepositoryInterface;

/**
 * Application service orchestrating runtime record Checklist evaluation, item completion/revocation,
 * relation note persistence, and stage transitions with strict CBAC and BOLA enforcement.
 *
 * @package App\Modules\Panel\Automation\Checklist\Application\Service
 */
final readonly class ChecklistToggleService
{
    private ?PermissionGuard $guard;
    private ChecklistEvaluatorService $evaluator;
    private ChecklistStageGuardService $stageGuard;

    public function __construct(
        private ChecklistRepositoryInterface $checklistRepo,
        private UniversalCrudServiceInterface $crudService,
        private MetadataRepositoryInterface $metadataRepo,
        ?PermissionGuard $guard = null,
        ?ChecklistEvaluatorService $evaluator = null,
        ?ChecklistStageGuardService $stageGuard = null
    ) {
        $this->guard = $guard;
        $this->evaluator = $evaluator ?? new ChecklistEvaluatorService($this->checklistRepo);
        $this->stageGuard = $stageGuard ?? new ChecklistStageGuardService($this->checklistRepo);
    }

    public function getPermissionGuard(): ?PermissionGuard
    {
        return $this->guard;
    }

    /** @return array<string, mixed> */
    public function getRecordState(
        string $moduleName, int $recordId, PermissionContext $context, ?string $requestedTier = null
    ): array {
        [$level, $prefix] = $this->resolveLevelAndPrefix($moduleName, $context, $requestedTier);
        $record = $this->readTargetRecord($moduleName, $recordId, $context, $level);
        $fieldLabels = $this->resolveFieldLabels($moduleName);
        $canUpdate = $this->canUpdateTargetRecord($moduleName, $record, $context);

        return $this->evaluator->evaluateRecord($moduleName, $recordId, $record, $fieldLabels, $canUpdate, $prefix);
    }

    /** @return array<string, mixed> */
    public function toggleItem(
        string $moduleName, int $recordId, int $checklistId, bool $completed,
        ?string $note, PermissionContext $context, ?string $requestedTier = null
    ): array {
        [$level, $prefix] = $this->resolveLevelAndPrefix($moduleName, $context, $requestedTier);
        $record = $this->readTargetRecord($moduleName, $recordId, $context, $level);
        $this->assertRecordUpdateAllowed($moduleName, $record, $context);
        $item = $this->requireModuleItem($moduleName, $checklistId, $prefix);
        $fieldLabels = $this->resolveFieldLabels($moduleName);
        $stageVal = trim((string) ($record[$item->stageField] ?? $item->stageValue));

        if ($completed) {
            $this->assertItemCanBeCompleted($item, $recordId, $record, $fieldLabels, $prefix);
            $this->checklistRepo->markItemCompleted($item, $recordId, $stageVal, $context->actorUserId, $note, $prefix);
        } else {
            $this->assertNoCompletedDependents($item, $recordId, $prefix);
            $this->checklistRepo->markItemRevoked($item, $recordId, $stageVal, $context->actorUserId, $note, $prefix);
        }

        return $this->evaluator->evaluateRecord($moduleName, $recordId, $record, $fieldLabels, true, $prefix);
    }

    /** @return array<string, mixed> */
    public function saveNote(
        string $moduleName, int $recordId, int $checklistId, ?string $note,
        PermissionContext $context, ?string $requestedTier = null
    ): array {
        [$level, $prefix] = $this->resolveLevelAndPrefix($moduleName, $context, $requestedTier);
        $record = $this->readTargetRecord($moduleName, $recordId, $context, $level);
        $this->assertRecordUpdateAllowed($moduleName, $record, $context);
        $item = $this->requireModuleItem($moduleName, $checklistId, $prefix);
        $stageVal = trim((string) ($record[$item->stageField] ?? $item->stageValue));
        $this->checklistRepo->saveRelationNote($item, $recordId, $stageVal, $context->actorUserId, $note, $prefix);

        return $this->evaluator->evaluateRecord(
            $moduleName, $recordId, $record, $this->resolveFieldLabels($moduleName), true, $prefix
        );
    }

    /** @return array<string, mixed> */
    public function changeStage(
        string $moduleName, int $recordId, string $stageField, string $stageValue,
        bool $confirmWarnings, PermissionContext $context, ?string $requestedTier = null
    ): array {
        [$level, $prefix] = $this->resolveLevelAndPrefix($moduleName, $context, $requestedTier);
        $record = $this->readTargetRecord($moduleName, $recordId, $context, $level);
        $this->assertRecordUpdateAllowed($moduleName, $record, $context);
        $fieldLabels = $this->resolveFieldLabels($moduleName);
        if (!$this->isAllowedStageField($moduleName, $stageField, $prefix)) {
            throw new ValidationException([
                $stageField => sprintf('Field "%s" is not a configured stage field.', $stageField),
            ]);
        }
        $newData = [$stageField => $stageValue];
        $gate = $this->stageGuard->evaluateTransition($moduleName, $recordId, $newData, $record, $prefix);
        if ($gate['blocked_items'] !== []) {
            throw new ValidationException(
                $this->stageGuard->validateStageAdvancement($moduleName, $recordId, $newData, $record, $prefix)
            );
        }
        if ($gate['warning_items'] !== [] && !$confirmWarnings) {
            return [
                'requires_confirmation' => true, 'warning_items' => $gate['warning_items'],
                'checklist' => $this->evaluator->evaluateRecord(
                    $moduleName, $recordId, $record, $fieldLabels, true, $prefix
                ),
            ];
        }
        $updatePayload = $level !== null ? [$stageField => $stageValue, '_level' => $level] : $newData;
        $this->crudService->update($moduleName, $recordId, $updatePayload, $context);
        $updatedRecord = $this->readTargetRecord($moduleName, $recordId, $context, $level);

        return [
            'requires_confirmation' => false, 'warning_items' => [],
            'checklist' => $this->evaluator->evaluateRecord(
                $moduleName, $recordId, $updatedRecord, $fieldLabels, true, $prefix
            ),
        ];
    }

    /**
     * @param array<string, mixed>  $record
     * @param array<string, string> $fieldLabels
     */
    private function assertItemCanBeCompleted(
        ChecklistItemDefinition $item,
        int $recordId,
        array $record,
        array $fieldLabels,
        ?string $prefix
    ): void {
        $relations = null;
        if ($item->dependsOnId !== null) {
            $prereq = $this->checklistRepo->findItemById($item->dependsOnId, $prefix);
            $relations = $this->checklistRepo->findRelationsForRecord($item->targetModule, $recordId, $prefix);
            $prereqDone = $prereq === null
                || (isset($relations[$prereq->id]) && $relations[$prereq->id]->isCompleted);
            if (!$prereqDone) {
                throw new ValidationException([
                    'depends_on_id' => sprintf('Complete prerequisite item "%s" first.', $prereq->name),
                ]);
            }
        }

        $this->assertRequiredSubtasksCompleted($item, $recordId, $record, $relations, $prefix);

        $missing = $this->evaluator->describeUnmetCompletionConditions($item, $record, $fieldLabels);
        if ($missing !== []) {
            throw new ValidationException([
                'completion_conditions' => implode(' ', $missing),
            ]);
        }
    }

    /**
     * @param array<string, mixed>                     $record
     * @param array<int, ChecklistRelationRecord>|null $relations
     */
    private function assertRequiredSubtasksCompleted(
        ChecklistItemDefinition $item,
        int $recordId,
        array $record,
        ?array $relations,
        ?string $prefix
    ): void {
        $rels = $relations;
        foreach ($this->checklistRepo->findItemsByModule($item->targetModule, true, $prefix) as $child) {
            if (
                $child->parentId !== $item->id
                || $child->enforcementMode !== ChecklistEnforcementMode::HardBlock
                || !$this->evaluator->isItemVisible($child, $record)
            ) {
                continue;
            }
            $rels ??= $this->checklistRepo->findRelationsForRecord($item->targetModule, $recordId, $prefix);
            if (!isset($rels[$child->id]) || !$rels[$child->id]->isCompleted) {
                throw new ValidationException([
                    'parent_id' => sprintf('Complete required sub-task "%s" first.', $child->name),
                ]);
            }
        }
    }

    private function assertNoCompletedDependents(
        ChecklistItemDefinition $item,
        int $recordId,
        ?string $prefix
    ): void {
        $rels = null;
        foreach ($this->checklistRepo->findItemsByModule($item->targetModule, true, $prefix) as $dep) {
            if ($dep->dependsOnId !== $item->id) {
                continue;
            }
            $rels ??= $this->checklistRepo->findRelationsForRecord($item->targetModule, $recordId, $prefix);
            if (isset($rels[$dep->id]) && $rels[$dep->id]->isCompleted) {
                throw new ValidationException([
                    'depends_on_id' => sprintf('Revoke dependent item "%s" before revoking this item.', $dep->name),
                ]);
            }
        }
    }

    private function isAllowedStageField(string $moduleName, string $stageField, ?string $prefix): bool
    {
        $allowed = [];
        foreach ($this->checklistRepo->findItemsByModule($moduleName, true, $prefix) as $item) {
            if ($item->stageField !== '') {
                $allowed[$item->stageField] = true;
            }
        }
        if ($allowed !== []) {
            return isset($allowed[$stageField]);
        }
        foreach ($this->checklistRepo->findPicklistFieldsForModule($moduleName, $prefix) as $pf) {
            if ($pf['field_key'] === $stageField) {
                return true;
            }
        }

        return false;
    }

    private function requireModuleItem(
        string $moduleName,
        int $checklistId,
        ?string $prefix
    ): ChecklistItemDefinition {
        $item = $this->checklistRepo->findItemById($checklistId, $prefix);
        if (
            $item === null
            || !$item->isActive
            || $item->specialAccess !== 1
            || $item->targetModule !== $moduleName
        ) {
            throw new RecordNotFoundException(
                sprintf('Checklist item #%d was not found for module "%s".', $checklistId, $moduleName)
            );
        }

        return $item;
    }

    /**
     * @return array<string, mixed>
     */
    private function readTargetRecord(
        string $moduleName,
        int $recordId,
        PermissionContext $context,
        ?string $level
    ): array {
        if ($this->crudService instanceof UniversalCrudService) {
            return $this->crudService->read($moduleName, $recordId, $context, $level);
        }

        return $this->crudService->read($moduleName, $recordId, $context);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function canUpdateTargetRecord(string $moduleName, array $record, PermissionContext $context): bool
    {
        return $this->guard !== null
            && $this->guard->canAction($context, 'update', $moduleName)
            && $this->guard->canRecord($context, array_merge($record, ['module' => $moduleName]), 'update');
    }

    /**
     * @param array<string, mixed> $record
     */
    private function assertRecordUpdateAllowed(string $moduleName, array $record, PermissionContext $context): void
    {
        if (!$this->canUpdateTargetRecord($moduleName, $record, $context)) {
            $recId = (int) ($record['id'] ?? 0);
            throw new PermissionDeniedException(
                sprintf('You do not have permission to update "%s" record #%d.', $moduleName, $recId)
            );
        }
    }

    /**
     * @return array<string, string>
     */
    private function resolveFieldLabels(string $moduleName): array
    {
        try {
            $module = $this->metadataRepo->findModule($moduleName);
            $labels = [];
            foreach ($this->metadataRepo->findFields($module->id) as $field) {
                $labels[$field->fieldKey] = $field->label;
            }

            return $labels;
        } catch (\RuntimeException) {
            return [];
        }
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveLevelAndPrefix(
        string $moduleName,
        PermissionContext $context,
        ?string $requestedTier
    ): array {
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($requestedTier, $context);
        $tier = $safeLevel !== null ? AppTier::tryFromProfile($safeLevel) : null;

        return [$safeLevel, $tier?->prefix()];
    }
}
