<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Api\GridTabsApiController;
use App\Core\Engine\Presentation\Api\GridWidgetApiController;
use App\Core\Engine\Presentation\Api\GridWidgetManagementApiController;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Handles REST API routing for Engine Widget Management, Grid Tabs, and Grid Widget endpoints.
 *
 * @package App\Core\Api\Presentation\Group
 */
final readonly class EngineWidgetApiRouteGroup
{
    private ?GridTabsApiController $gridTabsApi;

    public function __construct(
        private ?GridWidgetManagementApiController $widgetManagementApi,
        private ?GridWidgetApiController $gridWidgetApi,
        private ResponseFactoryInterface $factory,
        ?GridTabsApiController $gridTabsApi = null,
    ) {
        $this->gridTabsApi = $gridTabsApi ?? $this->widgetManagementApi?->getGridTabsController();
    }

    public function route(string $path, ServerRequestInterface $req, PermissionContext $ctx): ?ResponseInterface
    {
        return $this->routeGridTabEndpoints($path, $req, $ctx)
            ?? $this->routeWidgetCatalogEndpoints($path, $req, $ctx)
            ?? $this->routeGridWidgetEndpoints($path, $req, $ctx);
    }

    private const string ROUTE_GRID_TABS = '/api/v1/engine/grid-tabs';

    private function routeGridTabEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if ($path !== self::ROUTE_GRID_TABS && !str_starts_with($path, self::ROUTE_GRID_TABS . '/')) {
            return null;
        }
        $method = $req->getMethod();
        $isItem = preg_match('#^/api/v1/engine/grid-tabs/(\d+)$#', $path, $m) === 1;
        $tabId = $isItem ? (int) $m[1] : 0;

        return match (true) {
            $path === self::ROUTE_GRID_TABS && $method === 'POST'
                => $this->gridTabsApi?->actionCreate($req, $ctx) ?? $this->factory->createResponse(404),
            $path === self::ROUTE_GRID_TABS => $this->factory->createResponse(405),
            $isItem && $method === 'PUT'
                => $this->gridTabsApi?->actionUpdate($tabId, $req, $ctx) ?? $this->factory->createResponse(404),
            $isItem && $method === 'DELETE'
                => $this->gridTabsApi?->actionDelete($tabId, $req, $ctx) ?? $this->factory->createResponse(404),
            $isItem => $this->factory->createResponse(405),
            default => null,
        };
    }

    private function routeWidgetCatalogEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx
    ): ?ResponseInterface {
        if (!str_starts_with($path, '/api/v1/engine/widgets/')) {
            return null;
        }
        $method = $req->getMethod();

        return match (true) {
            $path === '/api/v1/engine/widgets/available-sources' && $method === 'GET'
                => $this->widgetManagementApi?->actionAvailableSources($ctx, $req)
                    ?? $this->factory->createResponse(404),
            $path === '/api/v1/engine/widgets/catalog' && $method === 'GET'
                => $this->widgetManagementApi?->actionCatalogWidgets($ctx, $req) ?? $this->factory->createResponse(404),
            $path === '/api/v1/engine/widgets/fields-and-filters' && $method === 'GET'
                => $this->widgetManagementApi?->actionFieldsAndFilters($req, $ctx)
                    ?? $this->factory->createResponse(404),
            $path === '/api/v1/engine/widgets/preview' && $method === 'POST'
                => $this->widgetManagementApi?->actionPreview($req, $ctx) ?? $this->factory->createResponse(404),
            $path === '/api/v1/engine/widgets/hidden' && $method === 'GET'
                => $this->widgetManagementApi?->actionHiddenWidgets($req, $ctx) ?? $this->factory->createResponse(404),
            $path === '/api/v1/engine/widgets/create' && $method === 'POST'
                => $this->widgetManagementApi?->actionCreate($req, $ctx) ?? $this->factory->createResponse(404),
            default => $this->routeWidgetItemEndpoints($path, $method, $req, $ctx),
        };
    }

    private function routeWidgetItemEndpoints(
        string $path,
        string $method,
        ServerRequestInterface $req,
        PermissionContext $ctx
    ): ?ResponseInterface {
        if (!preg_match('#^/api/v1/engine/widgets/(\d+)(?:/(hide|restore|data|tab))?$#', $path, $m)) {
            return null;
        }
        $id = (int) $m[1];
        $sub = $m[2] ?? '';

        return match ([$sub, $method]) {
            ['hide', 'POST']    => $this->widgetManagementApi?->actionHide($id, $ctx, $req)
                ?? $this->factory->createResponse(404),
            ['restore', 'POST'] => $this->widgetManagementApi?->actionRestore($id, $req, $ctx)
                ?? $this->factory->createResponse(404),
            ['data', 'GET']     => $this->widgetManagementApi?->actionData($id, $ctx, $req)
                ?? $this->factory->createResponse(404),
            ['tab', 'PATCH']    => $this->gridTabsApi?->actionMoveWidgetTab($id, $req, $ctx)
                ?? $this->factory->createResponse(404),
            ['', 'DELETE']      => $this->widgetManagementApi?->actionDelete($id, $ctx, $req)
                ?? $this->factory->createResponse(404),
            default             => null,
        };
    }

    private function routeGridWidgetEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx
    ): ?ResponseInterface {
        $method = $req->getMethod();
        $isPost = $method === 'POST';
        $isGet = $method === 'GET';

        return match (true) {
            $path === '/api/v1/engine/widget/cache/reset' && $isPost
                => $this->gridWidgetApi?->actionResetAllUserCache($ctx) ?? $this->factory->createResponse(404),
            (bool) preg_match('#^/api/v1/engine/([a-z0-9_]+)/grid$#', $path, $m) && $isGet
                => $this->gridWidgetApi?->actionGridData($req, $m[1], $ctx) ?? $this->factory->createResponse(404),
            (bool) preg_match('#^/api/v1/engine/([a-z0-9_]+)/widget/positions$#', $path, $m) && $isPost
                => $this->gridWidgetApi?->actionSavePositions($req, $m[1], $ctx) ?? $this->factory->createResponse(404),
            (bool) preg_match('#^/api/v1/engine/([a-z0-9_]+)/widget/(\d+)/params$#', $path, $m) && $isPost
                => $this->gridWidgetApi?->actionSaveWidgetParams($req, $m[1], (int) $m[2], $ctx)
                    ?? $this->factory->createResponse(404),
            (bool) preg_match('#^/api/v1/engine/([a-z0-9_]+)/widget/reset$#', $path, $m) && $isPost
                => $this->gridWidgetApi?->actionResetLayout($req, $m[1], $ctx) ?? $this->factory->createResponse(404),
            (bool) preg_match('#^/api/v1/engine/([a-z0-9_]+)/widget/(\d+)/reset$#', $path, $m) && $isPost
                => $this->gridWidgetApi?->actionResetSingleWidget($req, $m[1], (int) $m[2], $ctx)
                    ?? $this->factory->createResponse(404),
            (bool) preg_match('#^/api/v1/engine/([a-z0-9_]+)/widget/(\d+)/render$#', $path, $m) && $isGet
                => $this->gridWidgetApi?->actionRenderWidget($req, $m[1], (int) $m[2], $ctx)
                    ?? $this->factory->createResponse(404),
            default => null,
        };
    }
}
