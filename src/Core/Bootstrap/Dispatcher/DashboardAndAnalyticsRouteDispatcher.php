<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Dispatcher\Handler\AuthProtectedRequestHandler;
use App\Core\Bootstrap\Dispatcher\Handler\HtmxCommentsRouteHandler;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Security\Middleware\CsrfMiddleware;
use App\Modules\Workspace\Start\Comments\Presentation\Htmx\CommentsHtmxController;
use App\Modules\Workspace\Start\Comments\Presentation\Htmx\MentionsHtmxController;
use App\Core\Dashboard\Presentation\Htmx\DashboardHtmxController;
use App\Core\Dashboard\Presentation\Web\DashboardWebController;
use App\Modules\Workspace\Desk\Maps\Presentation\Htmx\MapHtmxController;
use App\Modules\Workspace\Desk\Maps\Presentation\Web\MapWebController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Modular route dispatcher for Dashboard, Maps, and Comments subsystems.
 */
final readonly class DashboardAndAnalyticsRouteDispatcher implements TierRestrictedRouteDispatcherInterface
{
    private const string ROUTE_MAPS = '/maps';
    private const string PREFIX_HTMX_MAPS = '/htmx/maps/';
    private const string PREFIX_HTMX_COMMENTS = '/htmx/comments/';

    public function __construct(
        private ?DashboardWebController $dashboardWebController,
        private ?DashboardHtmxController $dashboardHtmxController,
        private ?MapWebController $mapWebController,
        private ?MapHtmxController $mapHtmxController,
        private ?CommentsHtmxController $commentsHtmxController,
        private ?MentionsHtmxController $mentionsHtmxController,
        private PermissionContextFactory $contextFactory,
        private AuthenticatedOnlyMiddleware $authMiddleware,
        private CsrfMiddleware $csrfMiddleware,
        private Psr17Factory $psr17Factory
    ) {
    }

    public function canDispatch(string $path): bool
    {
        if (defined('AMMONLY_APP_PROFILE')) {
            $tier = \App\Core\Tier\Domain\Model\AppTier::tryFromProfile((string) constant('AMMONLY_APP_PROFILE'));
            if ($tier !== null && $tier->hasCapability('cms')) {
                return false;
            }
        }

        return $path === '/'
            || $path === '/dashboard'
            || $path === '/admin/dashboard'
            || $path === '/platform/dashboard'
            || $path === '/tenant/dashboard'
            || $path === '/user/dashboard'
            || $path === self::ROUTE_MAPS
            || str_starts_with($path, '/htmx/dashboard/')
            || str_starts_with($path, self::PREFIX_HTMX_MAPS)
            || str_starts_with($path, self::PREFIX_HTMX_COMMENTS);
    }

    public function resolveTierRequirement(string $path): TierRouteRequirement
    {
        if ($path === self::ROUTE_MAPS || str_starts_with($path, self::PREFIX_HTMX_MAPS)) {
            return TierRouteRequirement::nonStorefront('maps');
        }
        if (str_starts_with($path, self::PREFIX_HTMX_COMMENTS)) {
            return TierRouteRequirement::nonStorefront();
        }

        return TierRouteRequirement::nonStorefront('dashboard');
    }

    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        return match (true) {
            $path === '/'
            || $path === '/dashboard'
            || $path === '/admin/dashboard'
            || $path === '/platform/dashboard'
            || $path === '/tenant/dashboard'
            || $path === '/user/dashboard' => $this->dispatchDashboardWebRoute($request),
            $path === self::ROUTE_MAPS => $this->dispatchMapRoute($request),
            str_starts_with($path, '/htmx/dashboard/') => $this->dispatchHtmxDashboardRoutes($path, $request),
            str_starts_with($path, self::PREFIX_HTMX_MAPS) => $this->dispatchHtmxMapRoutes($path, $request),
            str_starts_with($path, self::PREFIX_HTMX_COMMENTS) => $this->dispatchHtmxCommentsRoutes($path, $request),
            default => null,
        };
    }

    private function dispatchDashboardWebRoute(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->dashboardWebController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        return $this->authMiddleware->process(
            $request,
            new class($this->dashboardWebController, $this->contextFactory) implements RequestHandlerInterface {
                public function __construct(
                    private DashboardWebController $controller,
                    private PermissionContextFactory $contextFactory
                ) {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    $ctx = $this->contextFactory->createFromRequest($req);
                    return $this->controller->actionIndex($req, $ctx);
                }
            }
        );
    }

    private function dispatchMapRoute(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->mapWebController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        return $this->authMiddleware->process(
            $request,
            new class($this->mapWebController) implements RequestHandlerInterface {
                public function __construct(private MapWebController $controller)
                {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    return $this->controller->actionIndex($req);
                }
            }
        );
    }

    private function dispatchHtmxMapRoutes(string $path, ServerRequestInterface $request): ResponseInterface
    {
        if ($this->mapHtmxController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        $ctrl = $this->mapHtmxController;
        $psr17 = $this->psr17Factory;
        $ctxFactory = $this->contextFactory;

        $innerHandler = new class($ctrl, $path, $psr17, $ctxFactory) implements RequestHandlerInterface {
            public function __construct(
                private MapHtmxController $ctrl,
                private string $path,
                private Psr17Factory $psr17,
                private PermissionContextFactory $ctxFactory
            ) {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                if (preg_match('#^/htmx/maps/record-modal/([a-zA-Z0-9_-]+)/(\d+)$#', $this->path, $m)) {
                    $ctx = $this->ctxFactory->createFromRequest($req);
                    return $this->ctrl->recordModal($m[1], (int) $m[2], $ctx, $req);
                }
                if ($this->path === '/htmx/maps/batch-modal') {
                    return $this->ctrl->batchModal($req);
                }
                return $this->psr17->createResponse(404);
            }
        };

        $authProtectedHandler = new AuthProtectedRequestHandler($this->authMiddleware, $innerHandler);

        return $this->csrfMiddleware->process($request, $authProtectedHandler);
    }

    private function dispatchHtmxCommentsRoutes(string $path, ServerRequestInterface $request): ResponseInterface
    {
        $innerHandler = new HtmxCommentsRouteHandler(
            $this->commentsHtmxController,
            $this->mentionsHtmxController,
            $path,
            $this->psr17Factory,
            $this->contextFactory
        );
        $authProtectedHandler = new AuthProtectedRequestHandler($this->authMiddleware, $innerHandler);

        return $this->csrfMiddleware->process($request, $authProtectedHandler);
    }

    private function dispatchHtmxDashboardRoutes(
        string $path,
        ServerRequestInterface $request
    ): ResponseInterface {
        if ($this->dashboardHtmxController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        $ctrl = $this->dashboardHtmxController;
        $ctxFactory = $this->contextFactory;
        $psr17 = $this->psr17Factory;

        $innerHandler = new class($ctrl, $path, $ctxFactory, $psr17) implements RequestHandlerInterface {
            public function __construct(
                private DashboardHtmxController $ctrl,
                private string $path,
                private PermissionContextFactory $ctxFactory,
                private Psr17Factory $psr17
            ) {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                $ctx = $this->ctxFactory->createFromRequest($req);

                if (preg_match('#^/htmx/dashboard/event-modal/(\d+)$#', $this->path, $m)) {
                    return $this->ctrl->eventModal((int) $m[1], $ctx);
                }

                return match ($this->path) {
                    '/htmx/dashboard/widget/current-events' => $this->ctrl->widgetCurrentEvents($req, $ctx),
                    '/htmx/dashboard/widget/overdue-events' => $this->ctrl->widgetOverdueEvents($req, $ctx),
                    '/htmx/dashboard/widget-picker' => $this->ctrl->widgetPickerButton($ctx),
                    '/htmx/dashboard/widget/toggle' => strtoupper($req->getMethod()) === 'POST'
                        ? $this->ctrl->toggleWidget($req, $ctx)
                        : $this->psr17->createResponse(405)->withHeader('Allow', 'POST'),
                    default => $this->psr17->createResponse(404),
                };
            }
        };

        $authProtectedHandler = new class($this->authMiddleware, $innerHandler) implements RequestHandlerInterface {
            public function __construct(
                private AuthenticatedOnlyMiddleware $authMiddleware,
                private RequestHandlerInterface $next
            ) {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return $this->authMiddleware->process($req, $this->next);
            }
        };

        return $this->csrfMiddleware->process($request, $authProtectedHandler);
    }
}
