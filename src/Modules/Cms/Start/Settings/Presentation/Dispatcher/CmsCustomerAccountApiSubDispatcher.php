<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Customer\Presentation\Api\CmsCustomerAccountApiController;
use App\Modules\Cms\Ecommerce\Customer\Presentation\Api\CmsCustomerTicketsApiController;
use App\Modules\Cms\Ecommerce\Customer\Presentation\Api\CmsOrderPdfApiController;
use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Sub-dispatcher routing authenticated `/api/v1/cms/account/*` profile, order, PDF, and ticket endpoints.
 *
 * @package App\Modules\Cms\Start\Settings\Presentation\Dispatcher
 */
final readonly class CmsCustomerAccountApiSubDispatcher
{
    /**
     * @param Closure(ServerRequestInterface, Closure): ResponseInterface              $withCsrf
     * @param Closure(ServerRequestInterface, string, int, Closure): ResponseInterface $withRateLimit
     */
    public function __construct(
        private ?CmsCustomerAccountApiController $accountApi,
        private ?CmsOrderPdfApiController $orderPdfApi,
        private ?CmsCustomerTicketsApiController $ticketsApi,
        private Closure $withCsrf,
        private Closure $withRateLimit
    ) {
    }

    public function dispatch(string $path, string $method, ServerRequestInterface $request): ?ResponseInterface
    {
        if (!str_starts_with($path, '/api/v1/cms/account/')) {
            return null;
        }
        $response = $this->dispatchTickets($path, $method, $request);
        if (
            $response === null
            && $method === 'GET'
            && preg_match('#^/api/v1/cms/account/orders/(\d+)(/pdf)?$#', $path, $m) === 1
        ) {
            $orderId = (int) $m[1];
            $response = isset($m[2])
                ? $this->orderPdfApi?->downloadPdf($request, $orderId)
                : $this->accountApi?->getOrderDetail($request, $orderId);
        }
        if ($response === null && $this->accountApi !== null) {
            $ctrl = $this->accountApi;
            $response = match ($path) {
                '/api/v1/cms/account/profile' => match ($method) {
                    'GET' => $ctrl->getProfile($request),
                    'PUT' => ($this->withCsrf)($request, static fn(ServerRequestInterface $r): ResponseInterface =>
                        $ctrl->updateProfile($r)),
                    default => null,
                },
                '/api/v1/cms/account/orders' => $method === 'GET' ? $ctrl->getOrders($request) : null,
                default => null,
            };
        }

        return $response;
    }

    private function dispatchTickets(string $path, string $method, ServerRequestInterface $request): ?ResponseInterface
    {
        $ctrl = $this->ticketsApi;
        if ($ctrl === null || !str_starts_with($path, '/api/v1/cms/account/tickets')) {
            return null;
        }
        $response = null;
        if ($path === '/api/v1/cms/account/tickets') {
            $response = match ($method) {
                'GET'  => $ctrl->list($request),
                'POST' => ($this->withCsrf)($request, fn(ServerRequestInterface $req): ResponseInterface =>
                    ($this->withRateLimit)($req, 'shop_api_ticket_create', 15, $ctrl->create(...))),
                default => null,
            };
        } elseif ($method === 'GET' && preg_match('#^/api/v1/cms/account/tickets/(\d+)$#', $path, $m) === 1) {
            $response = $ctrl->detail($request, (int) $m[1]);
        } elseif (
            $method === 'POST'
            && preg_match('#^/api/v1/cms/account/tickets/(\d+)/comments$#', $path, $m) === 1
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
