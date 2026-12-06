<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Bootstrap\Dispatcher\Handler\AuthProtectedRequestHandler;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\RecordView\Application\Service\Record360ZoneService;
use App\Core\RecordView\Presentation\Htmx\Record360ZoneHtmxController;
use App\Core\Security\Middleware\CsrfMiddleware;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\User\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Route dispatcher serving lazy Record 360° HTMX zones (`/htmx/record-360/{module}/{id}/{zone}`).
 */
final readonly class Record360HtmxRouteDispatcher implements TierRestrictedRouteDispatcherInterface
{
    public const string ROUTE_PREFIX_PATTERN = '#^(?:/(?:panel|helpdesk|crm))?/htmx/record-360/#';
    public const string ROUTE_MATCH_PATTERN =
        '#^(?:/(?:panel|helpdesk|crm))?/htmx/record-360/([a-zA-Z0-9_-]+)/(\d+)/([a-z-]+)$#';

    public function __construct(
        private ?Record360ZoneHtmxController $controller,
        private PermissionContextFactory $contextFactory,
        private AuthenticatedOnlyMiddleware $authMiddleware,
        private CsrfMiddleware $csrfMiddleware,
        private Psr17Factory $psr17Factory,
    ) {
    }

    public static function fromRouteDispatcher(BootstrapRouteDispatcher $d): self
    {
        $pdo = $d->resolvePdo();
        $guard = $d->resolvePermissionGuard();
        if ($pdo === null || $guard === null || $d->twig === null) {
            return new self(null, $d->contextFactory, $d->authMiddleware, $d->csrfMiddleware, $d->psr17Factory);
        }

        $tierName = (string) ($d->appProfile ?? '');
        $prefix = (new TierPrefixResolver(pdo: $pdo))->resolvePrefix($tierName !== '' ? $tierName : null);
        $zoneService = new Record360ZoneService($pdo, $guard, $prefix);
        $controller = new Record360ZoneHtmxController($d->twig, $d->psr17Factory, $zoneService);

        return new self($controller, $d->contextFactory, $d->authMiddleware, $d->csrfMiddleware, $d->psr17Factory);
    }

    public function canDispatch(string $path): bool
    {
        if (defined('AMMONLY_APP_PROFILE')) {
            $tier = AppTier::tryFromProfile((string) constant('AMMONLY_APP_PROFILE'));
            if ($tier !== null && $tier->isStorefront()) {
                return false;
            }
        }

        return preg_match(self::ROUTE_PREFIX_PATTERN, $path) === 1;
    }

    public function resolveTierRequirement(string $path): ?TierRouteRequirement
    {
        return $this->canDispatch($path) ? TierRouteRequirement::nonStorefront() : null;
    }

    public function dispatch(string $path, ServerRequestInterface $request): ResponseInterface
    {
        if ($this->controller === null) {
            return $this->psr17Factory->createResponse(404);
        }

        $htmxRequest = $request->hasHeader('HX-Request') ? $request : $request->withHeader('HX-Request', 'true');
        $innerHandler = new class(
            $this->controller,
            $path,
            $this->contextFactory,
            $this->psr17Factory,
        ) implements RequestHandlerInterface {
            public function __construct(
                private Record360ZoneHtmxController $ctrl,
                private string $path,
                private PermissionContextFactory $ctxFactory,
                private Psr17Factory $psr17,
            ) {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                if (strtoupper($req->getMethod()) !== 'GET') {
                    return $this->psr17->createResponse(405)->withHeader('Allow', 'GET');
                }
                if (preg_match(Record360HtmxRouteDispatcher::ROUTE_MATCH_PATTERN, $this->path, $m) !== 1) {
                    return $this->psr17->createResponse(404);
                }

                $ctx = $this->ctxFactory->createFromRequest($req);
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }

                return $this->ctrl->actionZone($req, $m[1], (int) $m[2], $m[3], $ctx);
            }
        };

        $authProtected = new AuthProtectedRequestHandler($this->authMiddleware, $innerHandler);

        return $this->csrfMiddleware->process($htmxRequest, $authProtected);
    }
}
