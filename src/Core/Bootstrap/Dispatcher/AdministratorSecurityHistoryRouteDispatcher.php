<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Dispatcher\Handler\AuthProtectedRequestHandler;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\CsrfMiddleware;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Administrator\Application\Service\AdministratorSecurityHistoryService;
use App\Modules\Panel\Identity\Administrator\Infrastructure\Repository\SqlAdministratorRepository;
use App\Modules\Panel\Identity\Administrator\Infrastructure\Repository\SqlAdministratorSecurityHistoryRepository;
use App\Modules\Panel\Identity\Administrator\Presentation\Htmx\AdministratorSecurityHistoryHtmxController;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\IpGeolocationServiceInterface;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Route dispatcher for Administrator Security History HTMX endpoints.
 *
 * @package App\Core\Bootstrap\Dispatcher
 */
final readonly class AdministratorSecurityHistoryRouteDispatcher implements ModuleRouteDispatcherInterface
{
    private AdministratorSecurityHistoryHtmxController $controller;

    public function __construct(
        PDO $pdo,
        TwigEnvironment $twig,
        private Psr17Factory $psr17Factory,
        private AuthenticatedOnlyMiddleware $authMiddleware,
        private CsrfMiddleware $csrfMiddleware,
        ?IpGeolocationServiceInterface $ipGeoService = null,
        ?AdministratorSecurityHistoryHtmxController $controller = null,
        private ?PermissionContextFactory $contextFactory = null,
        ?PermissionGuard $permissionGuard = null,
    ) {
        $adminRepo = new SqlAdministratorRepository($pdo);
        $historyRepo = new SqlAdministratorSecurityHistoryRepository($pdo, $ipGeoService);
        $service = new AdministratorSecurityHistoryService($adminRepo, $historyRepo);
        $this->controller = $controller ?? new AdministratorSecurityHistoryHtmxController(
            $twig,
            $this->psr17Factory,
            $service,
            $permissionGuard
        );
    }

    /** {@inheritdoc} */
    public function canDispatch(string $path): bool
    {
        $tier = (new TierPrefixResolver())->resolveTier();

        return str_starts_with($path, '/htmx/administrators/')
            && \App\Core\Tier\Application\Policy\TierAccessPolicy::canManageSystemMetadata($tier);
    }

    /** {@inheritdoc} */
    public function dispatch(string $path, ServerRequestInterface $request): ResponseInterface
    {
        $tier = $this->resolveActiveTier($request);
        if (!\App\Core\Tier\Application\Policy\TierAccessPolicy::canManageSystemMetadata($tier)) {
            return $this->psr17Factory->createResponse(403);
        }

        $self = $this;
        $innerHandler = new class(
            $this->controller,
            $path,
            $this->psr17Factory,
            $self
        ) implements RequestHandlerInterface {
            public function __construct(
                private AdministratorSecurityHistoryHtmxController $ctrl,
                private string $path,
                private Psr17Factory $psr17,
                private AdministratorSecurityHistoryRouteDispatcher $dispatcher
            ) {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                if (!preg_match('#^/htmx/administrators/(\d+)/([a-z-]+)$#', $this->path, $m)) {
                    return $this->psr17->createResponse(404);
                }

                $enriched = $this->dispatcher->enrichContext($req);
                $id = (int) $m[1];
                return match ($m[2]) {
                    'auth-history'     => $this->ctrl->authHistoryPartial($enriched, $id),
                    'password-changes' => $this->ctrl->passwordChangesPartial($enriched, $id),
                    'password-resets'  => $this->ctrl->passwordResetsPartial($enriched, $id),
                    'login-map'        => $this->ctrl->loginMapPartial($id, $enriched),
                    default            => $this->psr17->createResponse(404),
                };
            }
        };

        $authProtectedHandler = new AuthProtectedRequestHandler($this->authMiddleware, $innerHandler);

        return $this->csrfMiddleware->process($request, $authProtectedHandler);
    }

    public function enrichContext(ServerRequestInterface $request): ServerRequestInterface
    {
        if ($this->contextFactory === null) {
            return $request;
        }
        $existing = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE);
        if ($existing instanceof PermissionContext && $existing->isAuthenticated()) {
            return $request;
        }

        return $request->withAttribute(
            PermissionContextMiddleware::REQUEST_ATTRIBUTE,
            $this->contextFactory->createFromRequest($request)
        );
    }

    private function resolveActiveTier(ServerRequestInterface $request): AppTier
    {
        return ActiveTierRequestResolver::resolve($request);
    }
}
