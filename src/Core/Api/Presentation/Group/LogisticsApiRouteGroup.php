<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Logistics\Warehouses\Presentation\Api\LogisticsApiController;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Dispatches versioned `/api/v1/logistics/*` endpoints to `LogisticsApiController`.
 */
final readonly class LogisticsApiRouteGroup
{
    private ResponseFactoryInterface $factory;

    public function __construct(
        private ?LogisticsApiController $logisticsApi = null,
        ?ResponseFactoryInterface $responseFactory = null,
    ) {
        $this->factory = $responseFactory ?? new Psr17Factory();
    }

    public function route(
        string $path,
        ServerRequestInterface $req,
        ?PermissionContext $ctx = null,
    ): ?ResponseInterface {
        if ($this->logisticsApi === null || !str_starts_with($path, '/api/v1/logistics/')) {
            return null;
        }
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return (new ApiJsonResponder($this->factory))
                ->error('Authentication context required.', 401, null, 'UNAUTHORIZED', $req);
        }

        $method = strtoupper($req->getMethod());
        $m = [];

        return match (true) {
            $path === '/api/v1/logistics/purchase-orders/reorder-preview' =>
                $method === 'GET'
                    ? $this->logisticsApi->reorderPreview($req, $ctx)
                    : $this->methodNotAllowed('GET'),
            $path === '/api/v1/logistics/purchase-orders/from-catalog' =>
                $method === 'POST'
                    ? $this->logisticsApi->createPurchaseOrderFromCatalog($req, $ctx)
                    : $this->methodNotAllowed('POST'),
            preg_match('#^/api/v1/logistics/catalog/([a-zA-Z0-9_-]+)/(\d+)/warehouse-stock$#', $path, $m) === 1 =>
                $method === 'GET'
                    ? $this->logisticsApi->catalogWarehouseStock($req, $m[1], (int) $m[2], $ctx)
                    : $this->methodNotAllowed('GET'),
            preg_match('#^/api/v1/logistics/warehouses/(\d+)/stock-items$#', $path, $m) === 1 =>
                $method === 'GET'
                    ? $this->logisticsApi->warehouseStockItems($req, (int) $m[1], $ctx)
                    : $this->methodNotAllowed('GET'),
            preg_match('#^/api/v1/logistics/conversions/([a-zA-Z0-9_-]+)/(\d+)/([a-zA-Z0-9_-]+)$#', $path, $m) === 1 =>
                $method === 'POST'
                    ? $this->logisticsApi->convertToWarehouseDocument($req, $m[1], (int) $m[2], $ctx, $m[3])
                    : $this->methodNotAllowed('POST'),
            preg_match('#^/api/v1/logistics/conversions/([a-zA-Z0-9_-]+)/(\d+)$#', $path, $m) === 1 =>
                $method === 'POST'
                    ? $this->logisticsApi->convertToWarehouseDocument($req, $m[1], (int) $m[2], $ctx)
                    : $this->methodNotAllowed('POST'),
            default => null,
        };
    }

    private function methodNotAllowed(string $allow): ResponseInterface
    {
        return (new ApiJsonResponder($this->factory))
            ->error('Method not allowed.', 405, null, 'METHOD_NOT_ALLOWED')
            ->withHeader('Allow', $allow);
    }
}
