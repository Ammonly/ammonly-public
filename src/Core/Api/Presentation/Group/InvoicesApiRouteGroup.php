<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Presentation\Group;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Accounting\CostInvoices\Presentation\Api\CostInvoiceImportApiController;
use App\Modules\Workspace\Accounting\Invoices\Presentation\Api\AccountingKsefApiController;
use App\Modules\Workspace\Accounting\Invoices\Presentation\Api\InvoicesApiController;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Dispatches versioned `/api/v1/orders/{id}/generate-invoice`, `/api/v1/invoices/*`,
 * `/api/v1/proforma-invoices/*`, `/api/v1/cost-invoices/*`, `/api/v1/invoice-payments/*`,
 * and `/api/v1/ksef/*` endpoints with positive CBAC guards.
 */
final readonly class InvoicesApiRouteGroup
{
    private const string ROUTE_ORDER_GEN = '/api/v1/orders/{id}/generate-invoice';
    private const string ROUTE_INV_STATUS = '/api/v1/invoices/{id}/status';
    private const string ROUTE_INV_CORR = '/api/v1/invoices/{id}/corrections';
    private const string ROUTE_INV_VIS = '/api/v1/invoices/{id}/visualization';
    private const string ROUTE_INV_KSEF = '/api/v1/invoices/{id}/ksef-submit';
    private const string ROUTE_PRO_CONVERT = '/api/v1/proforma-invoices/{id}/convert';
    private const string ROUTE_PRO_VIS = '/api/v1/proforma-invoices/{id}/visualization';
    private const string ROUTE_COST_VIS = '/api/v1/cost-invoices/{id}/visualization';
    private const string ROUTE_COST_IMPORT = '/api/v1/cost-invoices/import';
    private const string ROUTE_COST_SUPPLIER = '/api/v1/cost-invoices/{id}/create-supplier';
    private const string ROUTE_COST_ALLOC_LIST = '/api/v1/cost-invoices/{id}/allocatable-orders';
    private const string ROUTE_COST_ALLOC_SAVE = '/api/v1/cost-invoices/{id}/allocate-orders';
    private const string ROUTE_PAY_ALLOC = '/api/v1/invoice-payments/{id}/allocate';
    private const string ROUTE_PAY_DOCS = '/api/v1/invoice-payments/{id}/settleable-documents';
    private const string ROUTE_KSEF_READY = '/api/v1/ksef/readiness';
    private const string ROUTE_KSEF_SYNC = '/api/v1/ksef/sync';
    private const string ROUTE_KSEF_QR = '/api/v1/ksef/qr-verify';
    private const string ROUTE_PARTY_SNAP = '/api/v1/accounting/counterparty-snapshot';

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
        if ($this->invoicesApi === null || !$this->matchesHandledPrefix($path)) {
            return null;
        }
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonForbidden('Authentication context required.');
        }
        $scoped = $req->withAttribute('permission_context', $ctx);

        return $this->dispatchCoreInvoices($path, $scoped, $ctx)
            ?? $this->dispatchCostInvoiceImports($path, $scoped, $this->invoicesApi->costImport())
            ?? $this->dispatchAccountingSuite($path, $scoped, $this->invoicesApi->accounting());
    }

    private function dispatchCostInvoiceImports(
        string $path,
        ServerRequestInterface $req,
        ?CostInvoiceImportApiController $costImport,
    ): ?ResponseInterface {
        if ($costImport === null) {
            return null;
        }
        $method = strtoupper($req->getMethod());
        $m = [];

        return match (true) {
            $method === 'POST' && $path === self::ROUTE_COST_IMPORT => $costImport->importBatch($req),
            $method === 'POST' && preg_match('#^/api/v1/cost-invoices/(\d+)/create-supplier$#', $path, $m) === 1
                => $costImport->createSupplier($req->withAttribute('id', (int) $m[1])),
            $method === 'GET' && preg_match('#^/api/v1/cost-invoices/(\d+)/allocatable-orders$#', $path, $m) === 1
                => $costImport->listAllocatableOrders($req->withAttribute('id', (int) $m[1])),
            $method === 'POST' && preg_match('#^/api/v1/cost-invoices/(\d+)/allocate-orders$#', $path, $m) === 1
                => $costImport->allocateOrders($req->withAttribute('id', (int) $m[1])),
            default => null,
        };
    }

    private function matchesHandledPrefix(string $path): bool
    {
        return str_starts_with($path, '/api/v1/invoices/')
            || str_starts_with($path, '/api/v1/orders/')
            || str_starts_with($path, '/api/v1/proforma-invoices/')
            || str_starts_with($path, '/api/v1/cost-invoices/')
            || str_starts_with($path, '/api/v1/invoice-payments/')
            || str_starts_with($path, '/api/v1/accounting/')
            || str_starts_with($path, '/api/v1/ksef/');
    }

    private function dispatchCoreInvoices(
        string $path,
        ServerRequestInterface $req,
        PermissionContext $ctx,
    ): ?ResponseInterface {
        if ($this->invoicesApi === null) {
            return null;
        }
        $method = strtoupper($req->getMethod());
        $m = [];
        if ($method === 'POST' && preg_match('#^/api/v1/orders/(\d+)/generate-invoice$#', $path, $m) === 1) {
            return $this->canGenerateFromOrder($ctx)
                ? $this->invoicesApi->generateFromOrder($req->withAttribute('id', (int) $m[1]))
                : $this->jsonForbidden('Insufficient permissions to generate invoice from order.');
        }

        return match (true) {
            $method === 'POST' && preg_match('#^/api/v1/invoices/(\d+)/status$#', $path, $m) === 1
                => $this->invoicesApi->transitionStatus($req->withAttribute('id', (int) $m[1])),
            $method === 'POST' && preg_match('#^/api/v1/invoices/(\d+)/corrections$#', $path, $m) === 1
                => $this->invoicesApi->createCorrection($req->withAttribute('id', (int) $m[1])),
            $method === 'GET' && preg_match('#^/api/v1/invoices/(\d+)/visualization$#', $path, $m) === 1
                => $this->invoicesApi->visualize($req->withAttribute('id', (int) $m[1])),
            $method === 'POST' && preg_match('#^/api/v1/invoices/(\d+)/ksef-submit$#', $path, $m) === 1
                => $this->invoicesApi->submitToKsef($req->withAttribute('id', (int) $m[1])),
            default => null,
        };
    }

    private function dispatchAccountingSuite(
        string $path,
        ServerRequestInterface $req,
        ?AccountingKsefApiController $accounting,
    ): ?ResponseInterface {
        if ($accounting === null) {
            return null;
        }
        $method = strtoupper($req->getMethod());
        $m = [];

        return match (true) {
            $method === 'POST' && preg_match('#^/api/v1/proforma-invoices/(\d+)/convert$#', $path, $m) === 1
                => $accounting->convertProforma($req->withAttribute('id', (int) $m[1])),
            $method === 'GET' && preg_match('#^/api/v1/proforma-invoices/(\d+)/visualization$#', $path, $m) === 1
                => $accounting->visualizeProforma($req->withAttribute('id', (int) $m[1])),
            $method === 'GET' && preg_match('#^/api/v1/cost-invoices/(\d+)/visualization$#', $path, $m) === 1
                => $accounting->visualizeCostInvoice($req->withAttribute('id', (int) $m[1])),
            $method === 'POST' && preg_match('#^/api/v1/invoice-payments/(\d+)/allocate$#', $path, $m) === 1
                => $accounting->allocatePayment($req->withAttribute('id', (int) $m[1])),
            $method === 'GET' && preg_match('#^/api/v1/invoice-payments/(\d+)/settleable-documents$#', $path, $m) === 1
                => $accounting->listSettleableDocuments($req->withAttribute('id', (int) $m[1])),
            $method === 'GET' && $path === self::ROUTE_PARTY_SNAP => $accounting->resolveCounterpartySnapshot($req),
            $method === 'GET' && $path === self::ROUTE_KSEF_READY => $accounting->inspectReadiness($req),
            $method === 'POST' && $path === self::ROUTE_KSEF_SYNC => $accounting->syncKsef($req),
            $method === 'POST' && $path === self::ROUTE_KSEF_QR => $accounting->verifyQrCode($req),
            default => null,
        };
    }

    private function canGenerateFromOrder(PermissionContext $ctx): bool
    {
        return $this->permissionGuard !== null
            && ($this->permissionGuard->canAction($ctx, 'generate_invoice_from_order', 'orders')
                || $this->permissionGuard->canAction($ctx, 'create', 'invoices'));
    }

    /** @return list<string> */
    public static function documentedRoutes(): array
    {
        return [
            self::ROUTE_ORDER_GEN,
            self::ROUTE_INV_STATUS,
            self::ROUTE_INV_CORR,
            self::ROUTE_INV_VIS,
            self::ROUTE_INV_KSEF,
            self::ROUTE_PRO_CONVERT,
            self::ROUTE_PRO_VIS,
            self::ROUTE_COST_VIS,
            self::ROUTE_COST_IMPORT,
            self::ROUTE_COST_SUPPLIER,
            self::ROUTE_COST_ALLOC_LIST,
            self::ROUTE_COST_ALLOC_SAVE,
            self::ROUTE_PAY_ALLOC,
            self::ROUTE_PAY_DOCS,
            self::ROUTE_KSEF_READY,
            self::ROUTE_KSEF_SYNC,
            self::ROUTE_KSEF_QR,
            self::ROUTE_PARTY_SNAP,
        ];
    }

    private function jsonForbidden(string $error): ResponseInterface
    {
        return (new ApiJsonResponder($this->factory))->error($error, 403);
    }
}
