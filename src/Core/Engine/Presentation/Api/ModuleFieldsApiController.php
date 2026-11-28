<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\DatabaseErrorSanitizer;
use App\Core\Engine\Application\Dto\CreateModuleFieldDto;
use App\Core\Engine\Application\Dto\UpdateFieldDisplayModeDto;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\ModuleFieldCreationService;
use App\Core\Engine\Application\Service\ModuleFieldReorderService;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Domain\Repository\ModuleFieldsRepositoryInterface;
use App\Core\Engine\Infrastructure\Factory\EnginePresentationWiringFactory;
use App\Core\Engine\Presentation\Api\Dto\ReorderModuleFieldsRequestDto;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use App\Shared\Utils\JsonArrayHelper;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API Controller for managing module fields and form layout schemas.
 *
 * Handled routes:
 *   GET    /api/v1/engine/{moduleId}/fields          -> list()
 *   POST   /api/v1/engine/{moduleId}/fields          -> create()
 *   PUT    /api/v1/engine/{moduleId}/fields/reorder  -> reorder()
 *   DELETE /api/v1/engine/{moduleId}/fields/{fieldId}-> delete()
 *   POST   /api/v1/engine/{moduleId}/fields/{fieldId}/toggle-search -> toggleGlobalSearch()
 *   POST   /api/v1/engine/{moduleId}/fields/{fieldId}/toggle-quick-create -> toggleQuickCreate()
 *   POST   /api/v1/engine/{moduleId}/fields/{fieldId}/display-mode -> updateDisplayMode()
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class ModuleFieldsApiController
{
    use ApiResponseTrait;
    use ModuleConfigApiControllerTrait;

    private const string ERR_UNAUTHENTICATED = 'Authentication required.';
    private const string ERR_ACCESS_DENIED = 'Access denied.';
    private const string ERR_FIELD_NOT_FOUND = 'Field not found.';
    private const string ERR_SYSTEM_FIELD = 'System fields cannot be deleted.';
    private const string ERR_INVALID_ORDER = 'Invalid field order payload.';

    private ModuleFieldsRepositoryInterface $repository;
    private ModuleFieldReorderService $reorderService;
    private ModuleFieldCreationService $creationService;
    private RequestValidationService $validationService;

    public function __construct(
        object $repoOrPdo,
        private Psr17Factory $psr17,
        private ?MetadataRepositoryInterface $metadataRepo = null,
        ?ModuleFieldReorderService $reorderService = null,
        ?ModuleFieldCreationService $creationService = null,
        ?string $tablePrefix = null,
        ?RequestValidationService $validationService = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->repository = EnginePresentationWiringFactory::resolveModuleFieldsRepository($repoOrPdo, $prefix);
        $this->reorderService = $reorderService
            ?? EnginePresentationWiringFactory::createModuleFieldReorderService(
                $repoOrPdo,
                $prefix,
                $this->permissionGuard
            );
        $this->creationService = $creationService
            ?? EnginePresentationWiringFactory::createModuleFieldCreationService($repoOrPdo, $prefix);
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /** Lists all fields belonging to a specific module along with section grouping data. */
    public function list(
        int $moduleId,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_UNAUTHENTICATED], 401);
        }
        if ($this->permissionGuard === null || !$this->permissionGuard->canView($ctx, 'system_modules')) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_ACCESS_DENIED], 403);
        }

        $rows = $this->repository->listFields($moduleId);
        foreach ($rows as &$row) {
            $rules = !empty($row['validation_rules'])
                ? JsonArrayHelper::decode((string) $row['validation_rules'])
                : [];
            $row['form_display_mode'] = $rules['form_display_mode']
                ?? $rules['display_mode']
                ?? (in_array($row['field_key'], ['name', 'subject', 'label', 'title'], true)
                    ? 'value_only'
                    : 'icon_label_value');
        }
        unset($row);

        return $this->jsonResponse([
            'success'  => true,
            'data'     => $rows,
            'sections' => $this->repository->listSections($moduleId),
        ]);
    }

    /** Updates the sort order and section assignment of fields via SortableJS drag & drop. */
    public function reorder(
        ServerRequestInterface $request,
        int $moduleId,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $validated = $this->validateFieldManageDto($request, $context, ReorderModuleFieldsRequestDto::class);
        if ($validated instanceof ResponseInterface) {
            return $validated;
        }
        /** @var PermissionContext $ctx */
        /** @var ReorderModuleFieldsRequestDto $dto */
        [$ctx, $dto] = $validated;

        try {
            $updatedCount = $this->reorderService->reorder($dto->toReorderPayload(), $moduleId, $ctx);
            if ($updatedCount !== -1) {
                $this->invalidateCache($moduleId);
            }

            return $updatedCount === -1
                ? $this->jsonResponse(['success' => false, 'error' => self::ERR_INVALID_ORDER], 422)
                : $this->jsonResponse(['success' => true, 'data' => ['updated_count' => $updatedCount]]);
        } catch (Exception $e) {
            return $this->jsonResponse(
                ['success' => false, 'error' => DatabaseErrorSanitizer::sanitizeServerException($e)],
                500
            );
        }
    }

    public function delete(
        int $moduleId,
        int $fieldId,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null
    ): ResponseInterface {
        if ($err = $this->guardManageAccess($request, $context)) {
            return $err;
        }

        $row = $this->repository->findField($moduleId, $fieldId);
        if ($err = $this->guardDeletableField($row)) {
            return $err;
        }

        $this->repository->deleteField($moduleId, $fieldId);
        $this->invalidateCache($moduleId);

        return $this->jsonResponse(['success' => true, 'data' => ['deleted_id' => $fieldId]]);
    }

    /** @param array<string, mixed>|null $row */
    private function guardDeletableField(?array $row): ?ResponseInterface
    {
        return match (true) {
            !$row => $this->jsonResponse(['success' => false, 'error' => self::ERR_FIELD_NOT_FOUND], 404),
            !empty($row['is_system']) => $this->jsonResponse(
                ['success' => false, 'error' => self::ERR_SYSTEM_FIELD],
                403
            ),
            default => null,
        };
    }

    public function toggleGlobalSearch(
        int $moduleId,
        int $fieldId,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null
    ): ResponseInterface {
        return $this->toggleFieldFlag($moduleId, $fieldId, 'is_global_search', $request, $context);
    }

    public function toggleQuickCreate(
        int $moduleId,
        int $fieldId,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null
    ): ResponseInterface {
        return $this->toggleFieldFlag($moduleId, $fieldId, 'is_quick_create', $request, $context);
    }

    public function updateDisplayMode(
        ServerRequestInterface $request,
        int $moduleId,
        int $fieldId,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $validated = $this->validateFieldManageDto($request, $context, UpdateFieldDisplayModeDto::class);
        if ($validated instanceof ResponseInterface) {
            return $validated;
        }
        /** @var UpdateFieldDisplayModeDto $dto */
        [, $dto] = $validated;
        $displayMode = $dto->getResolvedMode();

        $row = $this->repository->findValidationRules($moduleId, $fieldId);
        if (!$row) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_FIELD_NOT_FOUND], 404);
        }

        $rules = !empty($row['validation_rules'])
            ? JsonArrayHelper::decode((string) $row['validation_rules'])
            : [];
        $rules['form_display_mode'] = $displayMode;
        $this->repository->updateValidationRules($fieldId, (string) json_encode($rules, JSON_UNESCAPED_UNICODE));
        $this->invalidateCache($moduleId);

        return $this->jsonResponse([
            'success' => true,
            'data'    => ['field_id' => $fieldId, 'form_display_mode' => $displayMode],
        ]);
    }

    public function create(
        ServerRequestInterface $request,
        int $moduleId,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $validated = $this->validateFieldManageDto($request, $context, CreateModuleFieldDto::class);
        if ($validated instanceof ResponseInterface) {
            return $validated;
        }
        /** @var CreateModuleFieldDto $dto */
        [$ctx, $dto] = $validated;
        $result = $this->creationService->create($moduleId, $dto->toArray(), $ctx);
        if ($result['success']) {
            $this->invalidateCache($moduleId);
        }

        return $this->jsonResponse($result, $result['success'] ? 201 : 422);
    }

    private function guardManageAccess(
        ?ServerRequestInterface $request,
        ?PermissionContext $context
    ): ?ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_UNAUTHENTICATED], 401);
        }
        if (!$this->canManageFields($ctx)) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_ACCESS_DENIED], 403);
        }

        return null;
    }

    /**
     * @param class-string $dtoClass
     * @return array{0: PermissionContext, 1: object}|ResponseInterface
     */
    private function validateFieldManageDto(
        ServerRequestInterface $request,
        ?PermissionContext $context,
        string $dtoClass
    ): array|ResponseInterface {
        if ($err = $this->guardManageAccess($request, $context)) {
            return $err;
        }
        $ctx = $this->resolveContext($request, $context);
        assert($ctx instanceof PermissionContext);
        $valResult = $this->validationService->validateRequest($request, $dtoClass);

        return $valResult->isValid
            ? [$ctx, (object) $valResult->dto]
            : $this->jsonResponse(['success' => false, 'error' => $valResult->getFirstError()], 422);
    }

    private function toggleFieldFlag(
        int $moduleId,
        int $fieldId,
        string $columnName,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $preErr = $this->guardManageAccess($request, $context)
            ?? (!in_array($columnName, ['is_global_search', 'is_quick_create'], true)
                ? $this->jsonResponse(['success' => false, 'error' => 'Invalid column name'], 400)
                : null);
        if ($preErr !== null) {
            return $preErr;
        }
        $row = $this->repository->findFieldFlag($moduleId, $fieldId, $columnName);
        if (!$row) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_FIELD_NOT_FOUND], 404);
        }
        $newVal = !empty($row[$columnName]) ? 0 : 1;
        $this->repository->updateFieldFlag($fieldId, $columnName, $newVal);
        $this->invalidateCache($moduleId);

        return $this->jsonResponse([
            'success' => true,
            'data'    => ['field_id' => $fieldId, $columnName => $newVal],
        ]);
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

    private function canManageFields(PermissionContext $ctx): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canAction($ctx, 'manage_fields', 'system_modules')
            || $this->permissionGuard->canTool($ctx, 'module_builder');
    }

    private function invalidateCache(?int $moduleId = null): void
    {
        $this->invalidateMetadataCache($this->metadataRepo, $moduleId);
    }

    /** @param array<string, mixed> $payload */
    private function jsonResponse(array $payload, int $status = 200): ResponseInterface
    {
        return $this->buildJsonResponse($this->psr17, $payload, $status);
    }
}
