<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Domain\Repository\ModuleRelationsRepositoryInterface;
use App\Core\Engine\Infrastructure\Factory\EnginePresentationWiringFactory;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API Controller for managing module relations, filters, and picklists.
 *
 * Handled routes:
 *   GET    /api/v1/engine/{moduleId}/filters/relations       -> listFilters()
 *   DELETE /api/v1/engine/{moduleId}/filters/{filterId}      -> deleteFilter()
 *   GET    /api/v1/engine/{moduleId}/filters/available       -> availableFilters()
 *   GET    /api/v1/engine/{moduleId}/picklists/available     -> availablePicklists()
 *   GET    /api/v1/engine/{moduleId}/picklists/relations     -> listPicklists()
 *   DELETE /api/v1/engine/{moduleId}/picklists/{picklistId}  -> deletePicklist()
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class ModuleRelationsApiController
{
    use ApiResponseTrait;
    use ModuleConfigApiControllerTrait;

    private const string ERR_UNAUTHENTICATED = 'Authentication required.';
    private const string ERR_ACCESS_DENIED = 'Access denied.';
    private const string ERR_NOT_FOUND = 'Record not found.';
    private const string ERR_SYSTEM_RECORD = 'System records cannot be deleted.';

    private ModuleRelationsRepositoryInterface $repository;

    public function __construct(
        object $repoOrPdo,
        private Psr17Factory $psr17,
        private ?MetadataRepositoryInterface $metadataRepo = null,
        ?string $tablePrefix = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
        $prefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->repository = EnginePresentationWiringFactory::resolveModuleRelationsRepository($repoOrPdo, $prefix);
    }

    public function listFilters(
        int $moduleId,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null
    ): ResponseInterface {
        if ($err = $this->guardViewAccess($request, $context)) {
            return $err;
        }

        return $this->jsonResponse(['success' => true, 'data' => $this->repository->listFilters($moduleId)]);
    }

    public function deleteFilter(
        int $moduleId,
        int $filterId,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null
    ): ResponseInterface {
        if ($err = $this->guardManageAccess($request, $context)) {
            return $err;
        }

        $row = $this->repository->findFilter($moduleId, $filterId);
        if ($err = $this->guardDeletableRelationRow($row)) {
            return $err;
        }

        $this->repository->deleteFilter($moduleId, $filterId);
        $this->invalidateCache($moduleId);

        return $this->jsonResponse(['success' => true, 'data' => ['deleted_id' => $filterId]]);
    }

    public function availableFilters(
        int $moduleId,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null
    ): ResponseInterface {
        if ($err = $this->guardViewAccess($request, $context)) {
            return $err;
        }

        return $this->jsonResponse(['success' => true, 'data' => $this->repository->availableFilters($moduleId)]);
    }

    public function availablePicklists(
        int $moduleId,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null
    ): ResponseInterface {
        if ($err = $this->guardViewAccess($request, $context)) {
            return $err;
        }

        return $this->jsonResponse(['success' => true, 'data' => $this->repository->availablePicklists($moduleId)]);
    }

    public function listPicklists(
        int $moduleId,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null
    ): ResponseInterface {
        if ($err = $this->guardViewAccess($request, $context)) {
            return $err;
        }

        return $this->jsonResponse(['success' => true, 'data' => $this->repository->listPicklists($moduleId)]);
    }

    public function deletePicklist(
        int $moduleId,
        int $picklistId,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $context = null
    ): ResponseInterface {
        if ($err = $this->guardManageAccess($request, $context)) {
            return $err;
        }

        $row = $this->repository->findPicklist($moduleId, $picklistId);
        if ($err = $this->guardDeletableRelationRow($row)) {
            return $err;
        }

        $this->repository->deletePicklist($moduleId, $picklistId);
        $this->invalidateCache($moduleId);

        return $this->jsonResponse(['success' => true, 'data' => ['deleted_id' => $picklistId]]);
    }

    /** @return array<int, array<string, mixed>> */
    public function listGridRelations(
        ?int $moduleId = null,
        ?int $widgetId = null,
        ?PermissionContext $context = null
    ): array {
        $this->assertGridRelationsAuthorized($context);

        return $this->repository->listGridRelations($moduleId, $widgetId);
    }

    public function deleteGridRelation(int $relationId, ?PermissionContext $context = null): bool
    {
        $this->assertGridRelationsAuthorized($context);

        $row = $this->repository->findGridRelation($relationId);
        if ($row === null) {
            return false;
        }

        $deleted = $this->repository->deleteGridRelation($relationId);
        if ($deleted) {
            $this->invalidateCache((int) $row['module_id']);
        }

        return $deleted;
    }

    private function assertGridRelationsAuthorized(?PermissionContext $context): void
    {
        if ($context === null || !$context->isAuthenticated()) {
            throw new PermissionDeniedException(self::ERR_UNAUTHENTICATED, 401);
        }
        if (!$this->canManageRelations($context)) {
            throw new PermissionDeniedException(self::ERR_ACCESS_DENIED, 403);
        }
    }

    private function guardViewAccess(
        ?ServerRequestInterface $request,
        ?PermissionContext $context
    ): ?ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_UNAUTHENTICATED], 401);
        }
        if ($this->permissionGuard === null || !$this->permissionGuard->canView($ctx, 'system_modules')) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_ACCESS_DENIED], 403);
        }

        return null;
    }

    private function guardManageAccess(
        ?ServerRequestInterface $request,
        ?PermissionContext $context
    ): ?ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_UNAUTHENTICATED], 401);
        }
        if (!$this->canManageRelations($ctx)) {
            return $this->jsonResponse(['success' => false, 'error' => self::ERR_ACCESS_DENIED], 403);
        }

        return null;
    }

    /** @param array<string, mixed>|null $row */
    private function guardDeletableRelationRow(?array $row): ?ResponseInterface
    {
        return match (true) {
            $row === null => $this->jsonResponse(['success' => false, 'error' => self::ERR_NOT_FOUND], 404),
            !empty($row['is_system']) => $this->jsonResponse(
                ['success' => false, 'error' => self::ERR_SYSTEM_RECORD],
                403
            ),
            default => null,
        };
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

    private function canManageRelations(PermissionContext $ctx): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canAction($ctx, 'manage_relations', 'system_modules')
            || $this->permissionGuard->canTool($ctx, 'module_builder');
    }
}
