<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\AnalyticalReports\Application\Service\AnalyticalReportDiscoveryService;
use App\Core\AnalyticalReports\Application\Service\AnalyticalReportEngine;
use App\Core\AnalyticalReports\Application\Service\AnalyticalReportExportService;
use App\Core\AnalyticalReports\Presentation\Web\AnalyticalReportsWebController;
use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Route dispatcher serving Web & HTMX Analytical Reports endpoints (`/reports`,
 * `/reports/{key}`, `/htmx/reports/{key}/preview`, and `/reports/{key}/export`).
 *
 * @package App\Core\Bootstrap\Dispatcher
 */
final readonly class AnalyticalReportsRouteDispatcher implements TierRestrictedRouteDispatcherInterface
{
    public function __construct(
        private ?AnalyticalReportsWebController $controller,
        private PermissionContextFactory $contextFactory,
        private AuthenticatedOnlyMiddleware $authMiddleware,
        private Psr17Factory $psr17Factory,
    ) {
    }

    /**
     * Assembles an `AnalyticalReportsRouteDispatcher` from the active `BootstrapRouteDispatcher`.
     */
    public static function fromRouteDispatcher(BootstrapRouteDispatcher $d): self
    {
        $pdo = $d->resolvePdo();
        if ($pdo === null) {
            return new self(null, $d->contextFactory, $d->authMiddleware, $d->psr17Factory);
        }

        $tierName = (string) ($d->appProfile ?? '');
        $prefix = (new TierPrefixResolver(pdo: $pdo))->resolvePrefix($tierName !== '' ? $tierName : null);
        $projectRoot = dirname(__DIR__, 4);
        $registry = AnalyticalReportDiscoveryService::discover($projectRoot, $tierName, $prefix);
        $engine = new AnalyticalReportEngine(
            pdo: $pdo,
            registry: $registry,
            guard: $d->resolvePermissionGuard(),
            metadataRepository: $d->metadataRepo,
            tablePrefix: $prefix,
            tierName: $tierName,
        );
        $exportService = new AnalyticalReportExportService($engine);
        $controller = new AnalyticalReportsWebController(
            $engine,
            $exportService,
            $d->psr17Factory,
            $d->twig,
            $tierName
        );

        return new self($controller, $d->contextFactory, $d->authMiddleware, $d->psr17Factory);
    }

    public function canDispatch(string $path): bool
    {
        if (defined('AMMONLY_APP_PROFILE')) {
            $tier = \App\Core\Tier\Domain\Model\AppTier::tryFromProfile((string) constant('AMMONLY_APP_PROFILE'));
            if ($tier !== null && $tier->hasCapability('cms')) {
                return false;
            }
        }

        return $path === '/reports'
            || str_starts_with($path, '/reports/')
            || str_starts_with($path, '/htmx/reports/');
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

        $ctrl = $this->controller;
        $ctxFactory = $this->contextFactory;
        $psr17 = $this->psr17Factory;

        return $this->authMiddleware->process(
            $request,
            new class($ctrl, $path, $ctxFactory, $psr17) implements RequestHandlerInterface {
                public function __construct(
                    private AnalyticalReportsWebController $ctrl,
                    private string $path,
                    private PermissionContextFactory $ctxFactory,
                    private Psr17Factory $psr17,
                ) {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    $ctx = $this->ctxFactory->createFromRequest($req);
                    $m = [];

                    return match (true) {
                        $this->path === '/reports' => $this->ctrl->actionIndex($req, $ctx),
                        preg_match('#^/reports/([a-zA-Z0-9_-]+)/export$#', $this->path, $m) === 1
                            => $this->ctrl->actionExport($req, $m[1], $ctx),
                        preg_match('#^/(?:htmx/)?reports/([a-zA-Z0-9_-]+)(?:/preview)?$#', $this->path, $m) === 1
                            => $this->ctrl->actionPreview($req, $m[1], $ctx),
                        default => $this->psr17->createResponse(404),
                    };
                }
            },
        );
    }
}
