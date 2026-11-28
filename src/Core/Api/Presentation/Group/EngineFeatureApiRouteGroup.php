<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Api\InventoryFieldsApiController;
use App\Core\Engine\Presentation\Api\KanbanApiController;
use App\Core\Engine\Presentation\Api\TagValuesApiController;
use App\Modules\Documents\Presentation\Api\DocumentApiController;
use App\Modules\Inventory\Presentation\Api\InventoryItemsApiController;
use App\Modules\Projects\Presentation\Api\ProjectGanttApiController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Handles specialized feature API routes: Tags, Gantt, Kanban, Documents, and delegated Inventory.
 *
 * Enforces fail-closed CBAC via injected PermissionGuard (zero bare `new PermissionGuard()`)
 * and avoids shadowing `PUT /api/v1/engine/{module}/{id}/status` lifecycle transitions.
 *
 * @package App\Core\Api\Presentation\Group
 */
final readonly class EngineFeatureApiRouteGroup
{
    private const string ERR_FORBIDDEN = 'Access denied: insufficient permissions.';

    private ResponseFactoryInterface $factory;
    private EngineInventoryApiRouteGroup $inventoryGroup;

    public function __construct(
        private ?KanbanApiController $kanbanApi = null,
        private ?ProjectGanttApiController $ganttApi = null,
        private ?DocumentApiController $documentApi = null,
        ?InventoryFieldsApiController $inventoryFieldsApi = null,
        ?InventoryItemsApiController $inventoryItemsApi = null,
        ?ResponseFactoryInterface $factory = null,
        private ?TagValuesApiController $tagValuesApi = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        $this->factory = $factory ?? new Psr17Factory();
        $this->inventoryGroup = new EngineInventoryApiRouteGroup(
            $inventoryFieldsApi,
            $inventoryItemsApi,
            $this->factory,
            $this->permissionGuard
        );
    }

    /** Routes specialized feature endpoints. */
    public function route(string $path, ServerRequestInterface $req, PermissionContext $ctx): ?ResponseInterface
    {
        return $this->routeTagEndpoints($path, $req, $ctx)
            ?? $this->routeGanttAndKanbanEndpoints($path, $req, $ctx)
            ?? $this->routeDocumentEndpoints($path, $req, $ctx)
            ?? $this->inventoryGroup->route($path, $req, $ctx);
    }

    private function routeTagEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if ($this->tagValuesApi === null) {
            return null;
        }

        return match (true) {
            (bool) (preg_match('#^/api/v1/engine/(?:system_tags|tags)/(\d+)/values/(\d+)/toggle-block$#', $path, $m)
                && $req->getMethod() === 'POST')
                => $this->tagValuesApi->toggleBlock($req, (int) $m[1], (int) $m[2], $ctx),
            (bool) preg_match('#^/api/v1/engine/(?:system_tags|tags)/(\d+)/values/(\d+)$#', $path, $m)
                => match ($req->getMethod()) {
                    'PUT'    => $this->tagValuesApi->update($req, (int) $m[1], (int) $m[2], $ctx),
                    'DELETE' => $this->tagValuesApi->delete($req, (int) $m[1], (int) $m[2], $ctx),
                    default  => $this->factory->createResponse(405),
                },
            (bool) preg_match('#^/api/v1/engine/(?:system_tags|tags)/(\d+)/values$#', $path, $m)
                => match ($req->getMethod()) {
                    'GET'   => $this->tagValuesApi->list((int) $m[1], $req, $ctx),
                    'POST'  => $this->tagValuesApi->create($req, (int) $m[1], $ctx),
                    default => $this->factory->createResponse(405),
                },
            (bool) (preg_match('#^/api/v1/engine/(?:system_tags|tags)/module/(\d+)/inline$#', $path, $m)
                && $req->getMethod() === 'POST')
                => $this->tagValuesApi->createInline($req, (int) $m[1], $ctx),
            (bool) (preg_match('#^/api/v1/engine/(?:system_tags|tags)/module/(\d+)$#', $path, $m)
                && $req->getMethod() === 'GET')
                => $this->canReadTags($ctx)
                    ? $this->tagValuesApi->listByModule((int) $m[1])
                    : $this->jsonForbidden(),
            default => null,
        };
    }

    private function routeGanttAndKanbanEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        return $this->routeGanttEndpoints($path, $req, $ctx)
            ?? $this->routeKanbanEndpoints($path, $req, $ctx);
    }

    private function routeGanttEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if ($this->ganttApi === null || $req->getMethod() !== 'GET') {
            return null;
        }

        if ($path === '/api/v1/projects/gantt') {
            return ($ctx->isAuthenticated()
                && $this->permissionGuard !== null
                && $this->permissionGuard->canView($ctx, 'projects'))
                ? $this->ganttApi->actionAllProjectsGantt($ctx, $req)
                : $this->jsonForbidden();
        }

        return $this->dispatchGanttEntity($path, $req, $ctx);
    }

    private function dispatchGanttEntity(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if (!preg_match('#^/api/v1/(projects|project-stages)/(\d+)/gantt$#', $path, $m)) {
            return null;
        }

        $isProjects = $m[1] === 'projects';
        $targetModule = $isProjects ? 'projects' : 'project_stages';
        if (
            !$ctx->isAuthenticated()
            || $this->permissionGuard === null
            || !$this->permissionGuard->canView($ctx, $targetModule)
        ) {
            return $this->jsonForbidden();
        }

        return $isProjects
            ? $this->ganttApi?->actionProjectGantt((int) $m[2], $ctx, $req)
            : $this->ganttApi?->actionStageGantt((int) $m[2], $ctx, $req);
    }

    private function routeKanbanEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if ($this->kanbanApi === null) {
            return null;
        }
        $method = $req->getMethod();

        if (preg_match('#^/api/v1/(?:engine/)?([a-zA-Z0-9_-]+)/kanban$#', $path, $m) && $method === 'GET') {
            return $this->kanbanApi->actionKanbanData($m[1], $req, $ctx);
        }

        $isKanbanMove = preg_match('#^/api/v1/(?:engine/)?([a-zA-Z0-9_-]+)/(\d+)/kanban-move$#', $path, $m) === 1
            && in_array($method, ['PATCH', 'POST'], true);
        $isLegacyKanbanPatch = !$isKanbanMove
            && preg_match('#^/api/v1/(?:engine/)?([a-zA-Z0-9_-]+)/(\d+)/status$#', $path, $m) === 1
            && $method === 'PATCH';

        return ($isKanbanMove || $isLegacyKanbanPatch)
            ? $this->kanbanApi->actionUpdateStatus($req, $m[1], (int) $m[2], $ctx)
            : null;
    }

    private function routeDocumentEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if ($this->documentApi === null || !str_starts_with($path, '/api/v1/documents')) {
            return null;
        }

        $folderGroup = new DocumentFolderApiRouteGroup($this->documentApi->getFolderController(), $this->factory);

        return $folderGroup->route($path, $req, $ctx)
            ?? $this->routeDocumentGeneralEndpoints($path, $req, $ctx)
            ?? $this->routeDocumentFilesEndpoints($path, $req, $ctx)
            ?? $this->routeDocumentVersionsEndpoints($path, $req, $ctx);
    }

    private function routeDocumentGeneralEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if ($path === '/api/v1/documents/settings' && $req->getMethod() === 'GET') {
            return $this->documentApi?->actionSettings($ctx);
        }

        $isUpload = ($path === '/api/v1/documents/bulk-upload' || $path === '/api/v1/documents/upload')
            && $req->getMethod() === 'POST';

        return $isUpload ? $this->documentApi?->actionBulkUpload($req, $ctx) : null;
    }

    private function routeDocumentFilesEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if (preg_match('#^/api/v1/documents/(\d+)/upload-files$#', $path, $m) && $req->getMethod() === 'POST') {
            return $this->documentApi?->actionUploadFiles($req, (int) $m[1], $ctx);
        }

        return $this->routeDocumentFilesListOrDelete($path, $req, $ctx);
    }

    private function routeDocumentFilesListOrDelete(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if (preg_match('#^/api/v1/documents/(\d+)/files$#', $path, $m) && $req->getMethod() === 'GET') {
            return $this->documentApi?->actionListFiles((int) $m[1], $ctx);
        }

        if (preg_match('#^/api/v1/documents/(\d+)/files/(\d+)$#', $path, $m) && $req->getMethod() === 'DELETE') {
            return $this->documentApi?->actionDeleteFile((int) $m[1], (int) $m[2], $ctx);
        }

        return null;
    }

    private function routeDocumentVersionsEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if (preg_match('#^/api/v1/documents/(\d+)/versions$#', $path, $m)) {
            return match ($req->getMethod()) {
                'GET'   => $this->documentApi?->actionListVersions((int) $m[1], $ctx),
                'POST'  => $this->documentApi?->actionCreateVersion($req, (int) $m[1], $ctx),
                default => $this->factory->createResponse(405),
            };
        }

        if (
            preg_match('#^/api/v1/documents/(\d+)/versions/(\d+)/rollback$#', $path, $m)
            && $req->getMethod() === 'POST'
        ) {
            return $this->documentApi?->actionRollbackVersion((int) $m[1], (int) $m[2], $ctx);
        }

        return null;
    }

    private function canReadTags(PermissionContext $ctx): bool
    {
        return $ctx->isAuthenticated()
            && $this->permissionGuard !== null
            && ($this->permissionGuard->canView($ctx, 'tags')
                || $this->permissionGuard->canView($ctx, 'system_tags'));
    }

    private function jsonForbidden(): ResponseInterface
    {
        $res = $this->factory->createResponse(403)->withHeader('Content-Type', 'application/json');
        $res->getBody()->write(
            (string) json_encode(['success' => false, 'error' => self::ERR_FORBIDDEN], JSON_THROW_ON_ERROR)
        );

        return $res;
    }
}
