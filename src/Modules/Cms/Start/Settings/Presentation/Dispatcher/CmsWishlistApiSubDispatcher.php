<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Wishlist\Presentation\Api\CmsWishlistApiController;
use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Sub-dispatcher routing authenticated `/api/v1/cms/account/wishlist*` REST endpoints.
 *
 * Enforces CSRF protection and per-scope rate limiting on every state-changing operation.
 *
 * @package App\Modules\Cms\Start\Settings\Presentation\Dispatcher
 */
final readonly class CmsWishlistApiSubDispatcher
{
    /**
     * @param Closure(ServerRequestInterface, Closure): ResponseInterface              $withCsrf
     * @param Closure(ServerRequestInterface, string, int, Closure): ResponseInterface $withRateLimit
     */
    public function __construct(
        private ?CmsWishlistApiController $wishlistApi,
        private Closure $withCsrf,
        private Closure $withRateLimit,
    ) {
    }

    public function dispatch(string $path, string $method, ServerRequestInterface $request): ?ResponseInterface
    {
        $ctrl = $this->wishlistApi;
        if ($ctrl === null || !str_starts_with($path, '/api/v1/cms/account/wishlist')) {
            return null;
        }

        $response = null;
        if ($path === '/api/v1/cms/account/wishlist') {
            $response = match ($method) {
                'GET'  => $ctrl->list($request),
                'POST' => ($this->withCsrf)($request, fn(ServerRequestInterface $req): ResponseInterface =>
                    ($this->withRateLimit)($req, 'shop_api_wishlist_toggle', 60, $ctrl->toggle(...))),
                default => null,
            };
        } elseif ($path === '/api/v1/cms/account/wishlist/merge' && $method === 'POST') {
            $response = ($this->withCsrf)($request, fn(ServerRequestInterface $req): ResponseInterface =>
                ($this->withRateLimit)($req, 'shop_api_wishlist_merge', 20, $ctrl->merge(...)));
        } elseif ($method === 'DELETE' && preg_match('#^/api/v1/cms/account/wishlist/(\d+)$#', $path, $m) === 1) {
            $productId = (int) $m[1];
            $response = ($this->withCsrf)($request, fn(ServerRequestInterface $req): ResponseInterface =>
                ($this->withRateLimit)(
                    $req,
                    'shop_api_wishlist_remove',
                    60,
                    static fn(ServerRequestInterface $r): ResponseInterface => $ctrl->remove($r, $productId)
                ));
        }

        return $response;
    }
}
