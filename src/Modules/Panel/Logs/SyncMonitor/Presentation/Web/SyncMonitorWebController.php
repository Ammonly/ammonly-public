<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Logs\SyncMonitor\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Logs\SyncMonitor\Application\Service\SyncMonitorDashboardService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Web Controller for Synchronization Monitor & Dispatcher.
 *
 * @package App\Modules\Panel\Logs\SyncMonitor\Presentation\Web
 */
final readonly class SyncMonitorWebController
{
    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';
    private const string MODULE_NAME = 'sync_monitor';

    public function __construct(
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private SyncMonitorDashboardService $dashboardService,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
    }

    /**
     * Renders Sync Monitor Dashboard.
     */
    public function index(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isAuthorized($request)) {
            return $this->responseFactory
                ->createResponse(403)
                ->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
        }

        $params = $request->getQueryParams();
        $page = isset($params['page']) && is_numeric($params['page']) ? max(1, (int) $params['page']) : 1;
        $limit = isset($params['limit']) && is_numeric($params['limit'])
            ? max(1, min(100, (int) $params['limit']))
            : 25;

        $dashboard = $this->dashboardService->buildDashboard($page, $limit);

        return (new \App\Core\Engine\Presentation\Web\Support\CentralModuleWorkspaceRenderer(
            $this->twig,
            $this->responseFactory
        ))->renderStandaloneWorkspace($request, self::MODULE_NAME, 'modules/sync_monitor/index.twig', [
            'page_title' => 'Synchronization Center',
            'kpi'        => $dashboard['kpi'],
            'events'     => $dashboard['events'],
            'paginator'  => $dashboard['paginator'],
        ]);
    }

    private function isAuthorized(ServerRequestInterface $request): bool
    {
        if (!$this->resolveActiveTier($request)->isControlPlane()) {
            return false;
        }

        $ctxAttr = $request->getAttribute('permission_context');
        $ctx = $ctxAttr instanceof PermissionContext
            ? $ctxAttr
            : $this->contextFactory?->createFromRequest($request);

        if (
            !$ctx instanceof PermissionContext
            || !$ctx->isAuthenticated()
            || $ctx->actorTierId !== AppTier::controlPlane()->tierId()
            || $this->permissionGuard === null
        ) {
            return false;
        }

        $guard = $this->permissionGuard;

        return $guard->canView($ctx, self::MODULE_NAME)
            || $guard->canView($ctx, 'module', self::MODULE_NAME)
            || $guard->canAction($ctx, 'edit', self::MODULE_NAME)
            || $guard->canTool($ctx, 'system_console');
    }

    private function resolveActiveTier(ServerRequestInterface $request): AppTier
    {
        $attr = $request->getAttribute('tier') ?? $request->getAttribute('request_tier');
        if ($attr instanceof AppTier) {
            return $attr;
        }
        $candidate = is_string($attr) && $attr !== '' ? AppTier::tryFromProfile($attr) : null;

        return $candidate ?? (new TierPrefixResolver())->resolveTier();
    }
}
