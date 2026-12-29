<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Presentation\Web\AccessWebController;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Security\Http\WebRouteRateLimiter;
use App\Core\Security\Middleware\CsrfMiddleware;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Queue\Presentation\Api\UserTasksApiController;
use App\Modules\Panel\Start\Notifications\Presentation\Api\UserNotificationsApiController;
use App\Modules\Workspace\Desk\Dav\Presentation\Web\DavSetupWebController;
use App\Modules\Workspace\Start\Comments\Presentation\Web\MentionsWebController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Modular route dispatcher for Core System, Authentication, User Impersonation, Access, DAV & Topbar Drawers.
 */
final readonly class CoreSystemRouteDispatcher implements TierRestrictedRouteDispatcherInterface
{
    private const string ROUTE_SETTINGS_ACCESS = '/settings/access';
    private const string ROUTE_HTMX_TASKS_DRAWER = '/htmx/tasks/drawer';
    private const string ROUTE_HTMX_NOTIF_DRAWER = '/htmx/notifications/drawer';
    private const string ROUTE_HTMX_NOTIF_READ = '/htmx/notifications/read';
    private const string ROUTE_HTMX_NOTIF_READ_ALL = '/htmx/notifications/read-all';
    private const string PREFIX_DAV = '/dav/';

    private AuthAndImpersonationRouteDispatcher $authDispatcher;

    public function __construct(
        private ?MentionsWebController $mentionsWebController,
        private ?AccessWebController $accessWebController,
        private ?DavSetupWebController $davSetupWebController,
        private PermissionContextFactory $contextFactory,
        private AuthenticatedOnlyMiddleware $authMiddleware,
        private Psr17Factory $psr17Factory,
        AuthAndImpersonationRouteDispatcher $authDispatcher,
        private ?UserTasksApiController $userTasksController = null,
        private ?UserNotificationsApiController $userNotificationsController = null,
        private ?CsrfMiddleware $csrfMiddleware = null,
    ) {
        $this->authDispatcher = $authDispatcher;
    }

    public function canDispatch(string $path): bool
    {
        return $path === '/mentions'
            || $path === '/mentions/'
            || $path === '/api/mentions/search'
            || $path === self::ROUTE_HTMX_TASKS_DRAWER
            || $this->isNotificationsHtmxRoute($path)
            || $path === self::ROUTE_SETTINGS_ACCESS
            || $path === '/settings/access/admin'
            || $path === '/settings/access/user'
            || $path === '/system/access/admin'
            || $path === '/system/access/user'
            || $path === '/settings/access/rules/drawer'
            || $path === '/settings/access/rules-drawer'
            || $path === '/system/access/rules-drawer'
            || str_starts_with($path, self::PREFIX_DAV)
            || $this->authDispatcher->canDispatch($path);
    }

    public function resolveTierRequirement(string $path): ?TierRouteRequirement
    {
        if (str_starts_with($path, self::PREFIX_DAV)) {
            return TierRouteRequirement::capability('dav');
        }
        if (str_starts_with($path, self::ROUTE_SETTINGS_ACCESS) || str_starts_with($path, '/system/access')) {
            return TierRouteRequirement::controlPlane();
        }

        return null;
    }

    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        if ($this->authDispatcher->canDispatch($path)) {
            return $this->authDispatcher->dispatch($path, $request);
        }

        return match (true) {
            $path === self::ROUTE_HTMX_TASKS_DRAWER => $this->dispatchUserTasksDrawerRoute($request),
            $this->isNotificationsHtmxRoute($path) => $this->dispatchUserNotificationsHtmxRoute($path, $request),
            $path === '/mentions' || $path === '/mentions/' || $path === '/api/mentions/search' =>
                $this->dispatchMentionsWebRoute($request),
            $path === self::ROUTE_SETTINGS_ACCESS
            || $path === '/settings/access/admin'
            || $path === '/settings/access/user'
            || $path === '/system/access/admin'
            || $path === '/system/access/user' => $this->dispatchAccessWebRoute($request),
            $path === '/settings/access/rules/drawer'
            || $path === '/settings/access/rules-drawer'
            || $path === '/system/access/rules-drawer' => $this->dispatchAccessRulesDrawerRoute($request),
            str_starts_with($path, self::PREFIX_DAV) => $this->dispatchDavRoutes($path, $request),
            default => null,
        };
    }

    private function isNotificationsHtmxRoute(string $path): bool
    {
        return $path === self::ROUTE_HTMX_NOTIF_DRAWER
            || $path === self::ROUTE_HTMX_NOTIF_READ
            || $path === self::ROUTE_HTMX_NOTIF_READ_ALL;
    }

    private function dispatchUserTasksDrawerRoute(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->userTasksController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        return $this->authMiddleware->process(
            $request,
            new class($this->userTasksController) implements RequestHandlerInterface {
                public function __construct(private UserTasksApiController $controller)
                {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    return $this->controller->drawerPartial($req);
                }
            }
        );
    }

    private function dispatchUserNotificationsHtmxRoute(
        string $path,
        ServerRequestInterface $request,
    ): ResponseInterface {
        if ($this->userNotificationsController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        $method = strtoupper($request->getMethod());
        $expectedMethod = $path === self::ROUTE_HTMX_NOTIF_DRAWER ? 'GET' : 'POST';
        if ($method !== $expectedMethod) {
            return $this->psr17Factory->createResponse(405);
        }

        $authProtected = $this->buildNotificationsAuthHandler($this->userNotificationsController, $path);
        if ($method === 'POST') {
            $response = $this->csrfMiddleware !== null
                ? $this->csrfMiddleware->process($request, $authProtected)
                : $this->psr17Factory->createResponse(403);
        } else {
            $response = $authProtected->handle($request);
        }

        return $response;
    }

    private function buildNotificationsAuthHandler(
        UserNotificationsApiController $controller,
        string $path,
    ): RequestHandlerInterface {
        $readRoute = self::ROUTE_HTMX_NOTIF_READ;
        $readAllRoute = self::ROUTE_HTMX_NOTIF_READ_ALL;

        return new class(
            $this->authMiddleware,
            $controller,
            $path,
            $readRoute,
            $readAllRoute
        ) implements RequestHandlerInterface {
            public function __construct(
                private AuthenticatedOnlyMiddleware $authMiddleware,
                private UserNotificationsApiController $controller,
                private string $path,
                private string $readRoute,
                private string $readAllRoute,
            ) {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return $this->authMiddleware->process(
                    $req,
                    new class(
                        $this->controller,
                        $this->path,
                        $this->readRoute,
                        $this->readAllRoute
                    ) implements RequestHandlerInterface {
                        public function __construct(
                            private UserNotificationsApiController $ctrl,
                            private string $routePath,
                            private string $readRoute,
                            private string $readAllRoute,
                        ) {
                        }

                        public function handle(ServerRequestInterface $innerReq): ResponseInterface
                        {
                            return match ($this->routePath) {
                                $this->readRoute    => $this->ctrl->markReadHtmx($innerReq),
                                $this->readAllRoute => $this->ctrl->markAllReadHtmx($innerReq),
                                default             => $this->ctrl->drawerPartial($innerReq),
                            };
                        }
                    }
                );
            }
        };
    }

    private function dispatchMentionsWebRoute(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->mentionsWebController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        return $this->authMiddleware->process(
            $request,
            new class($this->mentionsWebController, $this->contextFactory) implements RequestHandlerInterface {
                public function __construct(
                    private MentionsWebController $controller,
                    private PermissionContextFactory $contextFactory,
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

    private function dispatchAccessWebRoute(ServerRequestInterface $request): ResponseInterface
    {
        if (!TierAccessPolicy::canManageSystemMetadata($this->resolveActiveTier($request))) {
            return $this->psr17Factory->createResponse(403);
        }
        if ($this->accessWebController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        return $this->authMiddleware->process(
            $request,
            new class($this->accessWebController) implements RequestHandlerInterface {
                public function __construct(private AccessWebController $controller)
                {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    return $this->controller->index($req);
                }
            }
        );
    }

    private function dispatchAccessRulesDrawerRoute(ServerRequestInterface $request): ResponseInterface
    {
        if (!TierAccessPolicy::canManageSystemMetadata($this->resolveActiveTier($request))) {
            return $this->psr17Factory->createResponse(403);
        }
        if ($this->accessWebController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        return $this->authMiddleware->process(
            $request,
            new class($this->accessWebController) implements RequestHandlerInterface {
                public function __construct(private AccessWebController $controller)
                {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    $params = $req->getQueryParams();

                    return $this->controller->rulesDrawer($req, (string) ($params['module'] ?? ''));
                }
            }
        );
    }

    private function resolveActiveTier(ServerRequestInterface $request): AppTier
    {
        return ActiveTierRequestResolver::resolve($request);
    }

    private function dispatchDavRoutes(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        $explicitTier = $request->getAttribute('active_tier');
        if ($explicitTier instanceof AppTier && !TierAccessPolicy::hasCapability($explicitTier, 'dav')) {
            return $this->psr17Factory->createResponse(403);
        }
        $response = null;
        if (preg_match('#^/dav/setup/([\w-]+)$#', $path, $m)) {
            $rateLimited = WebRouteRateLimiter::checkOrReject($request, $this->psr17Factory, 'web_dav_setup', 20);
            $response = $rateLimited ?? ($this->davSetupWebController !== null
                ? $this->davSetupWebController->setupPage($m[1])
                : $this->psr17Factory->createResponse(404));
        } elseif (preg_match('#^/dav/profile/([\w-]+)\.mobileconfig$#', $path, $m)) {
            $rateLimited = WebRouteRateLimiter::checkOrReject($request, $this->psr17Factory, 'web_dav_profile', 20);
            $response = $rateLimited ?? ($this->davSetupWebController !== null
                ? $this->davSetupWebController->downloadAppleProfile($m[1])
                : $this->psr17Factory->createResponse(404));
        }

        return $response;
    }
}
