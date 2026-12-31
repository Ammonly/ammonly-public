<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Factory\LogisticsApiFactory;
use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Security\Middleware\CsrfMiddleware;
use App\Modules\Workspace\Logistics\Warehouses\Presentation\Htmx\LogisticsHtmxController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Modular HTMX route dispatcher for `/htmx/logistics/*` interactive warehouse views and conversions.
 */
final readonly class LogisticsHtmxRouteDispatcher implements TierRestrictedRouteDispatcherInterface
{
    private const string PREFIX = '/htmx/logistics/';

    public function __construct(
        private ?LogisticsHtmxController $controller,
        private PermissionContextFactory $contextFactory,
        private AuthenticatedOnlyMiddleware $authMiddleware,
        private Psr17Factory $psr17Factory,
        private ?CsrfMiddleware $csrfMiddleware = null,
    ) {
    }

    public static function fromRouteDispatcher(BootstrapRouteDispatcher $d): self
    {
        $controller = LogisticsApiFactory::createHtmxController(
            $d->centralEngineApiController,
            $d->twig,
            $d->psr17Factory,
            $d->resolvePermissionGuard()
        );

        return new self(
            $controller,
            $d->contextFactory,
            $d->authMiddleware,
            $d->psr17Factory,
            $d->csrfMiddleware
        );
    }

    public function canDispatch(string $path): bool
    {
        return str_starts_with($path, self::PREFIX);
    }

    public function resolveTierRequirement(string $path): ?TierRouteRequirement
    {
        return str_starts_with($path, self::PREFIX)
            ? TierRouteRequirement::capability('commerce_catalog')
            : null;
    }

    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        if (!$this->canDispatch($path)) {
            return null;
        }
        $reqSpec = $this->resolveTierRequirement($path);
        $activeTier = ActiveTierRequestResolver::resolve($request);
        if ($reqSpec !== null && !$reqSpec->isSatisfiedBy($activeTier)) {
            return $this->psr17Factory->createResponse(403);
        }

        return $this->controller !== null
            ? $this->routeLogisticsAction($path, $request, $this->controller)
            : $this->psr17Factory->createResponse(404);
    }

    private function routeLogisticsAction(
        string $path,
        ServerRequestInterface $request,
        LogisticsHtmxController $ctrl,
    ): ?ResponseInterface {
        $htmxReq = $request->hasHeader('HX-Request') ? $request : $request->withHeader('HX-Request', 'true');
        $method = strtoupper($htmxReq->getMethod());
        $m = [];

        return match (true) {
            preg_match('#^/htmx/logistics/catalog/([a-zA-Z0-9_-]+)/(\d+)/warehouse-stock$#', $path, $m) === 1 =>
                $method === 'GET'
                    ? $this->runAuthenticated($htmxReq, fn(ServerRequestInterface $r): ResponseInterface =>
                        $ctrl->catalogWarehouseStock(
                            $r, $m[1], (int) $m[2], $this->contextFactory->createFromRequest($r)
                        ))
                    : $this->psr17Factory->createResponse(405)->withHeader('Allow', 'GET'),
            preg_match('#^/htmx/logistics/warehouses/(\d+)/stock-items$#', $path, $m) === 1 =>
                $method === 'GET'
                    ? $this->runAuthenticated($htmxReq, fn(ServerRequestInterface $r): ResponseInterface =>
                        $ctrl->warehouseStockItems(
                            $r, (int) $m[1], $this->contextFactory->createFromRequest($r)
                        ))
                    : $this->psr17Factory->createResponse(405)->withHeader('Allow', 'GET'),
            preg_match('#^/htmx/logistics/conversions/([a-zA-Z0-9_-]+)/(\d+)/([a-zA-Z0-9_-]+)$#', $path, $m) === 1 =>
                $method === 'POST'
                    ? $this->runCsrfAuthenticated($htmxReq, fn(ServerRequestInterface $r): ResponseInterface =>
                        $ctrl->convertToWarehouseDocument(
                            $r, $m[1], (int) $m[2], $this->contextFactory->createFromRequest($r), $m[3]
                        ))
                    : $this->psr17Factory->createResponse(405)->withHeader('Allow', 'POST'),
            preg_match('#^/htmx/logistics/conversions/([a-zA-Z0-9_-]+)/(\d+)$#', $path, $m) === 1 =>
                $method === 'POST'
                    ? $this->runCsrfAuthenticated($htmxReq, fn(ServerRequestInterface $r): ResponseInterface =>
                        $ctrl->convertToWarehouseDocument(
                            $r, $m[1], (int) $m[2], $this->contextFactory->createFromRequest($r)
                        ))
                    : $this->psr17Factory->createResponse(405)->withHeader('Allow', 'POST'),
            default => null,
        };
    }

    /** @param \Closure(ServerRequestInterface): ResponseInterface $callback */
    private function runAuthenticated(ServerRequestInterface $request, \Closure $callback): ResponseInterface
    {
        return $this->authMiddleware->process(
            $request,
            new class($callback) implements RequestHandlerInterface {
                /** @param \Closure(ServerRequestInterface): ResponseInterface $cb */
                public function __construct(private \Closure $cb)
                {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    return ($this->cb)($req);
                }
            }
        );
    }

    /** @param \Closure(ServerRequestInterface): ResponseInterface $callback */
    private function runCsrfAuthenticated(ServerRequestInterface $request, \Closure $callback): ResponseInterface
    {
        if ($this->csrfMiddleware === null) {
            return $this->psr17Factory->createResponse(403);
        }

        return $this->csrfMiddleware->process(
            $request,
            new class($this->authMiddleware, $callback) implements RequestHandlerInterface {
                /** @param \Closure(ServerRequestInterface): ResponseInterface $cb */
                public function __construct(
                    private AuthenticatedOnlyMiddleware $auth,
                    private \Closure $cb,
                ) {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    return $this->auth->process(
                        $req,
                        new class($this->cb) implements RequestHandlerInterface {
                            /** @param \Closure(ServerRequestInterface): ResponseInterface $fn */
                            public function __construct(private \Closure $fn)
                            {
                            }

                            public function handle(ServerRequestInterface $innerReq): ResponseInterface
                            {
                                return ($this->fn)($innerReq);
                            }
                        }
                    );
                }
            }
        );
    }
}
