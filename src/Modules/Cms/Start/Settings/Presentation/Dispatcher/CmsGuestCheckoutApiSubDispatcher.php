<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Checkout\Presentation\Api\CmsGuestCheckoutApiController;
use Closure;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};

/**
 * Sub-dispatcher for dedicated Guest-Plane Storefront API endpoints (`/api/v1/cms/guest/*`).
 *
 * @package App\Modules\Cms\Start\Settings\Presentation\Dispatcher
 */
final readonly class CmsGuestCheckoutApiSubDispatcher
{
    /**
     * @param Closure(ServerRequestInterface, Closure): ResponseInterface              $csrfWrapper
     * @param Closure(ServerRequestInterface, string, int, Closure): ResponseInterface $rateLimitWrapper
     */
    public function __construct(
        private ?CmsGuestCheckoutApiController $controller,
        private Closure $csrfWrapper,
        private Closure $rateLimitWrapper
    ) {
    }

    public function dispatch(string $path, string $method, ServerRequestInterface $request): ?ResponseInterface
    {
        $ctrl = $this->controller;
        if ($ctrl === null) {
            return null;
        }
        if ($method === 'GET') {
            return $this->dispatchGuestGet($ctrl, $path, $request);
        }

        return $method === 'POST' ? $this->dispatchGuestPost($ctrl, $path, $request) : null;
    }

    private function dispatchGuestGet(
        CmsGuestCheckoutApiController $ctrl, string $path, ServerRequestInterface $request
    ): ?ResponseInterface {
        if ($path === '/api/v1/cms/guest/cart/items') {
            return $ctrl->getGuestCartItems($request);
        }

        return preg_match('#^/api/v1/cms/guest/orders/([^/]+)$#', $path, $m) === 1
            ? ($this->rateLimitWrapper)(
                $request,
                'shop_guest_order_track',
                20,
                static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->trackGuestOrder($r, $m[1])
            )
            : null;
    }

    private function dispatchGuestPost(
        CmsGuestCheckoutApiController $ctrl, string $path, ServerRequestInterface $request
    ): ?ResponseInterface {
        return match ($path) {
            '/api/v1/cms/guest/cart/items' => ($this->csrfWrapper)(
                $request,
                fn(ServerRequestInterface $req): ResponseInterface =>
                    ($this->rateLimitWrapper)($req, 'shop_guest_cart_add', 60, $ctrl->addGuestCartItem(...))
            ),
            '/api/v1/cms/guest/cart/checkout' => ($this->csrfWrapper)(
                $request,
                fn(ServerRequestInterface $req): ResponseInterface =>
                    ($this->rateLimitWrapper)($req, 'shop_guest_checkout', 15, $ctrl->guestCheckout(...))
            ),
            default => null,
        };
    }
}
