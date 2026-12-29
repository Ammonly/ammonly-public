<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Updates\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Dispatcher\ModuleRouteDispatcherInterface;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Server\Updates\Presentation\Api\SystemUpdatesApiController;
use App\Modules\Panel\Server\Updates\Presentation\Htmx\SystemUpdatesHtmxController;
use App\Modules\Panel\Server\Updates\Presentation\Web\SystemUpdatesWebController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\User\CurrentUser;

/**
 * Route dispatcher for Panel System Updates Web (`/system/updates`) and HTMX (`/htmx/system/updates/*`) routes.
 *
 * @package App\Modules\Panel\Server\Updates\Presentation\Dispatcher
 */
final readonly class SystemUpdatesRouteDispatcher implements ModuleRouteDispatcherInterface
{
    public function __construct(
        private ?SystemUpdatesWebController $webController = null,
        private ?SystemUpdatesHtmxController $htmxController = null,
        private ?AuthenticatedOnlyMiddleware $authMiddleware = null,
        private ?Psr17Factory $psr17Factory = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?CurrentUser $currentUser = null,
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
        $guardCode = !$this->resolveActiveTier($request)->isControlPlane() ? 403 : 0;
        if ($guardCode === 0 && strtoupper($request->getMethod()) !== 'GET') {
            $guardCode = 405;
        }
        if ($guardCode !== 0) {
            return ($this->psr17Factory ?? new Psr17Factory())->createResponse($guardCode);
        }

        $hydratedRequest = $this->hydratePermissionContext($request);
        $normalized = rtrim($path, '/');
        $isIndexRoute = $normalized === '/system/updates' || $normalized === '/admin/system/updates';

        return $isIndexRoute
            ? $this->dispatchWebIndex($hydratedRequest)
            : $this->dispatchHtmx($normalized, $hydratedRequest);
    }

    private function hydratePermissionContext(ServerRequestInterface $request): ServerRequestInterface
    {
        if (
            $this->contextFactory === null
            || $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE) !== null
        ) {
            return $request;
        }

        return $request->withAttribute(
            PermissionContextMiddleware::REQUEST_ATTRIBUTE,
            $this->contextFactory->createFromRequest($request)
        );
    }

    private function matchesRoute(string $path): bool
    {
        $normalized = rtrim($path, '/');

        return $normalized === '/system/updates'
            || $normalized === '/admin/system/updates'
            || str_starts_with($normalized, '/htmx/system/updates/');
    }

    private function dispatchWebIndex(ServerRequestInterface $request): ResponseInterface
    {
        $ctrl = $this->webController;
        if ($ctrl === null) {
            return ($this->psr17Factory ?? new Psr17Factory())->createResponse(404);
        }

        return $this->executeProtected($request, static fn(ServerRequestInterface $req) => $ctrl->index($req));
    }

    private function dispatchHtmx(string $normalizedPath, ServerRequestInterface $request): ?ResponseInterface
    {
        $ctrl = $this->htmxController;
        if ($ctrl === null) {
            return null;
        }

        $action = $this->resolveHtmxAction($normalizedPath, $ctrl);

        return $action !== null ? $this->executeProtected($request, $action) : null;
    }

    /**
     * @return (callable(ServerRequestInterface): ResponseInterface)|null
     */
    private function resolveHtmxAction(string $normalizedPath, SystemUpdatesHtmxController $ctrl): ?callable
    {
        $action = match ($normalizedPath) {
            '/htmx/system/updates/history'  => static fn(ServerRequestInterface $req) => $ctrl->historyPartial($req),
            '/htmx/system/updates/hotfixes' => static fn(ServerRequestInterface $req) => $ctrl->hotfixesPartial($req),
            default                         => null,
        };
        $hfRegex = '#^/htmx/system/updates/hotfix-log-modal/(\d+)$#';
        $relRegex = '#^/htmx/system/updates/log-modal/(\d+)$#';
        if ($action === null && preg_match($hfRegex, $normalizedPath, $hm) === 1) {
            $hotfixId = (int) $hm[1];
            $action = static fn(ServerRequestInterface $req) => $ctrl->hotfixLogModal($hotfixId, $req);
        } elseif ($action === null && preg_match($relRegex, $normalizedPath, $m) === 1) {
            $recordId = (int) $m[1];
            $action = static fn(ServerRequestInterface $req) => $ctrl->logModal($recordId, $req);
        }

        return $action;
    }

    /**
     * @param callable(ServerRequestInterface): ResponseInterface $action
     */
    private function executeProtected(ServerRequestInterface $request, callable $action): ResponseInterface
    {
        $coreCallback = function (ServerRequestInterface $req) use ($action): ResponseInterface {
            if (!$this->isAuthorizedToView($req)) {
                return ($this->psr17Factory ?? new Psr17Factory())->createResponse(403);
            }

            return $action($req);
        };

        return $this->authMiddleware !== null
            ? $this->authMiddleware->process($request, $this->wrapCallable($coreCallback))
            : $coreCallback($request);
    }

    private function isAuthorizedToView(ServerRequestInterface $request): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }

        $attr = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE);
        $ctx = null;
        if ($attr instanceof PermissionContext) {
            $ctx = $attr;
        } elseif ($this->currentUser !== null && !$this->currentUser->isGuest()) {
            $ctx = PermissionContext::fromSession(['id' => (int) $this->currentUser->getId()], '127.0.0.1');
        }

        return $ctx !== null
            && $ctx->isAuthenticated()
            && $this->permissionGuard->canView($ctx, SystemUpdatesApiController::MODULE_NAME);
    }

    private function resolveActiveTier(ServerRequestInterface $request): AppTier
    {
        $attr = $request->getAttribute('tier') ?? $request->getAttribute('request_tier');
        if ($attr instanceof AppTier) {
            return $attr;
        }
        $fromAttr = is_string($attr) && $attr !== '' ? AppTier::tryFromProfile($attr) : null;
        $scope = $request->getAttribute('app_scope');
        $fromScope = is_string($scope) && $scope !== '' && $scope !== 'admin'
            ? AppTier::tryFromProfile($scope)
            : null;
        $host = ClientIpResolver::fromEnvironment()->resolveHost($request);
        $hostTier = $host !== '' ? AppTier::tryFromHost($host) : null;

        return $fromAttr ?? $fromScope ?? $hostTier ?? (new TierPrefixResolver())->resolveTier();
    }

    /**
     * @param callable(ServerRequestInterface): ResponseInterface $fn
     */
    private function wrapCallable(callable $fn): RequestHandlerInterface
    {
        return new class ($fn) implements RequestHandlerInterface {
            public function __construct(private $callback)
            {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return ($this->callback)($req);
            }
        };
    }
}
