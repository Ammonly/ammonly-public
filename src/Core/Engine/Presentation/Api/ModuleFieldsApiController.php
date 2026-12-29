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
use App\Core\Engine\Application\Service\ModuleConfigurationApplicationService;
use App\Core\Engine\Application\Service\ModuleFieldCreationService;
use App\Core\Engine\Application\Service\ModuleFieldReorderService;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Api\Dto\ReorderModuleFieldsRequestDto;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API Controller for managing module fields and form layout schemas.
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class ModuleFieldsApiController
{
    use ApiResponseTrait;

    private const string ERR_UNAUTHENTICATED = 'Authentication required.';
    private const string ERR_ACCESS_DENIED = 'Access denied.';
    private const string ERR_FIELD_NOT_FOUND = 'Field not found.';
    private const string ERR_SYSTEM_FIELD = 'System fields cannot be deleted.';
    private const string ERR_INVALID_ORDER = 'Invalid field order payload.';

    private ModuleConfigurationApplicationService $configService;
    private RequestValidationService $validationService;

    public function __construct(
        object $repoOrPdo,
        private Psr17Factory $psr17,
        ?object $metadataRepo = null,
        ?ModuleFieldReorderService $reorderService = null,
        ?ModuleFieldCreationService $creationService = null,
        ?string $tablePrefix = null,
        ?RequestValidationService $validationService = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
        $this->configService = ModuleConfigurationApplicationService::forFields(
            $repoOrPdo,
            $metadataRepo,
            $reorderService,
            $creationService,
            $tablePrefix,
            $this->permissionGuard
        );
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /** Lists all fields belonging to a specific module along with section grouping data. */
    public function list(
        int $moduleId,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_UNAUTHENTICATED], 401);
        }
        if ($this->permissionGuard === null || !$this->permissionGuard->canView($ctx, 'system_modules')) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_ACCESS_DENIED], 403);
        }
        $listing = $this->configService->listFieldsWithSections($moduleId);

        return $this->jsonResponse([
            'success'  => true,
            'data'     => $listing['data'],
            'sections' => $listing['sections'],
        ]);
    }

    /** Updates the sort order and section assignment of fields via SortableJS drag & drop. */
    public function reorder(
        ServerRequestInterface $request,
        int $moduleId,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $validated = $this->validateFieldManageDto($request, $context, ReorderModuleFieldsRequestDto::class);
        if ($validated instanceof ResponseInterface) {
            return $validated;
        }
        /** @var PermissionContext $ctx */
        /** @var ReorderModuleFieldsRequestDto $dto */
        [$ctx, $dto] = $validated;

        try {
            $updatedCount = $this->configService->reorderFields($dto->toReorderPayload(), $moduleId, $ctx);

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
        ?PermissionContext $context = null,
    ): ResponseInterface {
        if ($err = $this->guardManageAccess($request, $context)) {
            return $err;
        }

        return match ($this->configService->deleteField($moduleId, $fieldId)) {
            'not_found' => $this->jsonResponse(['success' => false, 'error' => self::ERR_FIELD_NOT_FOUND], 404),
            'system'    => $this->jsonResponse(['success' => false, 'error' => self::ERR_SYSTEM_FIELD], 403),
            default     => $this->jsonResponse(['success' => true, 'data' => ['deleted_id' => $fieldId]]),
        };
    }

    public function toggleGlobalSearch(
        int $moduleId,
        int $fieldId,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        return $this->toggleFieldFlag($moduleId, $fieldId, 'is_global_search', $request, $context);
    }

    public function toggleQuickCreate(
        int $moduleId,
        int $fieldId,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        return $this->toggleFieldFlag($moduleId, $fieldId, 'is_quick_create', $request, $context);
    }

    public function updateDisplayMode(
        ServerRequestInterface $request,
        int $moduleId,
        int $fieldId,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $validated = $this->validateFieldManageDto($request, $context, UpdateFieldDisplayModeDto::class);
        if ($validated instanceof ResponseInterface) {
            return $validated;
        }
        /** @var UpdateFieldDisplayModeDto $dto */
        [, $dto] = $validated;
        $displayMode = $dto->getResolvedMode();
        if (!$this->configService->updateFieldDisplayMode($moduleId, $fieldId, $displayMode)) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_FIELD_NOT_FOUND], 404);
        }

        return $this->jsonResponse([
            'success' => true,
            'data'    => ['field_id' => $fieldId, 'form_display_mode' => $displayMode],
        ]);
    }

    public function create(
        ServerRequestInterface $request,
        int $moduleId,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $validated = $this->validateFieldManageDto($request, $context, CreateModuleFieldDto::class);
        if ($validated instanceof ResponseInterface) {
            return $validated;
        }
        /** @var CreateModuleFieldDto $dto */
        [$ctx, $dto] = $validated;
        $result = $this->configService->createField($moduleId, $dto->toArray(), $ctx);

        return $this->jsonResponse($result, !empty($result['success']) ? 201 : 422);
    }

    private function guardManageAccess(
        ?ServerRequestInterface $request,
        ?PermissionContext $context,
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
        string $dtoClass,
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
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $preErr = $this->guardManageAccess($request, $context)
            ?? (!in_array($columnName, ['is_global_search', 'is_quick_create'], true)
                ? $this->jsonResponse(['success' => false, 'error' => 'Invalid column name'], 400)
                : null);
        if ($preErr !== null) {
            return $preErr;
        }
        $newVal = $this->configService->toggleFieldFlag($moduleId, $fieldId, $columnName);
        if ($newVal === null) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_FIELD_NOT_FOUND], 404);
        }

        return $this->jsonResponse([
            'success' => true,
            'data'    => ['field_id' => $fieldId, $columnName => $newVal],
        ]);
    }

    private function resolveContext(
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null,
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
        return $this->permissionGuard !== null
            && ($this->permissionGuard->canAction($ctx, 'manage_fields', 'system_modules')
                || $this->permissionGuard->canTool($ctx, 'module_builder'));
    }

    /** @param array<string, mixed> $payload */
    private function jsonResponse(array $payload, int $status = 200): ResponseInterface
    {
        return $this->buildJsonResponse($this->psr17, $payload, $status);
    }
}
