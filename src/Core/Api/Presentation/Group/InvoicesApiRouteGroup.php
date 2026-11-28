<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\User\Invoices\Presentation\Api\InvoicesApiController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Dispatches versioned `/api/v1/orders/{id}/generate-invoice` and `/api/v1/invoices/*` endpoints with CBAC.
 */
final readonly class InvoicesApiRouteGroup
{
    private const string ROUTE_ORDER_GEN = '/api/v1/orders/{id}/generate-invoice';
    private const string ROUTE_INV_STATUS = '/api/v1/invoices/{id}/status';
    private const string ROUTE_INV_CORR = '/api/v1/invoices/{id}/corrections';
    private const string ROUTE_INV_VIS = '/api/v1/invoices/{id}/visualization';
    private const string ROUTE_INV_KSEF = '/api/v1/invoices/{id}/ksef-submit';

    private ResponseFactoryInterface $factory;

    public function __construct(
        private ?InvoicesApiController $invoicesApi = null,
        private ?PermissionGuard $permissionGuard = null,
        ?ResponseFactoryInterface $responseFactory = null,
    ) {
        $this->factory = $responseFactory ?? new Psr17Factory();
    }

    public function route(
        string $path,
        ServerRequestInterface $req,
        ?PermissionContext $ctx = null,
    ): ?ResponseInterface {
        $handledPrefix = str_starts_with($path, '/api/v1/invoices/') || str_starts_with($path, '/api/v1/orders/');
        if ($this->invoicesApi === null || !$handledPrefix) {
            return null;
        }
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonForbidden('Authentication context required.');
        }

        return $this->dispatchEndpoint($path, $req->withAttribute('permission_context', $ctx), $ctx);
    }

    private function dispatchEndpoint(
        string $path,
        ServerRequestInterface $reqWithCtx,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        $method = $reqWithCtx->getMethod();

        if ($method === 'POST' && preg_match('#^/api/v1/orders/(\d+)/generate-invoice$#', $path, $m) === 1) {
            $canGenerate = $this->permissionGuard !== null
                && ($this->permissionGuard->canAction($ctx, 'generate_invoice_from_order', 'orders')
                    || $this->permissionGuard->canAction($ctx, 'create', 'invoices'));

            return $canGenerate && $this->invoicesApi !== null
                ? $this->invoicesApi->generateFromOrder($reqWithCtx->withAttribute('id', (int) $m[1]))
                : $this->jsonForbidden('Insufficient permissions to generate invoice from order.');
        }

        if ($this->invoicesApi === null) {
            return null;
        }

        return match (true) {
            $method === 'POST' && preg_match('#^/api/v1/invoices/(\d+)/status$#', $path, $m) === 1
                => $this->invoicesApi->transitionStatus($reqWithCtx->withAttribute('id', (int) $m[1])),
            $method === 'POST' && preg_match('#^/api/v1/invoices/(\d+)/corrections$#', $path, $m) === 1
                => $this->invoicesApi->createCorrection($reqWithCtx->withAttribute('id', (int) $m[1])),
            $method === 'GET' && preg_match('#^/api/v1/invoices/(\d+)/visualization$#', $path, $m) === 1
                => $this->invoicesApi->visualize($reqWithCtx->withAttribute('id', (int) $m[1])),
            $method === 'POST' && preg_match('#^/api/v1/invoices/(\d+)/ksef-submit$#', $path, $m) === 1
                => $this->invoicesApi->submitToKsef($reqWithCtx->withAttribute('id', (int) $m[1])),
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    public static function documentedRoutes(): array
    {
        return [
            self::ROUTE_ORDER_GEN,
            self::ROUTE_INV_STATUS,
            self::ROUTE_INV_CORR,
            self::ROUTE_INV_VIS,
            self::ROUTE_INV_KSEF,
        ];
    }

    private function jsonForbidden(string $error): ResponseInterface
    {
        $res = $this->factory->createResponse(403)->withHeader('Content-Type', 'application/json; charset=UTF-8');
        $res->getBody()->write((string) json_encode(['success' => false, 'error' => $error], JSON_THROW_ON_ERROR));

        return $res;
    }
}
