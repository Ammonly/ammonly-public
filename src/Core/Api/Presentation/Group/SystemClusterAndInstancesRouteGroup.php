<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Template\Presentation\Api\ViewTemplateCloneApiController;
use App\Core\Template\Presentation\Api\ViewTemplateImportApiController;
use App\Core\Tier\Application\Service\TierTopologyService;
use App\Core\Tier\Presentation\Api\ClusterNodeHandshakeApiController;
use App\Core\Tier\Presentation\Api\ServerInstancesApiController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Routes Cluster Node Handshake, Server Instances pairing/diagnostics, and View Template Import endpoints.
 *
 * @package App\Core\Api\Presentation\Group
 */
final readonly class SystemClusterAndInstancesRouteGroup
{
    private const string PATH_TEMPLATE_IMPORT = '/api/v1/system/view-templates/import';
    private const string PATH_TEMPLATE_CLONE = '/api/v1/system/view-templates/clone';

    private ResponseFactoryInterface $factory;
    private ?ViewTemplateCloneApiController $viewTemplateCloneApi;

    public function __construct(
        private ?ServerInstancesApiController $serverInstancesApi = null,
        private ?ClusterNodeHandshakeApiController $clusterNodeApi = null,
        private ?ViewTemplateImportApiController $viewTemplateImportApi = null,
        ?ResponseFactoryInterface $factory = null,
        private ?PermissionGuard $permissionGuard = null,
        ?ViewTemplateCloneApiController $viewTemplateCloneApi = null,
    ) {
        $this->factory = $factory ?? new Psr17Factory();
        $this->viewTemplateCloneApi = $viewTemplateCloneApi ?? $viewTemplateImportApi?->createCloneController();
    }

    public function route(string $path, ServerRequestInterface $req, PermissionContext $ctx): ?ResponseInterface
    {
        return $this->routeTemplateEndpoints($path, $req, $ctx)
            ?? $this->routeClusterAndInstancesEndpoints($path, $req, $ctx);
    }

    private function routeTemplateEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if ($path === self::PATH_TEMPLATE_IMPORT && $this->viewTemplateImportApi !== null) {
            return $req->getMethod() === 'POST'
                ? $this->viewTemplateImportApi->import($req, $ctx)
                : $this->factory->createResponse(405);
        }
        if ($path === self::PATH_TEMPLATE_CLONE && $this->viewTemplateCloneApi !== null) {
            return $req->getMethod() === 'POST'
                ? $this->viewTemplateCloneApi->cloneStorefrontTheme($req, $ctx)
                : $this->factory->createResponse(405);
        }

        return null;
    }

    private function routeClusterAndInstancesEndpoints(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        $method = strtoupper($req->getMethod());
        $clusterResponse = $this->dispatchClusterNodeEndpoint($path, $method, $req);
        if ($clusterResponse !== null) {
            return $clusterResponse;
        }

        if (!str_starts_with($path, '/api/v1/server/instances')) {
            return null;
        }

        $api = $this->serverInstancesApi ?? new ServerInstancesApiController(
            $this->factory,
            new TierTopologyService(),
            null,
            null,
            $this->permissionGuard
        );

        return match (true) {
            $path === '/api/v1/server/instances' && $method === 'GET' => $api->list($req, $ctx),
            $path === '/api/v1/server/instances/preview-token' && $method === 'POST' => $api->previewToken($req, $ctx),
            $path === '/api/v1/server/instances/pair' && $method === 'POST' => $api->pair($req, $ctx),
            (bool) preg_match('#^/api/v1/server/instances/(\d+)/ping$#', $path, $m) && $method === 'POST'
                => $api->ping($req, (int) $m[1], $ctx),
            (bool) preg_match('#^/api/v1/server/instances/(\d+)/pair$#', $path, $m) && $method === 'DELETE'
                => $api->unpair($req, (int) $m[1], $ctx),
            (bool) preg_match('#^/api/v1/server/instances/(\d+)/indexing$#', $path, $m)
                && in_array($method, ['PATCH', 'POST'], true)
                => $api->updateIndexing($req, (int) $m[1], $ctx),
            default => null,
        };
    }

    private function dispatchClusterNodeEndpoint(
        string $path,
        string $method,
        ServerRequestInterface $req,
    ): ?ResponseInterface {
        if (!str_starts_with($path, '/api/v1/cluster/')) {
            return null;
        }
        $clusterApi = $this->clusterNodeApi ?? new ClusterNodeHandshakeApiController($this->factory);

        return match ([$path, $method]) {
            ['/api/v1/cluster/health', 'GET']      => $clusterApi->health($req),
            ['/api/v1/cluster/unpair', 'POST']     => $clusterApi->unpair($req),
            ['/api/v1/cluster/indexing', 'POST']   => $clusterApi->updateIndexing($req),
            ['/api/v1/cluster/offline', 'POST']    => $clusterApi->updateOfflineMode($req),
            ['/api/v1/cluster/view-templates/clone', 'POST'] =>
                $this->viewTemplateCloneApi?->cloneFromClusterControlPlane(
                    $req,
                    $clusterApi->isAuthorizedPanelControlCall($req)
                ),
            ['/api/v1/cluster/view-templates/import', 'POST'] =>
                $this->viewTemplateImportApi?->importFromClusterControlPlane(
                    $req,
                    $clusterApi->isAuthorizedPanelControlCall($req)
                ),
            ['/api/v1/system/cache/purge', 'POST'] => $clusterApi->purgeCache($req),
            default                                => null,
        };
    }
}
