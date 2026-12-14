<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Action\Application\Service\ActionRegistryService;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\BulkActionService;
use App\Core\Engine\Application\Service\BulkActionSqlExecutor;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Factory\EnginePresentationWiringFactory;
use App\Core\Engine\Presentation\Api\Dto\BulkActionRequestDto;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Handles bulk actions, bulk editable fields, and enqueueing mass operations.
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class RecordBulkActionsApiController
{
    use ApiResponseTrait;

    private RequestValidationService $validationService;

    public function __construct(
        private UniversalCrudService $crudService,
        private Psr17Factory $psr17,
        private ?BulkActionService $bulkActionService = null,
        private ?ActionRegistryService $actionRegistryService = null,
        ?RequestValidationService $validationService = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /**
     * Lists active bulk actions configured for the module.
     */
    public function actionBulkActionsList(string $moduleName, PermissionContext $context): ResponseInterface
    {
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
            $module = $this->crudService->getMetadataRepository()->findModule($moduleName);
            $guard = $this->crudService->getGuard();
            $guard->assertReadAccess($module, $context);

            $actionRegistry = $this->actionRegistryService
                ?? EnginePresentationWiringFactory::createActionRegistryService($this->crudService);

            $actions = array_values(array_filter(
                $actionRegistry->getBulkActions($moduleName),
                static fn($a): bool => $guard->canAction($context, $a->name, $moduleName)
            ));
            $serialized = array_map(static fn($a): array => $a->toArray(), $actions);

            return $this->jsonSuccess($this->psr17, [
                'actions' => $serialized,
                'total'   => count($serialized),
            ]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * Lists all picklist / editable fields suitable for bulk editing in the module.
     */
    public function actionBulkEditableFields(string $moduleName, PermissionContext $context): ResponseInterface
    {
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
            $guard = $this->crudService->getGuard();
            $module = $this->crudService->getMetadataRepository()->findModule($moduleName);
            $guard->assertReadAccess($module, $context);

            $fields = $this->crudService->getMetadataRepository()->findFields($module->id);
            $editable = [];

            foreach ($fields as $field) {
                if (in_array(strtolower($field->fieldKey), BulkActionSqlExecutor::PROTECTED_BULK_COLUMNS, true)) {
                    continue;
                }
                $isPicklist = in_array($field->uitypeName, ['single_select', 'picklist'], true)
                    || !empty($field->filterOptions);

                if (
                    $isPicklist
                    && !$field->isReadonly
                    && !$field->isSystem
                    && $guard->canField($context, $moduleName, $field->fieldKey, 'write')
                ) {
                    $editable[] = [
                        'field_key' => $field->fieldKey,
                        'label'     => $field->label,
                        'uitype'    => $field->uitypeName,
                        'options'   => $field->filterOptions,
                        'mandatory' => $field->isMandatory,
                    ];
                }
            }

            return $this->jsonSuccess($this->psr17, [
                'fields' => $editable,
                'total'  => count($editable),
            ]);
        } catch (\Exception $e) {
            return $this->handleException($e);
        }
    }

    /**
     * Executes a mass bulk action (edit, archive, restore, delete) with strict limit & BOLA guards.
     */
    public function actionBulkAction(
        ServerRequestInterface $request,
        string $moduleName,
        PermissionContext $context
    ): ResponseInterface {
        try {
            $prepared = $this->prepareAuthorizedBulkExecution($request, $moduleName, $context);
            if ($prepared instanceof ResponseInterface) {
                return $prepared;
            }
            [$module, $bulkService, $actionType, $validatedIds, $updates] = $prepared;

            $guard = $this->crudService->getGuard();
            $this->assertBulkRecordOwnership($moduleName, $validatedIds, $actionType, $context);

            $result = $bulkService->executeBulkAction(
                $moduleName,
                $actionType,
                $validatedIds,
                $updates,
                $context->actorUserId,
                $context,
                $guard
            );
            $this->crudService->invalidateNavigation($moduleName, $module->tableName);

            return $this->jsonSuccess($this->psr17, $result, 200);
        } catch (\Exception $e) {
            return $this->handleException($e, $request);
        }
    }

    /**
     * @return ResponseInterface|array{
     *     0: ModuleMetadata, 1: BulkActionService, 2: string, 3: list<int>, 4: array<string, mixed>
     * }
     */
    private function prepareAuthorizedBulkExecution(
        ServerRequestInterface $request,
        string $moduleName,
        PermissionContext $context
    ): ResponseInterface|array {
        if (!$context->isAuthenticated()) {
            return $this->jsonError($this->psr17, 'Authentication required.', 401);
        }
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $query = $request->getQueryParams();
        $rawLevel = $query['level'] ?? ($query['tier'] ?? null);
        CrossTierBoundaryGuard::assertAndResolveLevel($rawLevel !== null ? (string) $rawLevel : null, $context);

        $guard = $this->crudService->getGuard();
        $module = $this->crudService->getMetadataRepository()->findModule($moduleName);
        $guard->assertWriteAccess($module, $context);

        $valResult = $this->validationService->validateRequest($request, BulkActionRequestDto::class);
        $dto = $valResult->getDto();
        if (!$valResult->isValid() || !($dto instanceof BulkActionRequestDto)) {
            return $this->jsonError(
                $this->psr17,
                $valResult->getFirstError() ?? 'Invalid bulk action payload.',
                422
            );
        }

        return $this->buildBoundedBulkExecutionTuple($guard, $module, $moduleName, $dto, $context);
    }

    /**
     * @return ResponseInterface|array{
     *     0: ModuleMetadata, 1: BulkActionService, 2: string, 3: list<int>, 4: array<string, mixed>
     * }
     */
    private function buildBoundedBulkExecutionTuple(
        PermissionGuard $guard,
        ModuleMetadata $module,
        string $moduleName,
        BulkActionRequestDto $dto,
        PermissionContext $context
    ): ResponseInterface|array {
        $actionType = $dto->resolveActionType();
        $validatedIds = $dto->resolvePositiveRecordIds();
        $bulkService = $this->bulkActionService
            ?? EnginePresentationWiringFactory::createBulkActionService($this->crudService);
        $bulkLimit = max(1, $bulkService->getBulkEditLimit());

        if (count($validatedIds) > $bulkLimit) {
            return $this->jsonError(
                $this->psr17,
                sprintf('Bulk action exceeds maximum allowed limit of %d records.', $bulkLimit),
                422
            );
        }

        $this->assertActionCapability($guard, $module, $moduleName, $actionType, $context);
        $updates = $this->authorizeAndSanitizeBulkUpdates(
            $moduleName,
            $module,
            $actionType,
            $dto->resolveUpdates(),
            $validatedIds,
            $context
        );

        return [$module, $bulkService, $actionType, $validatedIds, $updates];
    }

    private function assertActionCapability(
        PermissionGuard $guard,
        ModuleMetadata $module,
        string $moduleName,
        string $actionType,
        PermissionContext $context
    ): void {
        if ($actionType === 'bulk_delete') {
            $guard->assertDeleteAccess($module, $context);
            return;
        }
        if (
            in_array($actionType, ['bulk_archive', 'bulk_restore'], true)
            && !$guard->canAction($context, 'modify_special_access', $moduleName)
        ) {
            throw new PermissionDeniedException(
                'Only authorized actors can modify special access or lifecycle status in bulk.'
            );
        }
    }

    /**
     * @param array<string, mixed> $rawUpdates
     * @param list<int>            $validatedIds
     * @return array<string, mixed>
     */
    private function authorizeAndSanitizeBulkUpdates(
        string $moduleName,
        ModuleMetadata $module,
        string $actionType,
        array $rawUpdates,
        array $validatedIds,
        PermissionContext $context
    ): array {
        if ($actionType !== 'bulk_edit') {
            return [];
        }

        $guard = $this->crudService->getGuard();
        if (array_key_exists('owner', $rawUpdates) && !$guard->canAction($context, 'change_owner', $moduleName)) {
            throw new PermissionDeniedException('Insufficient permissions to change record owner.');
        }

        $fields = $this->crudService->getMetadataRepository()->findFields($module->id);
        $fieldMap = [];
        foreach ($fields as $f) {
            $fieldMap[$f->fieldKey] = $f;
        }

        $sanitized = [];
        foreach ($rawUpdates as $fieldKey => $value) {
            $key = (string) $fieldKey;
            if ($this->shouldPersistBulkField($key, $fieldMap[$key] ?? null, $moduleName, $context, $guard)) {
                $field = $fieldMap[$key] ?? null;
                $sanitized[$key] = $field !== null
                    ? $this->crudService->getTransformers()->transformWrite($value, $field)
                    : $value;
            }
        }

        if ($rawUpdates !== [] && $sanitized === []) {
            throw new PermissionDeniedException('Insufficient field write permissions for bulk edit.');
        }
        $this->validateSanitizedBulkTargets($moduleName, $module, $fields, $sanitized, $validatedIds, $context);

        return $sanitized;
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $sanitized
     * @param list<int>                 $validatedIds
     */
    private function validateSanitizedBulkTargets(
        string $moduleName,
        ModuleMetadata $module,
        array $fields,
        array $sanitized,
        array $validatedIds,
        PermissionContext $context
    ): void {
        if ($sanitized === []) {
            return;
        }
        foreach ($validatedIds as $targetId) {
            $snapshot = $targetId > 0 ? $this->crudService->read($moduleName, $targetId, $context) : [];
            $this->crudService->getValidator()->validate(
                $fields,
                $sanitized,
                $module->tableName,
                $targetId,
                $snapshot,
                $context
            );
        }
    }

    private function shouldPersistBulkField(
        string $key,
        ?FieldMetadata $field,
        string $moduleName,
        PermissionContext $context,
        PermissionGuard $guard
    ): bool {
        if (in_array(strtolower($key), BulkActionSqlExecutor::PROTECTED_BULK_COLUMNS, true)) {
            return false;
        }
        if ($key !== 'owner') {
            if ($field === null) {
                return false;
            }
            if ($field->isReadonly || $field->isSystem) {
                throw new PermissionDeniedException(sprintf(
                    'Field "%s" is read-only or system-protected and cannot be bulk-edited.',
                    $key
                ));
            }
        }

        return $guard->canField($context, $moduleName, $key, 'write');
    }

    /** @param list<int> $recordIds */
    private function assertBulkRecordOwnership(
        string $moduleName,
        array $recordIds,
        string $actionType,
        PermissionContext $context
    ): void {
        $operation = $actionType === 'bulk_delete' ? 'delete' : 'update';
        foreach ($recordIds as $recordId) {
            if ($recordId > 0 && !$this->crudService->canAccessRecord($moduleName, $recordId, $context, $operation)) {
                throw new PermissionDeniedException(sprintf(
                    'Insufficient record permissions for #%d in module "%s".',
                    $recordId,
                    $moduleName
                ));
            }
        }
    }

    private function handleException(\Exception $e, ?ServerRequestInterface $request = null): ResponseInterface
    {
        return $this->handleApiException($this->psr17, $e, $request);
    }
}
