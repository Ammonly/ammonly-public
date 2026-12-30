<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Dispatcher\ModuleRouteDispatcherInterface;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Middleware\CsrfMiddleware;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Server\Debugging\Presentation\Api\DebuggingApiController;
use App\Modules\Panel\Server\Debugging\Presentation\Htmx\DebuggingHtmxController;
use App\Modules\Panel\Server\Debugging\Presentation\Web\DebuggingWebController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\User\CurrentUser;

/**
 * Route Dispatcher for the Debugging module.
 *
 * Handles Web interface (/system/debugging), REST API (/api/v1/debugging/*), and HTMX swaps (/htmx/debugging/*).
 *
 * @package App\Modules\Panel\Server\Debugging\Presentation\Dispatcher
 */
final readonly class DebuggingRouteDispatcher implements ModuleRouteDispatcherInterface
{
    private const string MODULE_NAME = 'system_debugging';

    /** @var list<array{method: string, pattern: string, cap: string, csrf: bool, action: string}> */
    private const array HTMX_TIER_ROUTES = [
        [
            'method' => 'POST',
            'pattern' => '#^/htmx/debugging/tier/([a-z0-9_-]+)/level$#i',
            'cap' => 'change_level',
            'csrf' => true,
            'action' => 'changeLevel',
        ],
        [
            'method' => 'POST',
            'pattern' => '#^/htmx/debugging/tier/([a-z0-9_-]+)/logs/clear$#i',
            'cap' => 'clear_logs',
            'csrf' => true,
            'action' => 'clearLogs',
        ],
        [
            'method' => 'GET',
            'pattern' => '#^/htmx/debugging/tier/([a-z0-9_-]+)/logs$#i',
            'cap' => 'view',
            'csrf' => false,
            'action' => 'searchLogs',
        ],
        [
            'method' => 'GET',
            'pattern' => '#^/htmx/debugging/tier/([a-z0-9_-]+)$#i',
            'cap' => 'view',
            'csrf' => false,
            'action' => 'switchTier',
        ],
    ];

    /** @var list<array{method: string, pattern: string, cap: string, csrf: bool, action: string}> */
    private const array API_TIER_ROUTES = [
        [
            'method' => 'POST',
            'pattern' => '#^/api/v1/debugging/tier/([a-z0-9_-]+)/level$#i',
            'cap' => 'change_level',
            'csrf' => true,
            'action' => 'setLevel',
        ],
        [
            'method' => 'POST',
            'pattern' => '#^/api/v1/debugging/tier/([a-z0-9_-]+)/logs/clear$#i',
            'cap' => 'clear_logs',
            'csrf' => true,
            'action' => 'clearLogs',
        ],
        [
            'method' => 'GET',
            'pattern' => '#^/api/v1/debugging/tier/([a-z0-9_-]+)/logs/download$#i',
            'cap' => 'download_logs',
            'csrf' => false,
            'action' => 'downloadLog',
        ],
        [
            'method' => 'GET',
            'pattern' => '#^/api/v1/debugging/tier/([a-z0-9_-]+)/logs$#i',
            'cap' => 'view',
            'csrf' => false,
            'action' => 'getLogs',
        ],
        [
            'method' => 'GET',
            'pattern' => '#^/api/v1/debugging/tier/([a-z0-9_-]+)$#i',
            'cap' => 'view',
            'csrf' => false,
            'action' => 'getTier',
        ],
    ];

    public function __construct(
        private ?DebuggingWebController $webController = null,
        private ?DebuggingApiController $apiController = null,
        private ?DebuggingHtmxController $htmxController = null,
        private ?AuthenticatedOnlyMiddleware $authMiddleware = null,
        private ?CsrfMiddleware $csrfMiddleware = null,
        private ?Psr17Factory $psr17Factory = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?CurrentUser $currentUser = null
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function canDispatch(string $path): bool
    {
        if (!(new TierPrefixResolver())->resolveTier()->isControlPlane()) {
            return false;
        }

        return $this->matchesRoute($path);
    }

    /**
     * {@inheritdoc}
     */
    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        if (!$this->matchesRoute($path)) {
            return null;
        }

        if (!$this->resolveActiveTier($request)->isControlPlane()) {
            return ($this->psr17Factory ?? new Psr17Factory())->createResponse(403);
        }

        if ($this->contextFactory !== null
            && $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE) === null
        ) {
            $request = $request->withAttribute(
                PermissionContextMiddleware::REQUEST_ATTRIBUTE,
                $this->contextFactory->createFromRequest($request)
            );
        }

        return $this->dispatchPanelRoute($path, $request);
    }

    private function dispatchPanelRoute(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        $normalized = rtrim($path, '/');
        $method = strtoupper($request->getMethod());
        $isWebIndex = ($normalized === '/system/debugging' || $normalized === '/admin/system/debugging')
            && $method === 'GET';

        return match (true) {
            $isWebIndex => $this->dispatchWebIndex($request),
            str_starts_with($path, '/htmx/debugging/') => $this->dispatchHtmx($path, $request),
            str_starts_with($path, '/api/v1/debugging/') => $this->dispatchApi($path, $request),
            default => null,
        };
    }

    private function matchesRoute(string $path): bool
    {
        $normalized = rtrim($path, '/');
        return $normalized === '/system/debugging'
            || $normalized === '/admin/system/debugging'
            || str_starts_with($path, '/api/v1/debugging/')
            || str_starts_with($path, '/htmx/debugging/');
    }

    private function resolveActiveTier(ServerRequestInterface $request): AppTier
    {
        $attr = $request->getAttribute('tier') ?? $request->getAttribute('request_tier');
        if ($attr instanceof AppTier) {
            return $attr;
        }

        foreach ($this->extractTierProfileCandidates($request, $attr) as $candidate) {
            $tier = AppTier::tryFromProfile($candidate);
            if ($tier !== null) {
                return $tier;
            }
        }

        $host = ClientIpResolver::fromEnvironment()->resolveHost($request);
        $hostTier = $host !== '' ? AppTier::tryFromHost($host) : null;

        return $hostTier ?? (new TierPrefixResolver())->resolveTier();
    }

    /**
     * @return list<string>
     */
    private function extractTierProfileCandidates(ServerRequestInterface $request, mixed $attr): array
    {
        $scope = $request->getAttribute('app_scope');
        $rawCandidates = [
            is_string($attr) ? $attr : '',
            is_string($scope) && $scope !== 'admin' ? $scope : '',
        ];

        return array_values(array_filter($rawCandidates, static fn(string $val): bool => $val !== ''));
    }

    private function dispatchWebIndex(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->webController === null) {
            return ($this->psr17Factory ?? new Psr17Factory())->createResponse(404);
        }

        $ctrl = $this->webController;

        return $this->executeProtected($request, 'view', false, static fn($req) => $ctrl->index($req));
    }

    private function dispatchHtmx(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        if ($this->htmxController === null) {
            return null;
        }

        return $this->dispatchTierRouteTable(self::HTMX_TIER_ROUTES, $this->htmxController, $path, $request);
    }

    private function dispatchApi(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        if ($this->apiController === null) {
            return null;
        }

        $ctrl = $this->apiController;
        if ($path === '/api/v1/debugging/tiers' && strtoupper($request->getMethod()) === 'GET') {
            return $this->executeProtected($request, 'view', false, static fn($req) => $ctrl->listTiers($req));
        }

        return $this->dispatchTierRouteTable(self::API_TIER_ROUTES, $ctrl, $path, $request);
    }

    /**
     * @param list<array{method: string, pattern: string, cap: string, csrf: bool, action: string}> $routes
     */
    private function dispatchTierRouteTable(
        array $routes,
        object $controller,
        string $path,
        ServerRequestInterface $request,
    ): ?ResponseInterface {
        $method = strtoupper($request->getMethod());
        foreach ($routes as $route) {
            if ($method === $route['method'] && preg_match($route['pattern'], $path, $m) === 1) {
                $action = $route['action'];
                $tierSlug = $m[1];

                return $this->executeProtected(
                    $request,
                    $route['cap'],
                    $route['csrf'],
                    static fn(ServerRequestInterface $req): ResponseInterface => $controller->{$action}($req, $tierSlug)
                );
            }
        }

        return null;
    }

    /**
     * Enforces authentication, fail-close PermissionGuard capabilities, and fail-close CSRF on mutations.
     *
     * @param callable(ServerRequestInterface): ResponseInterface $action
     */
    private function executeProtected(
        ServerRequestInterface $request,
        string $capability,
        bool $requireCsrf,
        callable $action
    ): ResponseInterface {
        $coreCallback = function (
            ServerRequestInterface $req
        ) use ($capability, $requireCsrf, $action): ResponseInterface {
            if (!$this->isAuthorized($req, $capability) || ($requireCsrf && $this->csrfMiddleware === null)) {
                return ($this->psr17Factory ?? new Psr17Factory())->createResponse(403);
            }

            return $requireCsrf
                ? $this->csrfMiddleware->process($req, $this->wrapCallable($action))
                : $action($req);
        };

        return $this->authMiddleware !== null
            ? $this->authMiddleware->process($request, $this->wrapCallable($coreCallback))
            : $coreCallback($request);
    }

    private function isAuthorized(ServerRequestInterface $request, string $capability): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }

        $context = $this->resolvePermissionContext($request);
        if ($context === null || !$context->isAuthenticated()) {
            return false;
        }

        return $capability === 'view'
            ? $this->permissionGuard->canView($context, self::MODULE_NAME)
            : $this->permissionGuard->canAction($context, $capability, self::MODULE_NAME);
    }

    private function resolvePermissionContext(ServerRequestInterface $request): ?PermissionContext
    {
        $context = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE);
        if ($context instanceof PermissionContext) {
            return $context;
        }

        if ($this->currentUser !== null && !$this->currentUser->isGuest()) {
            return PermissionContext::fromSession(['id' => (int) $this->currentUser->getId()], '127.0.0.1');
        }

        return null;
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
