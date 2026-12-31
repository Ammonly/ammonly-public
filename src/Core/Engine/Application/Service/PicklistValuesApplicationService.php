<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Dto\AbstractPicklistValueDto;
use App\Core\Engine\Application\Dto\CreatePicklistValueDto;
use App\Core\Engine\Application\Dto\UpdatePicklistValueDto;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\AuditRepositoryInterface;
use App\Core\Engine\Domain\Repository\PicklistValueRepositoryInterface;
use App\Core\Engine\Infrastructure\Factory\EnginePresentationWiringFactory;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Queue\Application\Handler\PicklistValueReassignHandler;
use App\Modules\Panel\Automation\Queue\Domain\Repository\QueueRepositoryInterface;

/**
 * Cohesive application service orchestrating picklist dictionary value lifecycle:
 * validation, default-option exclusivity, lock-policy audit recording, and queued reassignment deletion.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class PicklistValuesApplicationService
{
    public const string ERR_PROTECTED_VALUE = 'Protected system picklist option cannot be modified or deleted.';
    private const string ERR_SYSTEM_PICKLIST = 'System picklist values cannot be modified.';
    private const string ERR_INVALID_STAGE_CAT = 'Invalid stage category.';

    public function __construct(
        private PicklistValueRepositoryInterface $repository,
        private PicklistValuePersistenceHelper $helper,
        private PicklistLockPolicyAuditService $lockAuditService,
        private ?QueueRepositoryInterface $queueRepository = null,
    ) {
    }

    public static function fromWiring(
        object $repoOrPdo,
        ?PicklistValuePersistenceHelper $helper = null,
        ?string $tablePrefix = null,
        ?object $queueRepo = null,
        ?object $auditRepo = null,
    ): self {
        if ($repoOrPdo instanceof self) {
            return $repoOrPdo;
        }
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $valueRepo = EnginePresentationWiringFactory::resolvePicklistValueRepository($repoOrPdo, $prefix);
        $resolvedHelper = $helper
            ?? EnginePresentationWiringFactory::createPicklistValuePersistenceHelper($repoOrPdo, $prefix);
        $resolvedAudit = $auditRepo instanceof AuditRepositoryInterface ? $auditRepo : null;
        $resolvedQueue = $queueRepo instanceof QueueRepositoryInterface
            ? $queueRepo
            : EnginePresentationWiringFactory::resolveQueueRepository($repoOrPdo);

        return new self(
            repository: $valueRepo,
            helper: $resolvedHelper,
            lockAuditService: EnginePresentationWiringFactory::createPicklistLockPolicyAuditService(
                $repoOrPdo,
                $prefix,
                $valueRepo,
                $resolvedAudit
            ),
            queueRepository: $resolvedQueue,
        );
    }

    public function isSystemPicklist(int $picklistId): bool
    {
        return $this->helper->isSystemPicklist($picklistId);
    }

    /** @return array<int, array<string, mixed>> */
    public function listByPicklistId(int $picklistId): array
    {
        return $this->repository->listByPicklistId($picklistId);
    }

    /** @return array<string, mixed>|null */
    public function findValue(int $valueId, int $picklistId): ?array
    {
        return $this->repository->findValue($valueId, $picklistId);
    }

    /** @param array<int, int|string> $order */
    public function reorderValues(int $picklistId, array $order): void
    {
        $this->repository->reorderValues($picklistId, $order);
    }

    /**
     * @return array{error: ?string, data?: array<string, mixed>}
     */
    public function createValue(int $targetId, CreatePicklistValueDto $dto, PermissionContext $ctx): array
    {
        $value = $dto->value !== '' ? $dto->value : $this->helper->slugify($dto->label);
        $error = $this->helper->validateValueInput($targetId, $dto->label, $value, $dto->shortCode)
            ?? (!$dto->isValidStageCategory() ? self::ERR_INVALID_STAGE_CAT : null)
            ?? $this->lockAuditService->validateCreateConfirmation($dto, '', $value, $targetId);
        if ($error !== null) {
            return ['error' => $error];
        }
        if ($dto->isDefault === 1) {
            $this->helper->resetDefaultPicklistValue($targetId);
        }
        $nextSort = $this->helper->fetchNextSortOrder($targetId);
        $stagePayload = self::extractStagePayload($dto);
        $createdId = $this->repository->createValue($targetId, [
            'value'       => $value,
            'short_code'  => $dto->shortCode,
            'label'       => $dto->label,
            'sort_order'  => $nextSort,
            'color'       => $dto->color,
            'icon_class'  => $dto->iconClass,
            'is_default'  => $dto->isDefault,
            'is_editable' => $dto->isEditable,
            'is_active'   => $dto->isActive,
        ] + $stagePayload, $ctx->actorUserId);
        $this->lockAuditService->recordCreateAuditIfLocked($targetId, $value, $dto, $ctx);

        return [
            'error' => null,
            'data'  => [
                'id'          => $createdId,
                'picklist_id' => $targetId,
                'value'       => $value,
                'short_code'  => $dto->shortCode,
                'label'       => $dto->label,
                'color'       => $dto->color,
                'icon_class'  => $dto->iconClass,
                'is_default'  => $dto->isDefault,
                'is_active'   => $dto->isActive,
                'sort_order'  => $nextSort,
            ] + $stagePayload,
        ];
    }

    /**
     * @return array{status: int, error: ?string}
     */
    public function updateSystemPicklistStageMetadata(
        int $picklistId,
        int $valueId,
        ?UpdatePicklistValueDto $dto,
        PermissionContext $ctx,
    ): array {
        if ($dto === null || !self::hasStageMetadataFields($dto)) {
            return ['status' => 403, 'error' => self::ERR_SYSTEM_PICKLIST];
        }
        [$confirmErr, $previous] = $dto->isValidStageCategory()
            ? $this->lockAuditService->validateUpdateConfirmation($picklistId, $valueId, $dto)
            : [self::ERR_INVALID_STAGE_CAT, null];
        if ($confirmErr !== null) {
            return ['status' => 422, 'error' => $confirmErr];
        }
        $this->repository->updateStageMetadata($valueId, $picklistId, self::extractStagePayload($dto));
        $this->lockAuditService->recordUpdateAuditIfChanged($picklistId, $previous, '', $dto, $ctx);

        return ['status' => 200, 'error' => null];
    }

    /** @param array<string, mixed>|null $row */
    public static function isProtectedValue(?array $row): bool
    {
        return is_array($row) && array_key_exists('is_editable', $row) && (int) $row['is_editable'] === 0;
    }

    /**
     * @return array{status: int, error: ?string}
     */
    public function updateCustomPicklistValue(
        int $picklistId,
        int $valueId,
        UpdatePicklistValueDto $dto,
        PermissionContext $ctx,
    ): array {
        $value = $dto->value !== '' ? $dto->value : $this->helper->slugify($dto->label);
        $error = $this->helper->validateValueInput($picklistId, $dto->label, $value, $dto->shortCode, $valueId)
            ?? ($dto->stageCategory !== '' && !$dto->isValidStageCategory() ? self::ERR_INVALID_STAGE_CAT : null);
        [$confirmErr, $previous] = $error === null
            ? $this->lockAuditService->validateUpdateConfirmation($picklistId, $valueId, $dto)
            : [$error, null];
        if (self::isProtectedValue($previous)) {
            return ['status' => 403, 'error' => self::ERR_PROTECTED_VALUE];
        }
        if ($confirmErr !== null) {
            return ['status' => 422, 'error' => $confirmErr];
        }
        if ($dto->isDefault === 1) {
            $this->helper->resetDefaultPicklistValue($picklistId);
        }
        $this->repository->updateValue($valueId, $picklistId, [
            'value'       => $value,
            'short_code'  => $dto->shortCode,
            'label'       => $dto->label,
            'color'       => $dto->color,
            'icon_class'  => $dto->iconClass,
            'is_default'  => $dto->isDefault,
            'is_editable' => $dto->isEditable,
            'is_active'   => $dto->isActive,
        ] + self::extractStagePayload($dto));
        $this->lockAuditService->recordUpdateAuditIfChanged($picklistId, $previous, $value, $dto, $ctx);

        return ['status' => 200, 'error' => null];
    }

    /**
     * @param array<string, mixed> $currentRecord
     * @return array{success: true, queued: true, job_id: int, message: string}
     */
    public function enqueueDeletion(
        int $picklistId,
        int $valueId,
        array $currentRecord,
        ?int $reassignToId,
    ): array {
        $targetValCode = ($reassignToId !== null && $reassignToId !== $valueId)
            ? $this->repository->getValueCode($reassignToId, $picklistId)
            : null;
        $this->repository->markPendingDelete($valueId, $picklistId);
        $currentLabel = (string) ($currentRecord['label'] ?? '');
        $jobId = $this->queueRepository?->enqueue(
            PicklistValueReassignHandler::JOB_TYPE,
            "Reassign and delete: {$currentLabel}",
            [
                'picklist_id'    => $picklistId,
                'old_value_id'   => $valueId,
                'new_value_id'   => $reassignToId,
                'old_value_code' => (string) ($currentRecord['value'] ?? ''),
                'new_value_code' => $targetValCode !== null ? (string) $targetValCode : null,
            ]
        ) ?? 0;

        return [
            'success' => true,
            'queued'  => true,
            'job_id'  => $jobId,
            'message' => "The task to remove and reassign value '{$currentLabel}' has been queued.",
        ];
    }

    private static function hasStageMetadataFields(AbstractPicklistValueDto $dto): bool
    {
        return trim($dto->stageCategory) !== ''
            || $dto->defaultProbability !== null
            || $dto->slaMaxHours !== null
            || $dto->requiresReasonPicklistId !== null
            || $dto->stageHint !== null
            || $dto->hasLockPolicyInput
            || $dto->locksRecordEdit === 1
            || $dto->isLockIrreversible === 1
            || $dto->requiredTransitionAction !== null
            || $dto->unlockAction !== null
            || $dto->lockExemptFields !== null;
    }

    /** @return array<string, int|string|null> */
    private static function extractStagePayload(AbstractPicklistValueDto $dto): array
    {
        $locksEdit = ($dto->locksRecordEdit === 1 || $dto->isLockIrreversible === 1) ? 1 : 0;

        return [
            'stage_category'              => $dto->stageCategory !== '' ? $dto->stageCategory : 'open',
            'default_probability'         => $dto->defaultProbability,
            'sla_max_hours'               => $dto->slaMaxHours,
            'requires_reason_picklist_id' => $dto->requiresReasonPicklistId,
            'stage_hint'                  => $dto->stageHint,
            'locks_record_edit'           => $locksEdit,
            'is_lock_irreversible'        => $dto->isLockIrreversible === 1 ? 1 : 0,
            'required_transition_action'  => $dto->requiredTransitionAction,
            'unlock_action'               => $dto->unlockAction,
            'lock_exempt_fields_json'     => $dto->encodeLockExemptFieldsJson(),
        ];
    }
}
