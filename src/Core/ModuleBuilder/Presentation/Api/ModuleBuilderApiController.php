<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\DatabaseErrorSanitizer;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\ModuleBuilder\Application\Dto\DeleteModuleRequestDto;
use App\Core\ModuleBuilder\Application\Dto\SaveModuleRequestDto;
use App\Core\ModuleBuilder\Application\Dto\SuggestFieldRequestDto;
use App\Core\ModuleBuilder\Application\Service\ExtensionPackageCatalogService;
use App\Core\ModuleBuilder\Application\Service\ModuleBuilderServiceInterface;
use App\Core\ModuleBuilder\Domain\Service\UiTypeMetadataCatalog;
use App\Core\ModuleBuilder\Infrastructure\Repository\SqlUiTypeCatalogLoader;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API Controller serving module builder endpoints (/api/v1/system/module-builder/...).
 *
 * Enforces fail-closed authentication, repository-backed CBAC via PermissionGuard,
 * and centralized DTO validation via RequestValidationService.
 *
 * @package App\Core\ModuleBuilder\Presentation\Api
 */
final readonly class ModuleBuilderApiController
{
    use ApiResponseTrait;

    private const string ERR_AUTH_REQUIRED = 'Authentication required.';
    private const string ERR_ACCESS_DENIED = 'Access denied.';

    private RequestValidationService $validationService;
    private ExtensionPackageCatalogService $extensionCatalogService;

    public function __construct(
        private ModuleBuilderServiceInterface $builderService,
        private Psr17Factory $psr17,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
        ?RequestValidationService $validationService = null,
        ?ExtensionPackageCatalogService $extensionCatalogService = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->extensionCatalogService = $extensionCatalogService ?? new ExtensionPackageCatalogService();
    }

    /** GET /api/v1/system/extensions/packages */
    public function extensionPackages(
        ServerRequestInterface $request,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctx = $this->resolvePermissionContext($request, $context);
        $denied = $this->guardContext($ctx, 'read');
        if ($denied !== null) {
            return $denied;
        }

        $query = $request->getQueryParams();
        $data = $this->extensionCatalogService->listPackages(
            (string) ($query['module'] ?? ''),
            (string) ($query['type'] ?? ''),
            (int) ($query['page'] ?? 1),
            (int) ($query['limit'] ?? 25),
        );

        return $this->jsonSuccess($this->psr17, $data);
    }

    /** GET /api/v1/system/module-builder/metadata-options */
    public function metadataOptions(
        ServerRequestInterface $request,
        ?PermissionContext $context = null
    ): ResponseInterface {
        return $this->actionMetadataOptions($this->resolvePermissionContext($request, $context));
    }

    public function actionMetadataOptions(?PermissionContext $context = null): ResponseInterface
    {
        $denied = $this->guardContext($context, 'read');
        if ($denied !== null) {
            return $denied;
        }

        try {
            return $this->jsonSuccess($this->psr17, $this->builderService->getBuilderMetadata($context));
        } catch (Exception $e) {
            return $this->jsonError($this->psr17, DatabaseErrorSanitizer::sanitizeServerException($e), 500);
        }
    }

    /** GET /api/v1/system/module-builder/schema/{id} */
    public function schema(
        int $id,
        ServerRequestInterface $request,
        ?PermissionContext $context = null
    ): ResponseInterface {
        return $this->actionGetSchema($id, $this->resolvePermissionContext($request, $context));
    }

    public function actionGetSchema(int $id, ?PermissionContext $context = null): ResponseInterface
    {
        $denied = $this->guardContext($context, 'read');
        if ($denied !== null) {
            return $denied;
        }

        try {
            $definition = $this->builderService->getModuleDefinition($id, $context);

            return $this->jsonSuccess($this->psr17, $definition->toArray());
        } catch (Exception $e) {
            return $this->jsonError($this->psr17, DatabaseErrorSanitizer::sanitizeMessage($e), 404);
        }
    }

    /** POST /api/v1/system/module-builder/suggest-field */
    public function suggestField(
        ServerRequestInterface $request,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        return $this->actionSuggestField($request, $this->resolvePermissionContext($request, $context));
    }

    public function actionSuggestField(
        ServerRequestInterface $request,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctx = $this->resolvePermissionContext($request, $context);
        $denied = $this->guardContext($ctx, 'read');
        if ($denied !== null) {
            return $denied;
        }

        $validation = $this->validationService->validateRequest($request, SuggestFieldRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof SuggestFieldRequestDto) {
            $errors = $validation->getErrors();
            $message = $errors['label'][0] ?? 'Field suggestion validation failed.';

            return $this->jsonError($this->psr17, $message, 422, $errors);
        }

        try {
            SqlUiTypeCatalogLoader::loadAndHydrate();
            $response = $this->jsonSuccess(
                $this->psr17,
                UiTypeMetadataCatalog::suggestFor($dto->label, $dto->resolvedUitype(), $dto->resolvedTableAlias())
            );
        } catch (Exception $e) {
            $response = $this->jsonError($this->psr17, DatabaseErrorSanitizer::sanitizeMessage($e), 400);
        }

        return $response;
    }

    /** POST /api/v1/system/module-builder/create */
    public function create(
        ServerRequestInterface $request,
        ?PermissionContext $context = null
    ): ResponseInterface {
        return $this->actionCreateModule($request, $this->resolvePermissionContext($request, $context));
    }

    public function actionCreateModule(
        ServerRequestInterface $request,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $ctx = $this->resolvePermissionContext($request, $context);
        $denied = $this->guardContext($ctx, 'create');
        if ($denied !== null || $ctx === null) {
            return $denied ?? $this->jsonError($this->psr17, self::ERR_AUTH_REQUIRED, 401);
        }

        $validation = $this->validationService->validateRequest($request, SaveModuleRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof SaveModuleRequestDto) {
            return $this->jsonError(
                $this->psr17,
                'Module definition validation failed.',
                422,
                $validation->getErrors()
            );
        }

        return $this->executeCreateModule($dto, $ctx);
    }

    /** PUT /api/v1/system/module-builder/update/{id} */
    public function update(
        int $id,
        ServerRequestInterface $request,
        ?PermissionContext $context = null
    ): ResponseInterface {
        return $this->actionUpdateModule($request, $id, $this->resolvePermissionContext($request, $context));
    }

    public function actionUpdateModule(
        ServerRequestInterface $request,
        int $id,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $ctx = $this->resolvePermissionContext($request, $context);
        $denied = $this->guardContext($ctx, 'edit');
        if ($denied !== null || $ctx === null) {
            return $denied ?? $this->jsonError($this->psr17, self::ERR_AUTH_REQUIRED, 401);
        }

        $validation = $this->validationService->validateRequest($request, SaveModuleRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof SaveModuleRequestDto) {
            return $this->jsonError(
                $this->psr17,
                'Module definition validation failed.',
                422,
                $validation->getErrors()
            );
        }

        return $this->executeUpdateModule($id, $dto, $ctx);
    }

    /** DELETE /api/v1/system/module-builder/{id} */
    public function delete(
        int $id,
        ServerRequestInterface $request,
        ?PermissionContext $context = null
    ): ResponseInterface {
        return $this->actionDeleteModule($request, $id, $this->resolvePermissionContext($request, $context));
    }

    public function actionDeleteModule(
        ServerRequestInterface $request,
        int $id,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $ctx = $this->resolvePermissionContext($request, $context);
        $denied = $this->guardContext($ctx, 'delete');
        if ($denied !== null || $ctx === null) {
            return $denied ?? $this->jsonError($this->psr17, self::ERR_AUTH_REQUIRED, 401);
        }

        $validation = $this->validationService->validateRequest($request, DeleteModuleRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof DeleteModuleRequestDto) {
            return $this->jsonError($this->psr17, 'Invalid delete parameters.', 422, $validation->getErrors());
        }

        return $this->executeDeleteModule($id, $dto, $ctx);
    }

    private function executeCreateModule(SaveModuleRequestDto $dto, PermissionContext $ctx): ResponseInterface
    {
        try {
            $definition = $dto->toModuleDefinitionDto();
            $moduleId = $this->builderService->createModule($definition, $ctx);

            return $this->jsonSuccess($this->psr17, [
                'id'         => $moduleId,
                'name'       => $definition->basicInfo->name,
                'label'      => $definition->basicInfo->label,
                'route_url'  => $definition->basicInfo->routeUrl,
                'table_name' => $definition->basicInfo->tableName,
                'message'    => 'Module has been created successfully.',
            ], 201);
        } catch (Exception $e) {
            return $this->jsonError(
                $this->psr17,
                DatabaseErrorSanitizer::sanitizeMessage($e),
                400,
                [
                    'rolled_back' => true,
                    'details'     => 'Operation was safely rolled back from the database.',
                ]
            );
        }
    }

    private function executeUpdateModule(int $id, SaveModuleRequestDto $dto, PermissionContext $ctx): ResponseInterface
    {
        try {
            $this->builderService->updateModule($id, $dto->toModuleDefinitionDto(), $ctx);

            return $this->jsonSuccess($this->psr17, [
                'id'      => $id,
                'message' => 'Module has been updated successfully.',
            ]);
        } catch (Exception $e) {
            return $this->jsonError($this->psr17, DatabaseErrorSanitizer::sanitizeMessage($e), 400);
        }
    }

    private function executeDeleteModule(
        int $id,
        DeleteModuleRequestDto $dto,
        PermissionContext $ctx
    ): ResponseInterface {
        try {
            $this->builderService->deleteModule($id, $dto->shouldDropTable(), $ctx);

            return $this->jsonSuccess($this->psr17, [
                'id'      => $id,
                'message' => 'Module and related structures have been deleted successfully.',
            ]);
        } catch (Exception $e) {
            return $this->jsonError($this->psr17, DatabaseErrorSanitizer::sanitizeMessage($e), 400);
        }
    }

    private function guardContext(?PermissionContext $ctx, string $action): ?ResponseInterface
    {
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonError($this->psr17, self::ERR_AUTH_REQUIRED, 401);
        }

        return $this->isAuthorized($ctx, $action)
            ? null
            : $this->jsonError($this->psr17, self::ERR_ACCESS_DENIED, 403);
    }

    private function resolvePermissionContext(
        ?ServerRequestInterface $request,
        ?PermissionContext $context = null,
    ): ?PermissionContext {
        if ($context !== null || $request === null) {
            return $context;
        }
        $attr = $request->getAttribute('permission_context');

        return $attr instanceof PermissionContext ? $attr : $this->contextFactory?->createFromRequest($request);
    }

    private function isAuthorized(?PermissionContext $context, string $action): bool
    {
        if ($context === null || !$context->isAuthenticated() || $this->permissionGuard === null) {
            return false;
        }
        if ($this->permissionGuard->canTool($context, 'module_builder')) {
            return true;
        }

        return $action === 'read'
            ? ($this->permissionGuard->canView($context, 'system_modules', 'system_modules')
                || $this->permissionGuard->canAction($context, 'read', 'system_modules'))
            : $this->permissionGuard->canAction($context, $action, 'system_modules');
    }
}
