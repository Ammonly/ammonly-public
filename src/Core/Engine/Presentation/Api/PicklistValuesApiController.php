<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Dto\AbstractPicklistValueDto;
use App\Core\Engine\Application\Dto\CreatePicklistValueDto;
use App\Core\Engine\Application\Dto\UpdatePicklistValueDto;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\PicklistLockPolicyAuditService;
use App\Core\Engine\Application\Service\PicklistValuePersistenceHelper;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\AuditRepositoryInterface;
use App\Core\Engine\Domain\Repository\PicklistValueRepositoryInterface;
use App\Core\Engine\Infrastructure\Factory\EnginePresentationWiringFactory;
use App\Core\Engine\Presentation\Api\Dto\DeletePicklistValueRequestDto;
use App\Core\Engine\Presentation\Api\Dto\ReorderPicklistValuesRequestDto;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Automation\Queue\Application\Handler\PicklistValueReassignHandler;
use App\Modules\Automation\Queue\Domain\Repository\QueueRepositoryInterface;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Picklist Values Management REST and HTMX API Controller.
 *
 * Provides endpoints for managing picklist dictionary options (CRUD, SortableJS reordering,
 * and safe deletion with record value reassignment).
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class PicklistValuesApiController
{
    use ApiResponseTrait;

    private const string ERR_UNAUTHENTICATED = 'Authentication required.';
    private const string ERR_ACCESS_DENIED = 'Access denied.';
    private const string ERR_SYSTEM_PICKLIST = 'System picklist values cannot be modified.';
    private const string ERR_INVALID_STAGE_CAT = 'Invalid stage category.';
    private const string MOD_PICKLISTS = 'system_picklists';

    private PicklistValueRepositoryInterface $repository;
    private PicklistValuePersistenceHelper $helper;
    private PicklistLockPolicyAuditService $lockAuditService;
    private ?QueueRepositoryInterface $queueRepository;
    private RequestValidationService $validationService;

    public function __construct(
        object $repoOrPdo,
        private Psr17Factory $psr17,
        ?PicklistValuePersistenceHelper $helper = null,
        ?string $tablePrefix = null,
        ?QueueRepositoryInterface $queueRepo = null,
        ?RequestValidationService $validationService = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
        ?AuditRepositoryInterface $auditRepo = null,
    ) {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->repository = EnginePresentationWiringFactory::resolvePicklistValueRepository($repoOrPdo, $prefix);
        $this->helper = $helper
            ?? EnginePresentationWiringFactory::createPicklistValuePersistenceHelper($repoOrPdo, $prefix);
        $this->lockAuditService = EnginePresentationWiringFactory::createPicklistLockPolicyAuditService(
            $repoOrPdo, $prefix, $this->repository, $auditRepo
        );
        $this->queueRepository = $queueRepo ?? EnginePresentationWiringFactory::resolveQueueRepository($repoOrPdo);
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /** Lists all values for a specific picklist. */
    public function list(
        int|string $id = 0, int|string|null $picklistId = null,
        ?ServerRequestInterface $request = null, ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_UNAUTHENTICATED], 401);
        }
        if ($this->permissionGuard === null || !$this->permissionGuard->canView($ctx, self::MOD_PICKLISTS)) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_ACCESS_DENIED], 403);
        }
        $targetId = (int) ($picklistId ?? $id);

        return $this->jsonResponse(['success' => true, 'data' => $this->repository->listByPicklistId($targetId)]);
    }

    /** Creates a new picklist value. */
    public function create(
        ServerRequestInterface $request, int|string $id = 0,
        ?PermissionContext $context = null, int|string|null $picklistId = null,
    ): ResponseInterface {
        $targetId = (int) ($picklistId ?? $id);
        $ctxOrErr = $this->guardPicklistMutation($request, $context, 'create', $targetId);
        if ($ctxOrErr instanceof ResponseInterface) {
            return $ctxOrErr;
        }
        $dtoOrErr = $this->validateCreatePicklistDto($request, $targetId);
        if ($dtoOrErr instanceof ResponseInterface) {
            return $dtoOrErr;
        }
        [$dto, $value] = $dtoOrErr;
        if ($dto->isDefault === 1) {
            $this->helper->resetDefaultPicklistValue($targetId);
        }
        $nextSort = $this->helper->fetchNextSortOrder($targetId);
        $stagePayload = $this->extractStagePayload($dto);
        $createdId = $this->repository->createValue($targetId, [
            'value' => $value, 'short_code' => $dto->shortCode, 'label' => $dto->label,
            'sort_order' => $nextSort, 'color' => $dto->color, 'icon_class' => $dto->iconClass,
            'is_default' => $dto->isDefault, 'is_editable' => $dto->isEditable, 'is_active' => $dto->isActive,
        ] + $stagePayload, $ctxOrErr->actorUserId);
        $this->lockAuditService->recordCreateAuditIfLocked($targetId, $value, $dto, $ctxOrErr);

        return $this->jsonResponse([
            'success' => true,
            'data'    => [
                'id' => $createdId, 'picklist_id' => $targetId, 'value' => $value,
                'short_code' => $dto->shortCode, 'label' => $dto->label, 'color' => $dto->color,
                'icon_class' => $dto->iconClass, 'is_default' => $dto->isDefault,
                'is_active' => $dto->isActive, 'sort_order' => $nextSort,
            ] + $stagePayload,
        ], 201);
    }

    /** @return array{0: CreatePicklistValueDto, 1: string}|ResponseInterface */
    private function validateCreatePicklistDto(
        ServerRequestInterface $request,
        int $targetId
    ): array|ResponseInterface {
        $valResult = $this->validationService->validateRequest($request, CreatePicklistValueDto::class);
        if (!$valResult->isValid() || !($valResult->dto instanceof CreatePicklistValueDto)) {
            return $this->jsonResponse([
                'success' => false,
                'error'   => $valResult->getFirstError() ?? 'Invalid picklist value payload.',
            ], 422);
        }
        $dto = $valResult->dto;
        $value = $dto->value !== '' ? $dto->value : $this->helper->slugify($dto->label);
        $error = $this->helper->validateValueInput($targetId, $dto->label, $value, $dto->shortCode)
            ?? (!$dto->isValidStageCategory() ? self::ERR_INVALID_STAGE_CAT : null)
            ?? $this->lockAuditService->validateCreateConfirmation($dto, '', $value, $targetId);

        return $error !== null ? $this->jsonResponse(['success' => false, 'error' => $error], 422) : [$dto, $value];
    }

    /** Updates an existing picklist value. */
    public function update(
        ServerRequestInterface $request, int|string $id = 0, int|string $valId = 0,
        int|string|null $picklistId = null, int|string|null $valueId = null, ?PermissionContext $context = null,
    ): ResponseInterface {
        $actualPicklistId = (int) ($picklistId ?? $id);
        $actualValueId = (int) ($valueId ?? $valId);
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_UNAUTHENTICATED], 401);
        }
        if ($this->permissionGuard === null || !$this->permissionGuard->canAction($ctx, 'edit', self::MOD_PICKLISTS)) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_ACCESS_DENIED], 403);
        }

        return $this->helper->isSystemPicklist($actualPicklistId)
            ? $this->updateSystemPicklistStageMetadata($request, $actualPicklistId, $actualValueId, $ctx)
            : $this->updateCustomPicklistValue($request, $actualPicklistId, $actualValueId, $ctx);
    }

    private function updateSystemPicklistStageMetadata(
        ServerRequestInterface $request,
        int $picklistId,
        int $valueId,
        PermissionContext $ctx,
    ): ResponseInterface {
        $valResult = $this->validationService->validateRequest($request, UpdatePicklistValueDto::class);
        $dto = $valResult->dto instanceof UpdatePicklistValueDto ? $valResult->dto : null;
        if ($dto === null || !$this->hasStageMetadataFields($dto)) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_SYSTEM_PICKLIST], 403);
        }
        [$confirmErr, $previous] = $dto->isValidStageCategory()
            ? $this->lockAuditService->validateUpdateConfirmation($picklistId, $valueId, $dto)
            : [self::ERR_INVALID_STAGE_CAT, null];
        if ($confirmErr !== null) {
            return $this->jsonResponse(['success' => false, 'error' => $confirmErr], 422);
        }
        $this->repository->updateStageMetadata($valueId, $picklistId, $this->extractStagePayload($dto));
        $this->lockAuditService->recordUpdateAuditIfChanged($picklistId, $previous, '', $dto, $ctx);

        return $this->jsonResponse(['success' => true]);
    }

    private function updateCustomPicklistValue(
        ServerRequestInterface $request,
        int $actualPicklistId,
        int $actualValueId,
        PermissionContext $ctx,
    ): ResponseInterface {
        $valResult = $this->validationService->validateRequest($request, UpdatePicklistValueDto::class);
        if (!$valResult->isValid() || !($valResult->dto instanceof UpdatePicklistValueDto)) {
            return $this->jsonResponse([
                'success' => false,
                'error'   => $valResult->getFirstError() ?? 'Invalid picklist value payload.',
            ], 422);
        }
        $dto = $valResult->dto;
        $value = $dto->value !== '' ? $dto->value : $this->helper->slugify($dto->label);

        $error = $this->helper->validateValueInput(
            $actualPicklistId, $dto->label, $value, $dto->shortCode, $actualValueId
        ) ?? ($dto->stageCategory !== '' && !$dto->isValidStageCategory() ? self::ERR_INVALID_STAGE_CAT : null);
        [$confirmErr, $previous] = $error === null
            ? $this->lockAuditService->validateUpdateConfirmation($actualPicklistId, $actualValueId, $dto)
            : [$error, null];
        if ($confirmErr !== null) {
            return $this->jsonResponse(['success' => false, 'error' => $confirmErr], 422);
        }
        if ($dto->isDefault === 1) {
            $this->helper->resetDefaultPicklistValue($actualPicklistId);
        }

        $this->repository->updateValue($actualValueId, $actualPicklistId, [
            'value' => $value, 'short_code' => $dto->shortCode, 'label' => $dto->label,
            'color' => $dto->color, 'icon_class' => $dto->iconClass, 'is_default' => $dto->isDefault,
            'is_editable' => $dto->isEditable, 'is_active' => $dto->isActive,
        ] + $this->extractStagePayload($dto));
        $this->lockAuditService->recordUpdateAuditIfChanged($actualPicklistId, $previous, $value, $dto, $ctx);

        return $this->jsonResponse(['success' => true]);
    }

    private function hasStageMetadataFields(AbstractPicklistValueDto $dto): bool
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
    private function extractStagePayload(AbstractPicklistValueDto $dto): array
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

    /** Deletes a picklist value with optional record value reassignment. */
    public function delete(
        ServerRequestInterface $request, int|string $id = 0, int|string $valId = 0,
        int|string|null $picklistId = null, int|string|null $valueId = null, ?PermissionContext $context = null,
    ): ResponseInterface {
        $actualPicklistId = (int) ($picklistId ?? $id);
        $actualValueId = (int) ($valueId ?? $valId);
        $ctxOrErr = $this->guardPicklistMutation($request, $context, 'delete', $actualPicklistId);
        if ($ctxOrErr instanceof ResponseInterface) {
            return $ctxOrErr;
        }
        $currentRecord = $this->repository->findValue($actualValueId, $actualPicklistId);
        $valResult = $currentRecord
            ? $this->validationService->validateRequest($request, DeletePicklistValueRequestDto::class)
            : null;
        $dto = $valResult !== null && $valResult->isValid() && $valResult->dto instanceof DeletePicklistValueRequestDto
            ? $valResult->dto : null;
        if (!$currentRecord || $dto === null) {
            return $currentRecord
                ? $this->jsonResponse([
                    'success' => false,
                    'error'   => $valResult?->getFirstError() ?? 'Invalid reassignment target.',
                ], 422)
                : $this->jsonResponse(['success' => false, 'error' => 'Picklist value not found.'], 404);
        }

        return $this->enqueuePicklistValueDeletion($actualPicklistId, $actualValueId, $currentRecord, $dto);
    }

    /** @param array<string, mixed> $currentRecord */
    private function enqueuePicklistValueDeletion(
        int $actualPicklistId, int $actualValueId, array $currentRecord, DeletePicklistValueRequestDto $dto,
    ): ResponseInterface {
        $reassignToId = $dto->reassignToValueId;
        $targetValCode = ($reassignToId !== null && $reassignToId !== $actualValueId)
            ? $this->repository->getValueCode($reassignToId, $actualPicklistId) : null;
        $this->repository->markPendingDelete($actualValueId, $actualPicklistId);
        $currentLabel = (string) ($currentRecord['label'] ?? '');
        $jobId = $this->queueRepository?->enqueue(
            PicklistValueReassignHandler::JOB_TYPE,
            "Reassign and delete: {$currentLabel}",
            [
                'picklist_id' => $actualPicklistId, 'old_value_id' => $actualValueId,
                'new_value_id' => $reassignToId, 'old_value_code' => (string) ($currentRecord['value'] ?? ''),
                'new_value_code' => $targetValCode !== null ? (string) $targetValCode : null,
            ]
        ) ?? 0;

        return $this->jsonResponse([
            'success' => true, 'queued' => true, 'job_id' => $jobId,
            'message' => "The task to remove and reassign value '{$currentLabel}' has been queued.",
        ]);
    }

    /** Reorders picklist values based on array of IDs. */
    public function reorder(
        ServerRequestInterface $request, int|string $id = 0,
        int|string|null $picklistId = null, ?PermissionContext $context = null,
    ): ResponseInterface {
        $actualPicklistId = (int) ($picklistId ?? $id);
        $ctxOrErr = $this->guardPicklistMutation($request, $context, 'edit', $actualPicklistId);
        if ($ctxOrErr instanceof ResponseInterface) {
            return $ctxOrErr;
        }

        $valResult = $this->validationService->validateRequest($request, ReorderPicklistValuesRequestDto::class);
        if (!$valResult->isValid() || !($valResult->dto instanceof ReorderPicklistValuesRequestDto)) {
            return $this->jsonResponse([
                'success' => false,
                'error'   => $valResult->getFirstError() ?? 'Order array is required.',
            ], 422);
        }

        $this->repository->reorderValues($actualPicklistId, $valResult->dto->order);

        return $this->jsonResponse(['success' => true]);
    }

    private function guardPicklistMutation(
        ServerRequestInterface $request,
        ?PermissionContext $context,
        string $action,
        int $picklistId
    ): PermissionContext|ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_UNAUTHENTICATED], 401);
        }
        $deniedMsg = null;
        if ($this->permissionGuard === null || !$this->permissionGuard->canAction($ctx, $action, self::MOD_PICKLISTS)) {
            $deniedMsg = self::ERR_ACCESS_DENIED;
        } elseif ($this->helper->isSystemPicklist($picklistId)) {
            $deniedMsg = self::ERR_SYSTEM_PICKLIST;
        }

        return $deniedMsg !== null ? $this->jsonResponse(['success' => false, 'error' => $deniedMsg], 403) : $ctx;
    }

    private function resolveContext(
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null
    ): ?PermissionContext {
        if ($context !== null) {
            return $context;
        }
        if ($request === null) {
            return null;
        }
        $attr = $request->getAttribute('permission_context');

        return $attr instanceof PermissionContext ? $attr : $this->contextFactory?->createFromRequest($request);
    }

    /** @param array<string, mixed> $payload */
    private function jsonResponse(array $payload, int $status = 200): ResponseInterface
    {
        return $this->buildJsonResponse($this->psr17, $payload, $status);
    }
}
