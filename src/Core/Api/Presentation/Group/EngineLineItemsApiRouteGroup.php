<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Api\LineItemFieldsApiController;
use App\Modules\Workspace\Start\LineItems\Presentation\Api\LineItemsApiController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Routes Inventory Field metadata and Inventory Line-Item calculation/CRUD REST API endpoints
 * with fail-closed CBAC authorization via injected PermissionGuard.
 *
 * @package App\Core\Api\Presentation\Group
 */
final readonly class EngineLineItemsApiRouteGroup
{
    private const string ERR_FORBIDDEN = 'Access denied: insufficient permissions.';

    private ResponseFactoryInterface $factory;

    public function __construct(
        private ?LineItemFieldsApiController $inventoryFieldsApi = null,
        private ?LineItemsApiController $inventoryItemsApi = null,
        ?ResponseFactoryInterface $factory = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        $this->factory = $factory ?? new Psr17Factory();
    }

    public function route(string $path, ServerRequestInterface $req, PermissionContext $ctx): ?ResponseInterface
    {
        return $this->routeInventoryFieldsEndpoints($path, $req, $ctx)
            ?? $this->routeInventoryItemsEndpoints($path, $req, $ctx);
    }

    private function routeInventoryFieldsEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if ($this->inventoryFieldsApi === null) {
            return null;
        }

        return $this->routeModuleInventoryFields($path, $req, $ctx)
            ?? $this->routeInventoryFieldItem($path, $req, $ctx);
    }

    private function routeModuleInventoryFields(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        $method = $req->getMethod();
        if (
            !preg_match('#^/api/v1/modules/(\d+)/line-item-fields$#', $path, $m)
            || !in_array($method, ['GET', 'POST'], true)
        ) {
            return null;
        }
        $moduleId = (int) $m[1];
        if (!$this->canAccessInventoryFields($ctx, $method === 'POST')) {
            return $this->jsonForbidden();
        }

        return $method === 'GET'
            ? $this->inventoryFieldsApi?->list($moduleId, $ctx, $req)
            : $this->inventoryFieldsApi?->create($req, $moduleId, $ctx);
    }

    private function routeInventoryFieldItem(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        $method = $req->getMethod();
        if (
            !preg_match('#^/api/v1/modules/line-item-fields/(\d+)$#', $path, $m)
            || !in_array($method, ['PUT', 'PATCH', 'DELETE'], true)
        ) {
            return null;
        }
        $fieldId = (int) $m[1];
        if (!$this->canAccessInventoryFields($ctx, true)) {
            return $this->jsonForbidden();
        }

        return $method === 'DELETE'
            ? $this->inventoryFieldsApi?->delete($fieldId, $ctx, $req)
            : $this->inventoryFieldsApi?->update($req, $fieldId, $ctx);
    }

    private function canAccessInventoryFields(PermissionContext $ctx, bool $isMutation): bool
    {
        if (!$ctx->isAuthenticated() || $this->permissionGuard === null) {
            return false;
        }
        $canManage = $this->permissionGuard->canAction($ctx, 'edit', 'system_modules')
            || $this->permissionGuard->canAction($ctx, 'edit', 'modules')
            || $this->permissionGuard->canTool($ctx, 'module_builder');

        return $isMutation
            ? $canManage
            : ($canManage
                || $this->permissionGuard->canView($ctx, 'system_modules')
                || $this->permissionGuard->canView($ctx, 'modules'));
    }

    private function routeInventoryItemsEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if ($this->inventoryItemsApi === null || !str_starts_with($path, '/api/v1/line-items/')) {
            return null;
        }

        return $this->routeInventoryItemsActionEndpoints($path, $req, $ctx)
            ?? $this->routeInventoryItemCrudEndpoints($path, $req, $ctx);
    }

    private function routeInventoryItemsActionEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if (preg_match('#^/api/v1/line-items/([a-z0-9_]+)/(\d+)/calculate$#', $path, $m)) {
            return $req->getMethod() === 'POST'
                ? $this->inventoryItemsApi?->calculate($req, $m[1], (int) $m[2], $ctx)
                : $this->factory->createResponse(405);
        }

        if (preg_match('#^/api/v1/line-items/([a-z0-9_]+)/(\d+)/save-items$#', $path, $m)) {
            return $req->getMethod() === 'POST'
                ? $this->inventoryItemsApi?->save($req, $m[1], (int) $m[2], $ctx)
                : $this->factory->createResponse(405);
        }

        return null;
    }

    private function routeInventoryItemCrudEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if (preg_match('#^/api/v1/line-items/([a-z0-9_]+)/(\d+)/items$#', $path, $m)) {
            return $req->getMethod() === 'GET'
                ? $this->inventoryItemsApi?->list($m[1], (int) $m[2], $ctx)
                : $this->factory->createResponse(405);
        }

        if (preg_match('#^/api/v1/line-items/([a-z0-9_]+)/(\d+)/items/(\d+)$#', $path, $m)) {
            return $req->getMethod() === 'DELETE'
                ? $this->inventoryItemsApi?->delete($m[1], (int) $m[2], (int) $m[3], $ctx)
                : $this->factory->createResponse(405);
        }

        return null;
    }

    private function jsonForbidden(): ResponseInterface
    {
        return (new \App\Shared\Infrastructure\Http\ApiJsonResponder($this->factory))->error(self::ERR_FORBIDDEN, 403);
    }
}
