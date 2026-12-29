<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Dispatcher\ActiveTierRequestResolver;
use App\Core\Bootstrap\Dispatcher\ModuleRouteDispatcherInterface;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Sync\Presentation\Api\SyncApiController;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Logs\SyncMonitor\Presentation\Web\SyncMonitorWebController;
use App\Modules\Panel\Automation\SyncProfiles\Presentation\Htmx\SyncProfilesHtmxController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Domain Route Dispatcher for Synchronization Monitor, Profile Manager, and APIs.
 *
 * @package App\Core\Sync\Presentation\Dispatcher
 */
final readonly class SyncRouteDispatcher implements ModuleRouteDispatcherInterface
{
    private const string MODULE_SYNC_MONITOR = 'sync_monitor';
    private const string MODULE_SYNC_PROFILES = 'sync_profiles';

    public function __construct(
        private ?SyncMonitorWebController $webController = null,
        private ?SyncApiController $apiController = null,
        private ?SyncProfilesHtmxController $profilesHtmxController = null,
        private ?AuthenticatedOnlyMiddleware $authMiddleware = null,
        private ?Psr17Factory $psr17Factory = null,
        private ?MiddlewareInterface $apiTokenMiddleware = null,
        private ?MiddlewareInterface $csrfMiddleware = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?TrustedDomainService $trustedDomainService = null,
    ) {
    }

    public function canDispatch(string $path): bool
    {
        if (!(new TierPrefixResolver())->resolveTier()->isControlPlane()) {
            return false;
        }

        return $this->matchesRoute($path);
    }

    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        if (!$this->matchesRoute($path)) {
            return null;
        }

        if (!$this->resolveActiveTier($request)->isControlPlane()) {
            return ($this->psr17Factory ?? new Psr17Factory())->createResponse(403);
        }

        return $this->routePanelRequest($path, $request);
    }

    private function routePanelRequest(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        if (($path === '/sync/monitor' || $path === '/admin/sync/monitor') && $method === 'GET') {
            return $this->dispatchWebIndex($request);
        }

        return str_starts_with($path, '/htmx/sync/profiles/')
            ? $this->dispatchProfilesHtmx($path, $method, $request)
            : $this->dispatchApiOrNull($path, $method, $request);
    }

    private function matchesRoute(string $path): bool
    {
        return $path === '/sync/monitor'
            || $path === '/admin/sync/monitor'
            || str_starts_with($path, '/htmx/sync/profiles/')
            || str_starts_with($path, '/api/v1/sync/');
    }

    private function resolveActiveTier(ServerRequestInterface $request): AppTier
    {
        return ActiveTierRequestResolver::resolve(
            $request,
            trustedDomainService: $this->trustedDomainService
        );
    }

    private function dispatchApiOrNull(string $path, string $method, ServerRequestInterface $req): ?ResponseInterface
    {
        return str_starts_with($path, '/api/v1/sync/')
            ? $this->dispatchApiRoute($path, $method, $req)
            : null;
    }

    private function dispatchProfilesHtmx(
        string $path,
        string $method,
        ServerRequestInterface $request
    ): ?ResponseInterface {
        if ($this->profilesHtmxController === null) {
            return null;
        }

        $handler = $this->createCallableHandler(
            fn(ServerRequestInterface $req): ResponseInterface => $this->resolveProfilesHtmxResponse(
                $path,
                $method,
                $req
            )
        );

        $authHandler = $this->authMiddleware !== null
            ? $this->createCallableHandler(
                fn(ServerRequestInterface $req): ResponseInterface => $this->authMiddleware->process($req, $handler)
            )
            : $handler;

        return $this->csrfMiddleware !== null
            ? $this->csrfMiddleware->process($request, $authHandler)
            : $authHandler->handle($request);
    }

    private function resolveProfilesHtmxResponse(
        string $path,
        string $method,
        ServerRequestInterface $req
    ): ResponseInterface {
        $ctrl = $this->profilesHtmxController;
        $psr17 = $this->psr17Factory ?? new Psr17Factory();
        $isPost = $method === 'POST';
        $isDelete = in_array($method, ['POST', 'DELETE'], true);

        $isWidgetGet = (bool) preg_match('#^/htmx/sync/profiles/(\d+)/widget$#', $path);
        if (!$this->canAccessProfiles($req, !$isWidgetGet)) {
            return $psr17->createResponse(403);
        }

        $response = match (true) {
            $ctrl === null => null,
            (bool) preg_match('#^/htmx/sync/profiles/(\d+)/widget$#', $path, $m)
                => $ctrl->renderWidget($req, (int) $m[1]),
            (bool) preg_match('#^/htmx/sync/profiles/(\d+)/module/add$#', $path, $m)
                => $isPost
                    ? $ctrl->addModule($req, (int) $m[1])
                    : $psr17->createResponse(405)->withHeader('Allow', 'POST'),
            (bool) preg_match('#^/htmx/sync/profiles/(\d+)/module/(\d+)/delete$#', $path, $m)
                => $isDelete
                    ? $ctrl->deleteModule($req, (int) $m[1], (int) $m[2])
                    : $psr17->createResponse(405)->withHeader('Allow', 'POST, DELETE'),
            (bool) preg_match('#^/htmx/sync/profiles/(\d+)/module/(\d+)/toggle$#', $path, $m)
                => $isPost
                    ? $ctrl->toggleModule($req, (int) $m[1], (int) $m[2])
                    : $psr17->createResponse(405)->withHeader('Allow', 'POST'),
            (bool) preg_match('#^/htmx/sync/profiles/(\d+)/module/(\d+)/update$#', $path, $m)
                => $isPost
                    ? $ctrl->updateModule($req, (int) $m[1], (int) $m[2])
                    : $psr17->createResponse(405)->withHeader('Allow', 'POST'),
            (bool) preg_match('#^/htmx/sync/profiles/(\d+)/module/(\d+)/auto-map$#', $path, $m)
                => $isPost
                    ? $ctrl->autoMapFields($req, (int) $m[1], (int) $m[2])
                    : $psr17->createResponse(405)->withHeader('Allow', 'POST'),
            (bool) preg_match('#^/htmx/sync/profiles/(\d+)/module/(\d+)/field$#', $path, $m)
                => $isPost
                    ? $ctrl->addFieldMapping($req, (int) $m[1], (int) $m[2])
                    : $psr17->createResponse(405)->withHeader('Allow', 'POST'),
            (bool) preg_match('#^/htmx/sync/profiles/(\d+)/field/(\d+)/toggle-direction$#', $path, $m)
                => $isPost
                    ? $ctrl->toggleFieldDirection($req, (int) $m[1], (int) $m[2])
                    : $psr17->createResponse(405)->withHeader('Allow', 'POST'),
            (bool) preg_match('#^/htmx/sync/profiles/(\d+)/field/(\d+)$#', $path, $m)
                => $isDelete
                    ? $ctrl->deleteFieldMapping($req, (int) $m[1], (int) $m[2])
                    : $psr17->createResponse(405)->withHeader('Allow', 'POST, DELETE'),
            default => null,
        };

        return $response ?? $psr17->createResponse(404);
    }

    private function dispatchApiRoute(string $path, string $method, ServerRequestInterface $request): ?ResponseInterface
    {
        if ($this->apiController === null) {
            return null;
        }
        if ($this->apiTokenMiddleware === null) {
            return ($this->psr17Factory ?? new Psr17Factory())->createResponse(401);
        }

        $innerHandler = $this->createCallableHandler(
            fn(ServerRequestInterface $req): ResponseInterface => $this->resolveApiRouteResponse($path, $method, $req)
        );
        $handler = $this->createCallableHandler(
            function (ServerRequestInterface $req) use ($innerHandler): ResponseInterface {
                if ($this->csrfMiddleware !== null && $req->getAttribute('auth_type') === 'session') {
                    return $this->csrfMiddleware->process($req, $innerHandler);
                }

                return $innerHandler->handle($req);
            }
        );

        return $this->apiTokenMiddleware->process($request, $handler);
    }

    private function resolveApiRouteResponse(
        string $path,
        string $method,
        ServerRequestInterface $req
    ): ResponseInterface {
        $ctrl = $this->apiController;
        $retryMatch = [];
        $response = match (true) {
            $ctrl === null => null,
            $path === '/api/v1/sync/record' && $method === 'POST' => SyncExecutionContext::run(
                static fn(): ResponseInterface => $ctrl->actionSyncRecord($req),
                $req
            ),
            $path === '/api/v1/sync/events' && $method === 'GET' => $ctrl->actionRecentEvents($req),
            $method === 'POST' && preg_match('#^/api/v1/sync/retry/(\d+)$#', $path, $retryMatch) === 1
                => SyncExecutionContext::run(
                    static fn(): ResponseInterface => $ctrl->actionRetry($retryMatch[1], $req),
                    $req
                ),
            default => null,
        };

        return $response ?? ($this->psr17Factory ?? new Psr17Factory())->createResponse(404);
    }

    private function dispatchWebIndex(ServerRequestInterface $request): ResponseInterface
    {
        $psr17 = $this->psr17Factory ?? new Psr17Factory();
        if ($this->webController === null) {
            return $psr17->createResponse(404);
        }

        $ctrl = $this->webController;
        $handler = $this->createCallableHandler(
            fn(ServerRequestInterface $req): ResponseInterface => $this->canAccessMonitor($req)
                ? $ctrl->index($req)
                : $psr17->createResponse(403)
        );

        return $this->authMiddleware !== null
            ? $this->authMiddleware->process($request, $handler)
            : $handler->handle($request);
    }

    private function resolveContext(ServerRequestInterface $request): ?PermissionContext
    {
        $ctxAttr = $request->getAttribute('permission_context');
        if ($ctxAttr instanceof PermissionContext) {
            return $ctxAttr;
        }

        return $this->contextFactory?->createFromRequest($request);
    }

    private function canAccessMonitor(ServerRequestInterface $request): bool
    {
        $ctx = $this->resolveContext($request);
        if (!$ctx instanceof PermissionContext || !$ctx->isAuthenticated() || $this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canView($ctx, self::MODULE_SYNC_MONITOR)
            || $this->permissionGuard->canView($ctx, 'module', self::MODULE_SYNC_MONITOR)
            || $this->permissionGuard->canAction($ctx, 'edit', self::MODULE_SYNC_MONITOR)
            || $this->permissionGuard->canTool($ctx, 'system_console');
    }

    private function canAccessProfiles(ServerRequestInterface $request, bool $isMutating): bool
    {
        $ctx = $this->resolveContext($request);
        if (!$ctx instanceof PermissionContext || !$ctx->isAuthenticated() || $this->permissionGuard === null) {
            return false;
        }

        if (
            $this->permissionGuard->canAction($ctx, 'edit', self::MODULE_SYNC_PROFILES)
            || $this->permissionGuard->canTool($ctx, 'system_console')
        ) {
            return true;
        }

        return !$isMutating && (
            $this->permissionGuard->canView($ctx, self::MODULE_SYNC_PROFILES)
            || $this->permissionGuard->canView($ctx, 'module', self::MODULE_SYNC_PROFILES)
        );
    }

    /**
     * @param callable(ServerRequestInterface): ResponseInterface $callback
     */
    private function createCallableHandler(callable $callback): RequestHandlerInterface
    {
        return new class($callback) implements RequestHandlerInterface {
            /** @var callable(ServerRequestInterface): ResponseInterface */
            private $fn;

            /**
             * @param callable(ServerRequestInterface): ResponseInterface $fn
             */
            public function __construct(callable $fn)
            {
                $this->fn = $fn;
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return ($this->fn)($req);
            }
        };
    }
}
