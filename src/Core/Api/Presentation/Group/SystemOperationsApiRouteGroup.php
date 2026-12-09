<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Automation\Presentation\Api\WorkflowApiController;
use App\Modules\Comments\Presentation\Api\CommentsApiController;
use App\Modules\Dashboard\Presentation\Api\DashboardApiControllerInterface;
use App\Modules\Map\Presentation\Api\MapApiController;
use App\Modules\Pdf\Presentation\Api\PdfApiController;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Handles REST API routing for Comments, Maps, PDF, Dashboard, and Workflow endpoints.
 *
 * @package App\Core\Api\Presentation\Group
 */
final readonly class SystemOperationsApiRouteGroup
{
    /**
     * SystemOperationsApiRouteGroup constructor.
     */
    public function __construct(
        private ?CommentsApiController           $commentsApi = null,
        private ?WorkflowApiController           $workflowApi = null,
        private ?MapApiController                $mapApi = null,
        private ?PdfApiController                $pdfApi = null,
        private ?DashboardApiControllerInterface $dashboardApi = null,
        private ?ResponseFactoryInterface        $factory = null,
        private ?PermissionGuard                 $permissionGuard = null,
    ) {
    }

    /**
     * Routes operations and collaboration requests.
     */
    public function route(string $path, ServerRequestInterface $req, PermissionContext $ctx): ?ResponseInterface
    {
        return $this->routeWorkflowEndpoints($path, $req, $ctx)
            ?? $this->routeMapEndpoints($path, $req, $ctx)
            ?? $this->routePdfEndpoints($path, $req, $ctx)
            ?? $this->routeCommentEndpoints($path, $req, $ctx)
            ?? $this->routeDashboardEndpoints($path, $req, $ctx);
    }

    private function routeCommentEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $context
    ): ?ResponseInterface {
        if ($this->commentsApi === null) {
            return null;
        }

        return $this->routeCommentMentionsEndpoints($path, $req, $context)
            ?? $this->routeCommentItemEndpoints($path, $req, $context);
    }

    private function routeCommentMentionsEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $context
    ): ?ResponseInterface {
        if ($path === '/api/v1/comments/autocomplete' && $req->getMethod() === 'GET') {
            return $this->commentsApi->actionAutocomplete($req, $context);
        }
        if ($path === '/api/v1/comments/mentions' && $req->getMethod() === 'GET') {
            return $this->commentsApi->actionMentions($req, $context);
        }

        return $this->routeCommentMentionsActionEndpoints($path, $req, $context);
    }

    private function routeCommentMentionsActionEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $context
    ): ?ResponseInterface {
        if ($path === '/api/v1/comments/mentions/unread-count' && $req->getMethod() === 'GET') {
            return $this->commentsApi->actionMentionsUnreadCount($context);
        }
        if ($path === '/api/v1/comments/mentions/mark-all-read' && $req->getMethod() === 'POST') {
            return $this->commentsApi->actionMentionsMarkAllRead($context);
        }

        return (preg_match('#^/api/v1/comments/mentions/(\d+)/mark-read$#', $path, $m) && $req->getMethod() === 'POST')
            ? $this->commentsApi->actionMentionsMarkRead((int) $m[1], $context)
            : null;
    }

    private function routeCommentItemEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $context
    ): ?ResponseInterface {
        if (preg_match('#^/api/v1/comments/(\w+)/(\d+)$#', $path, $m)) {
            return match ($req->getMethod()) {
                'GET'   => $this->commentsApi->actionStream($req, $m[1], (int) $m[2], $context),
                'POST'  => $this->commentsApi->actionCreate($req, $m[1], (int) $m[2], $context),
                default => null,
            };
        }

        return match (true) {
            (bool) preg_match('#^/api/v1/comments/(\d+)/toggle-pin$#', $path, $m) && $req->getMethod() === 'POST'
                => $this->commentsApi->actionTogglePin((int) $m[1], $context),
            (bool) preg_match('#^/api/v1/comments/(\d+)/toggle-verify$#', $path, $m) && $req->getMethod() === 'POST'
                => $this->commentsApi->actionToggleVerify((int) $m[1], $context),
            (bool) preg_match('#^/api/v1/comments/(\d+)$#', $path, $m) && $req->getMethod() === 'DELETE'
                => $this->commentsApi->actionDelete((int) $m[1], $context),
            default => null,
        };
    }

    private function routeWorkflowEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx
    ): ?ResponseInterface {
        if (!str_starts_with($path, '/api/v1/workflows/')) {
            return null;
        }

        return $this->routeStaticWorkflowEndpoints($path, $req, $ctx)
            ?? $this->routeDynamicWorkflowEndpoints($path, $req, $ctx);
    }

    private function routeStaticWorkflowEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx
    ): ?ResponseInterface {
        return match ([$path, $req->getMethod()]) {
            ['/api/v1/workflows/import', 'POST']
                => $this->workflowApi?->actionImport($req, $ctx) ?? $this->factory?->createResponse(404),
            ['/api/v1/workflows/wizard-save', 'POST']
                => $this->workflowApi?->actionSaveWizard($req, $ctx) ?? $this->factory?->createResponse(404),
            ['/api/v1/workflows/blueprints', 'GET']
                => $this->workflowApi?->actionListBlueprints($ctx) ?? $this->factory?->createResponse(404),
            ['/api/v1/workflows/blueprints/apply', 'POST']
                => $this->workflowApi?->actionApplyBlueprint($req, $ctx) ?? $this->factory?->createResponse(404),
            default => null,
        };
    }

    private function routeDynamicWorkflowEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx
    ): ?ResponseInterface {
        $method = $req->getMethod();
        if (preg_match('#^/api/v1/workflows/(\d+)/graph$#', $path, $m)) {
            return match ($method) {
                'GET'   => $this->workflowApi?->actionGetGraph((int) $m[1], $ctx)
                    ?? $this->factory?->createResponse(404),
                'PUT'   => $this->workflowApi?->actionSaveGraph($req, (int) $m[1], $ctx)
                    ?? $this->factory?->createResponse(404),
                default => $this->factory?->createResponse(405),
            };
        }

        if (
            preg_match('#^/api/v1/workflows/(\d+)/(summary|export|monitor|status)$#', $path, $m)
            && $method === 'GET'
        ) {
            $id = (int) $m[1];

            return match ($m[2]) {
                'summary' => $this->workflowApi?->actionGetSummary($id, $ctx),
                'export'  => $this->workflowApi?->actionExport($req, $id, $ctx),
                'monitor' => $this->workflowApi?->actionGetMonitor($id, $ctx),
                'status'  => $this->workflowApi?->getExecutionController()?->actionGetStatus($id, $ctx),
            } ?? $this->factory?->createResponse(404);
        }

        return match (true) {
            (bool) preg_match('#^/api/v1/workflows/(\d+)/mode$#', $path, $m) && $method === 'PATCH'
                => $this->workflowApi?->getExecutionController()?->actionUpdateMode($req, (int) $m[1], $ctx)
                    ?? $this->factory?->createResponse(404),
            (bool) preg_match('#^/api/v1/workflows/(\d+)/run$#', $path, $m) && $method === 'POST'
                => $this->workflowApi?->getExecutionController()?->actionRunNow($req, (int) $m[1], $ctx)
                    ?? $this->factory?->createResponse(404),
            (bool) preg_match('#^/api/v1/workflows/(\d+)/abort$#', $path, $m) && $method === 'POST'
                => $this->workflowApi?->getExecutionController()?->actionAbortRun($req, (int) $m[1], $ctx)
                    ?? $this->factory?->createResponse(404),
            (bool) preg_match('#^/api/v1/workflows/(\d+)/pin-data$#', $path, $m) && $method === 'POST'
                => $this->workflowApi?->actionSavePinData($req, (int) $m[1], $ctx)
                    ?? $this->factory?->createResponse(404),
            (bool) preg_match('#^/api/v1/workflows/(\d+)/replay/(\d+)$#', $path, $m) && $method === 'POST'
                => $this->workflowApi?->actionReplayRun($req, (int) $m[1], (int) $m[2], $ctx)
                    ?? $this->factory?->createResponse(404),
            (bool) preg_match('#^/api/v1/workflows/(\d+)/execute-manual$#', $path, $m) && $method === 'POST'
                => $this->workflowApi?->actionExecuteManual($req, (int) $m[1], $ctx),
            default => null,
        };
    }

    private function routeMapEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx
    ): ?ResponseInterface {
        if ($this->mapApi === null || $req->getMethod() !== 'GET' || !str_starts_with($path, '/api/v1/maps/')) {
            return null;
        }
        $canViewMap = $ctx->isAuthenticated() && $this->permissionGuard !== null && (
            $this->permissionGuard->canView($ctx, 'maps')
            || $this->permissionGuard->canView($ctx, 'map')
            || $this->permissionGuard->canTool($ctx, 'maps')
        );
        if (!$canViewMap) {
            return $this->jsonForbidden('Access denied to map endpoints.');
        }

        return $this->dispatchMapAction($path, $req, $ctx);
    }

    private function dispatchMapAction(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx
    ): ?ResponseInterface {
        if ($this->mapApi === null) {
            return null;
        }
        if (preg_match('#^/api/v1/maps/tiles/([a-z0-9_]+)/([a-z]+)/(\d+)/(\d+)/(\d+)\.png$#', $path, $m) === 1) {
            return $this->mapApi->actionTile($m[1], $m[2], (int) $m[3], (int) $m[4], (int) $m[5], $req, $ctx);
        }

        return match ($path) {
            '/api/v1/maps/geocode'   => $this->mapApi->actionGeocode($req, $ctx),
            '/api/v1/maps/reverse'   => $this->mapApi->actionReverse($req, $ctx),
            '/api/v1/maps/route'     => $this->mapApi->actionRoute($req, $ctx),
            '/api/v1/maps/points'    => $this->mapApi->actionPoints($req, $ctx),
            '/api/v1/maps/hierarchy' => $this->mapApi->actionHierarchy($req, $ctx),
            '/api/v1/maps/trip'      => $this->mapApi->actionTrip($req, $ctx),
            '/api/v1/maps/nearby'    => $this->mapApi->actionNearby($req, $ctx),
            '/api/v1/maps/gpx'       => $this->mapApi->actionGpx($req, $ctx),
            '/api/v1/maps/providers' => $this->mapApi->actionProviders($req, $ctx),
            default                  => null,
        };
    }

    private function routePdfEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx
    ): ?ResponseInterface {
        if ($this->pdfApi === null) {
            return null;
        }

        if (
            preg_match('#^/api/v1/pdf/(generate|render)/(\d+)/(\d+)$#', $path, $m) === 1
            && ($req->getMethod() === 'GET' || ($m[1] === 'render' && $req->getMethod() === 'POST'))
        ) {
            return $this->pdfApi->generate($req, (int) $m[2], (int) $m[3], $ctx);
        }

        return match (true) {
            (bool) preg_match('#^/api/v1/pdf/templates/(\d+)/versions$#', $path, $m) && $req->getMethod() === 'GET'
                => $this->pdfApi->listVersions((int) $m[1], $ctx),
            (bool) preg_match('#^/api/v1/pdf/templates/(\d+)/versions/(\d+)/rollback$#', $path, $m)
                && $req->getMethod() === 'POST'
                => $this->pdfApi->rollbackVersion((int) $m[1], (int) $m[2], $ctx),
            $path === '/api/v1/pdf/templates' && $req->getMethod() === 'GET'
                => $this->canAccessPdfBuilder($ctx, false)
                    ? $this->pdfApi->listTemplates($req, $ctx)
                    : $this->jsonForbidden('Access denied to PDF templates.'),
            $path === '/api/v1/pdf/variables' && $req->getMethod() === 'GET'
                => $this->canAccessPdfBuilder($ctx, false)
                    ? $this->pdfApi->listVariables($req, $ctx)
                    : $this->jsonForbidden('Access denied to PDF variables.'),
            $path === '/api/v1/pdf/compile-blocks' && $req->getMethod() === 'POST'
                => $this->canAccessPdfBuilder($ctx, true)
                    ? $this->pdfApi->compileBlocks($req, $ctx)
                    : $this->jsonForbidden('Access denied to compile PDF blocks.'),
            default => null,
        };
    }

    private function canAccessPdfBuilder(PermissionContext $ctx, bool $isCompile): bool
    {
        if (!$ctx->isAuthenticated() || $this->permissionGuard === null) {
            return false;
        }
        if ($isCompile) {
            return $this->permissionGuard->canAction($ctx, 'edit', 'pdf_templates')
                || $this->permissionGuard->canAction($ctx, 'create', 'pdf_templates')
                || $this->permissionGuard->canTool($ctx, 'pdf_templates');
        }

        return $this->permissionGuard->canView($ctx, 'pdf_templates')
            || $this->permissionGuard->canView($ctx, 'pdf')
            || $this->permissionGuard->canTool($ctx, 'pdf_templates');
    }

    private function jsonForbidden(string $error): ResponseInterface
    {
        $factory = $this->factory ?? new \Nyholm\Psr7\Factory\Psr17Factory();
        $res = $factory->createResponse(403)->withHeader('Content-Type', 'application/json');
        $res->getBody()->write(
            (string) json_encode(['success' => false, 'error' => $error], JSON_THROW_ON_ERROR)
        );

        return $res;
    }

    private function routeDashboardEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx
    ): ?ResponseInterface {
        if ($this->dashboardApi === null) {
            return null;
        }

        return $this->routeDashboardWidgetEndpoints($path, $req, $ctx)
            ?? $this->routeDashboardEventEndpoints($path, $req, $ctx);
    }

    private function routeDashboardWidgetEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx
    ): ?ResponseInterface {
        if ($path === '/api/v1/dashboard/widgets') {
            return match ($req->getMethod()) {
                'GET'   => $this->dashboardApi->actionWidgets($req, $ctx),
                default => null,
            };
        }
        if ($path === '/api/v1/dashboard/widgets/toggle' && $req->getMethod() === 'POST') {
            return $this->dashboardApi->actionToggle($req, $ctx);
        }

        return $this->routeDashboardEventsWidgets($path, $req, $ctx);
    }

    private function routeDashboardEventsWidgets(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx
    ): ?ResponseInterface {
        if ($path === '/api/v1/dashboard/widgets/current-events' && $req->getMethod() === 'GET') {
            return $this->dashboardApi->actionCurrentEvents($req, $ctx);
        }
        if ($path === '/api/v1/dashboard/widgets/overdue-events' && $req->getMethod() === 'GET') {
            return $this->dashboardApi->actionOverdueEvents($req, $ctx);
        }

        return null;
    }

    private function routeDashboardEventEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx
    ): ?ResponseInterface {
        if (preg_match('#^/api/v1/dashboard/events/(\d+)$#', $path, $m) && $req->getMethod() === 'GET') {
            return $this->dashboardApi->actionEventDetails($req, (int) $m[1], $ctx);
        }
        if (preg_match('#^/api/v1/dashboard/events/(\d+)/action$#', $path, $m) && $req->getMethod() === 'POST') {
            return $this->dashboardApi->actionEventAction($req, (int) $m[1], $ctx);
        }

        return null;
    }
}
