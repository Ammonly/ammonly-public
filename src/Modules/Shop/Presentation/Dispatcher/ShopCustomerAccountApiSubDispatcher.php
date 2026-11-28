<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Customer\Presentation\Api\ShopCustomerAccountApiController;
use App\Modules\Shop\Customer\Presentation\Api\ShopCustomerTicketsApiController;
use App\Modules\Shop\Customer\Presentation\Api\ShopOrderPdfApiController;
use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Sub-dispatcher routing authenticated `/api/v1/shop/account/*` profile, order, PDF, and ticket endpoints.
 *
 * @package App\Modules\Shop\Presentation\Dispatcher
 */
final readonly class ShopCustomerAccountApiSubDispatcher
{
    /**
     * @param Closure(ServerRequestInterface, Closure): ResponseInterface              $withCsrf
     * @param Closure(ServerRequestInterface, string, int, Closure): ResponseInterface $withRateLimit
     */
    public function __construct(
        private ?ShopCustomerAccountApiController $accountApi,
        private ?ShopOrderPdfApiController $orderPdfApi,
        private ?ShopCustomerTicketsApiController $ticketsApi,
        private Closure $withCsrf,
        private Closure $withRateLimit
    ) {
    }

    public function dispatch(string $path, string $method, ServerRequestInterface $request): ?ResponseInterface
    {
        if (!str_starts_with($path, '/api/v1/shop/account/')) {
            return null;
        }
        $response = $this->dispatchTickets($path, $method, $request);
        if (
            $response === null
            && $method === 'GET'
            && preg_match('#^/api/v1/shop/account/orders/(\d+)(/pdf)?$#', $path, $m) === 1
        ) {
            $orderId = (int) $m[1];
            $response = isset($m[2])
                ? $this->orderPdfApi?->downloadPdf($request, $orderId)
                : $this->accountApi?->getOrderDetail($request, $orderId);
        }
        if ($response === null && $this->accountApi !== null) {
            $ctrl = $this->accountApi;
            $response = match ($path) {
                '/api/v1/shop/account/profile' => match ($method) {
                    'GET' => $ctrl->getProfile($request),
                    'PUT' => ($this->withCsrf)($request, static fn(ServerRequestInterface $r): ResponseInterface =>
                        $ctrl->updateProfile($r)),
                    default => null,
                },
                '/api/v1/shop/account/orders' => $method === 'GET' ? $ctrl->getOrders($request) : null,
                default => null,
            };
        }

        return $response;
    }

    private function dispatchTickets(string $path, string $method, ServerRequestInterface $request): ?ResponseInterface
    {
        $ctrl = $this->ticketsApi;
        if ($ctrl === null || !str_starts_with($path, '/api/v1/shop/account/tickets')) {
            return null;
        }
        $response = null;
        if ($path === '/api/v1/shop/account/tickets') {
            $response = match ($method) {
                'GET'  => $ctrl->list($request),
                'POST' => ($this->withCsrf)($request, fn(ServerRequestInterface $req): ResponseInterface =>
                    ($this->withRateLimit)($req, 'shop_api_ticket_create', 15, $ctrl->create(...))),
                default => null,
            };
        } elseif ($method === 'GET' && preg_match('#^/api/v1/shop/account/tickets/(\d+)$#', $path, $m) === 1) {
            $response = $ctrl->detail($request, (int) $m[1]);
        } elseif (
            $method === 'POST'
            && preg_match('#^/api/v1/shop/account/tickets/(\d+)/comments$#', $path, $m) === 1
        ) {
            $tid = (int) $m[1];
            $response = ($this->withCsrf)($request, fn(ServerRequestInterface $req): ResponseInterface =>
                ($this->withRateLimit)(
                    $req,
                    'shop_api_ticket_comment',
                    30,
                    static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->addComment($r, $tid)
                ));
        }

        return $response;
    }
}
