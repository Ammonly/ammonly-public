<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Dto\TagValueDto;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\TagCatalogService;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Factory\EnginePresentationWiringFactory;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Tag Values Management REST and HTMX API Controller.
 *
 * Provides endpoints for managing tag catalog items in `/system/tags` (list, create, update,
 * block/unblock, delete) and inline user tag creation/linking on module records.
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class TagValuesApiController
{
    use ApiResponseTrait;

    private const string ERR_UNAUTHENTICATED = 'Authentication required.';
    private const string ERR_ACCESS_DENIED = 'Access denied.';
    private const string ERR_TAG_NOT_FOUND = 'Tag not found.';

    private TagCatalogService $service;
    private RequestValidationService $validationService;

    public function __construct(
        object $serviceOrPdo,
        private Psr17Factory $psr17,
        ?string $tablePrefix = null,
        ?RequestValidationService $validationService = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?MetadataRepositoryInterface $metadataRepo = null,
    ) {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->service = EnginePresentationWiringFactory::resolveTagCatalogService(
            $serviceOrPdo,
            $prefix,
            $this->permissionGuard
        );
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /** Lists all tag values for a specific tag group (`/api/v1/engine/tags/{id}/values`). */
    public function list(
        int|string $id = 0,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctxOrErr = $this->guardSystemTagsAction($request, $context, null);
        if ($ctxOrErr instanceof ResponseInterface) {
            return $ctxOrErr;
        }

        return $this->jsonResponse(['success' => true, 'data' => $this->service->listByGroupId((int) $id, $ctxOrErr)]);
    }

    /** Lists active (unblocked) tag values for a module (`/api/v1/engine/tags/module/{moduleId}`). */
    public function listByModule(
        int|string $moduleId = 0,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_UNAUTHENTICATED], 401);
        }
        if (!$this->canReadTags($ctx) || !$this->isTargetModuleAuthorized((int) $moduleId, $ctx, 'read')) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_ACCESS_DENIED], 403);
        }

        $tags = $this->service->listActiveByModuleId((int) $moduleId, $ctx);

        return $this->jsonResponse(['success' => true, 'data' => $tags]);
    }

    /** Creates a new tag in a tag group from the admin panel (`/api/v1/engine/tags/{id}/values`). */
    public function create(
        ServerRequestInterface $request,
        int|string $id = 0,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctxOrErr = $this->guardSystemTagsAction($request, $context, 'create');
        if ($ctxOrErr instanceof ResponseInterface) {
            return $ctxOrErr;
        }

        $valResult = $this->validationService->validateRequest($request, TagValueDto::class);
        if (!$valResult->isValid) {
            return $this->jsonResponse(['success' => false, 'error' => $valResult->getFirstError()], 422);
        }
        /** @var TagValueDto $dto */
        $dto = $valResult->dto ?? new TagValueDto();

        return $this->persistCreatedTag(0, (int) $id, $dto, $ctxOrErr);
    }

    /** Inline user tag creation/retrieval on a module record (`/api/v1/engine/tags/module/{moduleId}/inline`). */
    public function createInline(
        ServerRequestInterface $request,
        int|string $moduleId = 0,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctxOrErr = $this->guardInlineTagAccess($request, $context, (int) $moduleId);
        if ($ctxOrErr instanceof ResponseInterface) {
            return $ctxOrErr;
        }
        $valResult = $this->validationService->validateRequest($request, TagValueDto::class);
        if (!$valResult->isValid) {
            return $this->jsonResponse(['success' => false, 'error' => $valResult->getFirstError()], 422);
        }
        /** @var TagValueDto $dto */
        $dto = $valResult->dto ?? new TagValueDto();

        return $this->persistCreatedTag((int) $moduleId, null, $dto, $ctxOrErr);
    }

    private function guardInlineTagAccess(
        ServerRequestInterface $request,
        ?PermissionContext $context,
        int $moduleId
    ): PermissionContext|ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_UNAUTHENTICATED], 401);
        }

        return ($this->canCreateInlineTags($ctx) && $this->isTargetModuleAuthorized($moduleId, $ctx, 'edit'))
            ? $ctx
            : $this->jsonResponse(['success' => false, 'error' => self::ERR_ACCESS_DENIED], 403);
    }

    private function persistCreatedTag(
        int $moduleId,
        ?int $groupId,
        TagValueDto $dto,
        PermissionContext $context
    ): ResponseInterface {
        try {
            $tag = $this->service->createOrGetTag(
                $moduleId,
                $dto->label,
                $context->actorUserId,
                $groupId,
                $dto->color,
                $context
            );
            return $this->jsonResponse(['success' => true, 'data' => $tag], 201);
        } catch (InvalidArgumentException $e) {
            error_log('[TagValuesApiController] Invalid tag payload: ' . $e->getMessage());
            return $this->jsonResponse(['success' => false, 'error' => 'Invalid tag payload.'], 422);
        }
    }

    /** Updates an existing tag value (`/api/v1/engine/tags/{id}/values/{valId}`). */
    public function update(
        ServerRequestInterface $request,
        int|string $id = 0,
        int|string $valId = 0,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctxOrErr = $this->guardSystemTagsAction($request, $context, 'edit');
        if ($ctxOrErr instanceof ResponseInterface) {
            return $ctxOrErr;
        }

        $valResult = $this->validationService->validateRequest($request, TagValueDto::class);
        if (!$valResult->isValid) {
            return $this->jsonResponse(['success' => false, 'error' => $valResult->getFirstError()], 422);
        }

        /** @var TagValueDto $dto */
        $dto = $valResult->dto ?? new TagValueDto();
        $ok = $this->service->updateValue((int) $id, (int) $valId, [
            'label'          => $dto->label,
            'value'          => $dto->value !== '' ? $dto->value : $dto->label,
            'color'          => $dto->color,
            'special_access' => $dto->specialAccess,
        ], $ctxOrErr);

        return $ok
            ? $this->jsonResponse(['success' => true])
            : $this->jsonResponse(['success' => false, 'error' => self::ERR_TAG_NOT_FOUND], 404);
    }

    /** Toggles the access (`special_access`) state of a tag. */
    public function toggleBlock(
        ServerRequestInterface $request,
        int|string $id = 0,
        int|string $valId = 0,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctxOrErr = $this->guardSystemTagsAction($request, $context, 'edit');
        if ($ctxOrErr instanceof ResponseInterface) {
            return $ctxOrErr;
        }

        $updated = $this->service->toggleBlock((int) $id, (int) $valId, $ctxOrErr);
        if ($updated === null) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_TAG_NOT_FOUND], 404);
        }

        return $this->jsonResponse(['success' => true, 'data' => $updated]);
    }

    /** Deletes a tag and cleans all its links. */
    public function delete(
        ServerRequestInterface $request,
        int|string $id = 0,
        int|string $valId = 0,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctxOrErr = $this->guardSystemTagsAction($request, $context, 'delete');
        if ($ctxOrErr instanceof ResponseInterface) {
            return $ctxOrErr;
        }

        $ok = $this->service->deleteValue((int) $id, (int) $valId, $ctxOrErr);

        return $ok
            ? $this->jsonResponse(['success' => true])
            : $this->jsonResponse(['success' => false, 'error' => self::ERR_TAG_NOT_FOUND], 404);
    }

    private function guardSystemTagsAction(
        ?ServerRequestInterface $request,
        ?PermissionContext $context,
        ?string $action
    ): PermissionContext|ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_UNAUTHENTICATED], 401);
        }
        $allowed = $this->permissionGuard !== null && ($action === null
            ? $this->permissionGuard->canView($ctx, 'system_tags')
            : $this->permissionGuard->canAction($ctx, $action, 'system_tags'));

        return $allowed
            ? $ctx
            : $this->jsonResponse(['success' => false, 'error' => self::ERR_ACCESS_DENIED], 403);
    }

    private function isTargetModuleAuthorized(int $moduleId, PermissionContext $ctx, string $mode): bool
    {
        if ($this->permissionGuard === null || $moduleId <= 0) {
            return false;
        }
        if ($this->metadataRepo === null) {
            return true;
        }
        $authorized = false;
        try {
            $module = $this->metadataRepo->findModuleById($moduleId);
            CrossTierBoundaryGuard::assertModuleTierBoundary($module->name, $ctx);
            $authorized = $this->permissionGuard->canView($ctx, 'module', $module->name)
                && ($mode !== 'edit' || $this->permissionGuard->canAction($ctx, 'edit', $module->name));
        } catch (ModuleNotFoundException|PermissionDeniedException) {
            $authorized = false;
        }

        return $authorized;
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

    private function canReadTags(PermissionContext $ctx): bool
    {
        return $this->permissionGuard !== null
            && ($this->permissionGuard->canView($ctx, 'tags')
                || $this->permissionGuard->canView($ctx, 'system_tags'));
    }

    private function canCreateInlineTags(PermissionContext $ctx): bool
    {
        return $this->permissionGuard !== null
            && ($this->permissionGuard->canAction($ctx, 'create', 'tags')
                || $this->permissionGuard->canAction($ctx, 'create', 'system_tags'));
    }

    /** @param array<string, mixed> $payload */
    private function jsonResponse(array $payload, int $status = 200): ResponseInterface
    {
        return $this->buildJsonResponse($this->psr17, $payload, $status);
    }
}
