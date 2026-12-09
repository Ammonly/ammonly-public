<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\{Domain\Contract\ResettableCacheInterface, Domain\Support\BoundedLruMap};
use App\Modules\Shop\Catalog\Presentation\Api\{ShopCatalogApiController, ShopCatalogTranslationApiController};
use App\Modules\Shop\Chat\Presentation\Api\ShopProductChatApiController;
use App\Modules\Shop\Checkout\Presentation\Api\{ShopCartCheckoutApiController, ShopGuestCheckoutApiController};
use App\Modules\Shop\Customer\Presentation\Api\{
    ShopCustomerAccountApiController, ShopCustomerAuthApiController,
    ShopCustomerTicketsApiController, ShopOrderPdfApiController
};
use App\Modules\Shop\Newsletter\Presentation\Api\ShopNewsletterApiController;
use App\Modules\Shop\Pages\Presentation\Api\ShopPagesApiController;
use App\Modules\Shop\Tax\Presentation\Api\ShopTaxApiController;
use App\Modules\Shop\Wishlist\Presentation\Api\ShopWishlistApiController;
use Closure;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface};

/** Dispatches storefront REST API endpoints under `/api/v1/shop/*`. */
final class ShopApiRouteDispatcher implements ResettableCacheInterface
{
    private const int AUTH_RATE_LIMIT = 15;
    private const int CHAT_RATE_LIMIT = 30;
    private const int INQUIRY_START_RATE_LIMIT = 8;
    private const int RATE_WINDOW_SECONDS = 60;
    private const int MAX_RATE_BUCKETS = 1024;

    /** @var array<string, list<int>> */
    private static array $rateBuckets = [];
    private ?ShopNewsletterApiController $newsletterApiController = null;
    private ?ShopCustomerTicketsApiController $ticketsApiController = null;
    private ?ShopWishlistApiController $wishlistApiController = null;
    private ?ShopCatalogTranslationApiController $catalogTranslationApiController = null;
    private ?ShopGuestCheckoutApiController $guestCheckoutApiController = null;

    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly ?ShopTaxApiController $taxApiController = null,
        private readonly ?ShopCustomerAuthApiController $customerAuthApiController = null,
        private readonly ?ShopCustomerAccountApiController $customerAccountApiController = null,
        private readonly ?ShopOrderPdfApiController $orderPdfApiController = null,
        private readonly ?ShopProductChatApiController $chatApiController = null,
        private readonly ?MiddlewareInterface $csrfMiddleware = null,
        private readonly ?MiddlewareInterface $rateLimiterMiddleware = null,
        private readonly ?ShopCatalogApiController $catalogApiController = null,
        private readonly ?ShopCartCheckoutApiController $cartCheckoutApiController = null,
        private readonly ?ShopPagesApiController $pagesApiController = null
    ) {
    }

    public static function resetMemoryState(): void { self::resetRateLimiter(); }
    public static function resetRateLimiter(): void { self::$rateBuckets = []; }

    public function withNewsletterApiController(?ShopNewsletterApiController $controller): self
    {
        $c = clone $this;
        $c->newsletterApiController = $controller;
        return $c;
    }

    public function withTicketsApiController(?ShopCustomerTicketsApiController $controller): self
    {
        $c = clone $this;
        $c->ticketsApiController = $controller;
        return $c;
    }

    public function withWishlistApiController(?ShopWishlistApiController $controller): self
    {
        $c = clone $this;
        $c->wishlistApiController = $controller;
        return $c;
    }

    public function withCatalogTranslationApiController(?ShopCatalogTranslationApiController $controller): self
    {
        $c = clone $this;
        $c->catalogTranslationApiController = $controller;
        return $c;
    }

    public function withGuestCheckoutApiController(?ShopGuestCheckoutApiController $controller): self
    {
        $c = clone $this;
        $c->guestCheckoutApiController = $controller;
        return $c;
    }

    public function dispatch(string $path, ServerRequestInterface $request): ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        $transSub = new ShopCatalogTranslationApiSubDispatcher(
            $this->catalogTranslationApiController, $this->withCsrf(...), $this->withRateLimit(...)
        );
        $guestSub = new ShopGuestCheckoutApiSubDispatcher(
            $this->guestCheckoutApiController, $this->withCsrf(...), $this->withRateLimit(...)
        );

        return $transSub->dispatch($path, $method, $request)
            ?? $guestSub->dispatch($path, $method, $request)
            ?? $this->dispatchTaxApi($path, $method, $request)
            ?? $this->dispatchCustomerAuthApi($path, $method, $request)
            ?? $this->dispatchCustomerAccountApi($path, $method, $request)
            ?? $this->dispatchChatApi($path, $method, $request)
            ?? $this->dispatchNewsletterApi($path, $method, $request)
            ?? $this->dispatchStorefrontCatalogAndCartApi($path, $method, $request)
            ?? $this->responseFactory->createResponse(404);
    }

    private function dispatchNewsletterApi(
        string $path, string $method, ServerRequestInterface $request
    ): ?ResponseInterface {
        if ($method !== 'POST' || $this->newsletterApiController === null) {
            return null;
        }
        $ctrl = $this->newsletterApiController;
        $spec = match ($path) {
            '/api/v1/shop/newsletter/subscribe'   => ['shop_nl_sub', 15, $ctrl->subscribe(...)],
            '/api/v1/shop/newsletter/confirm'     => ['shop_nl_confirm', 20, $ctrl->confirm(...)],
            '/api/v1/shop/newsletter/unsubscribe' => ['shop_nl_unsub', 20, $ctrl->unsubscribe(...)],
            default                               => null,
        };
        if ($spec === null) {
            return null;
        }
        [$bucket, $limit, $handler] = $spec;

        return $this->withCsrf(
            $request,
            fn(ServerRequestInterface $req): ResponseInterface => $this->withRateLimit($req, $bucket, $limit, $handler)
        );
    }

    private function dispatchStorefrontCatalogAndCartApi(
        string $path, string $method, ServerRequestInterface $request
    ): ?ResponseInterface {
        if ($method === 'GET') {
            $catLimit = max(5, min(5000, (int) \App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver
                ::getFloat('shop.catalog_rate_limit_per_minute', default: 120.0)));
            return match (true) {
                $path === '/api/v1/shop/products' => $this->catalogApiController !== null
                    ? $this->withRateLimit(
                        $request, 'shop_api_catalog', $catLimit, $this->catalogApiController->listProducts(...)
                    )
                    : null,
                $path === '/api/v1/shop/categories' => $this->catalogApiController?->listCategories($request),
                $path === '/api/v1/shop/pages' => $this->pagesApiController?->list($request),
                $path === '/api/v1/shop/cart/items' => $this->cartCheckoutApiController?->getCartItems($request),
                (bool) preg_match('#^/api/v1/shop/pages/([^/]+)$#', $path, $m) =>
                    $this->pagesApiController?->detail($m[1], $request),
                (bool) preg_match('#^/api/v1/shop/products/([^/]+)$#', $path, $m) =>
                    $this->catalogApiController?->getProductBySlug($request, $m[1]),
                (bool) preg_match('#^/api/v1/shop/services/([^/]+)$#', $path, $m) =>
                    $this->catalogApiController?->getServiceBySlug($request, $m[1]),
                (bool) preg_match('#^/api/v1/shop/orders/([^/]+)$#', $path, $m) =>
                    $this->cartCheckoutApiController !== null
                        ? $this->withRateLimit(
                            $request,
                            'shop_api_order_track',
                            20,
                            fn(ServerRequestInterface $r): ResponseInterface =>
                                $this->cartCheckoutApiController->trackOrder($r, $m[1])
                        )
                        : null,
                default => null,
            };
        }
        if (
            in_array($method, ['PUT', 'DELETE'], true)
            && $this->cartCheckoutApiController !== null
            && preg_match('#^/api/v1/shop/orders/([^/]+)$#', $path, $m) === 1
        ) {
            $ctrl = $this->cartCheckoutApiController;
            return $method === 'PUT'
                ? $this->withCsrf($request, static fn(ServerRequestInterface $r) => $ctrl->updateOrder($r, $m[1]))
                : $this->withCsrf($request, static fn(ServerRequestInterface $r) => $ctrl->deleteOrder($r, $m[1]));
        }

        return ($method === 'POST' && $this->cartCheckoutApiController !== null)
            ? $this->dispatchStorefrontPostApi($path, $request, $this->cartCheckoutApiController)
            : null;
    }

    private function dispatchStorefrontPostApi(
        string $path, ServerRequestInterface $request, ShopCartCheckoutApiController $ctrl
    ): ?ResponseInterface {
        return match ($path) {
            '/api/v1/shop/cart/items' => $this->withCsrf($request, fn(ServerRequestInterface $req) =>
                $this->withRateLimit($req, 'shop_api_cart_add', 60, $ctrl->addCartItem(...))),
            '/api/v1/shop/cart/checkout' => $this->withCsrf($request, fn(ServerRequestInterface $req) =>
                $this->withRateLimit($req, 'shop_api_checkout', 15, $ctrl->checkout(...))),
            '/api/v1/shop/webhooks/payment' => $this->withRateLimit(
                $request, 'shop_payment_webhook', 120, $ctrl->paymentWebhook(...)
            ),
            default => null,
        };
    }

    private function dispatchTaxApi(
        string $path, string $method, ServerRequestInterface $request
    ): ?ResponseInterface {
        if ($this->taxApiController === null || $method !== 'POST') {
            return null;
        }
        $ctrl = $this->taxApiController;

        return match ($path) {
            '/api/v1/shop/tax/calculate' => $this->withCsrf($request, fn(ServerRequestInterface $req) =>
                $this->withRateLimit($req, 'shop_tax_calc', 60, $ctrl->calculate(...))),
            '/api/v1/shop/vat/verify-vies' => $this->withCsrf($request, fn(ServerRequestInterface $req) =>
                $this->withRateLimit($req, 'shop_vies_verify', 15, $ctrl->verifyVies(...))),
            default => null,
        };
    }

    private function dispatchCustomerAuthApi(
        string $path, string $method, ServerRequestInterface $request
    ): ?ResponseInterface {
        if ($this->customerAuthApiController === null || $method !== 'POST') {
            return null;
        }
        $ctrl = $this->customerAuthApiController;

        return match ($path) {
            '/api/v1/shop/auth/register' => $this->withCsrf($request, fn(ServerRequestInterface $req) =>
                $this->withRateLimit($req, 'auth_register', self::AUTH_RATE_LIMIT, $ctrl->register(...))),
            '/api/v1/shop/auth/login' => $this->withCsrf($request, fn(ServerRequestInterface $req) =>
                $this->withRateLimit($req, 'auth_login', self::AUTH_RATE_LIMIT, $ctrl->login(...))),
            '/api/v1/shop/auth/mfa-verify' => $this->withCsrf($request, fn(ServerRequestInterface $req) =>
                $this->withRateLimit($req, 'auth_mfa', self::AUTH_RATE_LIMIT, $ctrl->mfaVerify(...))),
            '/api/v1/shop/auth/logout' => $this->withCsrf($request, $ctrl->logout(...)),
            default => null,
        };
    }

    private function dispatchCustomerAccountApi(
        string $path, string $method, ServerRequestInterface $request
    ): ?ResponseInterface {
        return (new ShopWishlistApiSubDispatcher(
            $this->wishlistApiController, $this->withCsrf(...), $this->withRateLimit(...)
        ))->dispatch($path, $method, $request)
            ?? (new ShopCustomerAccountApiSubDispatcher(
                $this->customerAccountApiController, $this->orderPdfApiController, $this->ticketsApiController,
                $this->withCsrf(...), $this->withRateLimit(...)
            ))->dispatch($path, $method, $request);
    }

    private function dispatchChatApi(
        string $path, string $method, ServerRequestInterface $request
    ): ?ResponseInterface {
        if ($this->chatApiController === null) {
            return null;
        }
        return $method === 'POST'
            ? $this->dispatchChatWriteApi($path, $request)
            : $this->dispatchChatReadApi($path, $method, $request);
    }

    private function dispatchChatWriteApi(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        $ctrl = $this->chatApiController;
        if ($ctrl === null) {
            return null;
        }

        $limit = self::CHAT_RATE_LIMIT;
        $scope = null;
        $action = null;
        if ($path === '/api/v1/shop/contact') {
            $scope = 'shop_contact';
            $action = static fn(ServerRequestInterface $r) => $ctrl->submitContact($r);
        } elseif (preg_match('#^/api/v1/shop/products/(\d+)/inquiry$#', $path, $m)) {
            $pid = (int) $m[1];
            $limit = self::INQUIRY_START_RATE_LIMIT;
            $scope = 'inquiry_start';
            $action = static fn(ServerRequestInterface $r) => $ctrl->submitInquiry($r, $pid);
        } elseif (preg_match('#^/api/v1/shop/products/(\d+)/chat/(start|message)$#', $path, $m)) {
            $pid = (int) $m[1];
            $isStart = $m[2] === 'start';
            $scope = $isStart ? 'chat_start' : 'chat_msg';
            $action = $isStart
                ? static fn(ServerRequestInterface $r) => $ctrl->start($r, $pid)
                : static fn(ServerRequestInterface $r) => $ctrl->sendMessage($r, $pid);
        }

        if ($scope === null || $action === null) {
            return null;
        }

        return $this->withCsrf(
            $request,
            fn(ServerRequestInterface $req) => $this->withRateLimit($req, $scope, $limit, $action)
        );
    }

    private function dispatchChatReadApi(
        string $path,
        string $method,
        ServerRequestInterface $request
    ): ?ResponseInterface {
        if ($method !== 'GET' || $this->chatApiController === null) {
            return null;
        }

        if (preg_match('#^/api/v1/shop/products/(\d+)/(chat/messages|faq)$#', $path, $m)) {
            $pid = (int) $m[1];
            return $m[2] === 'faq'
                ? $this->chatApiController->getFaq($request, $pid)
                : $this->chatApiController->getMessages($request, $pid);
        }

        return null;
    }

    /** @param Closure(ServerRequestInterface): ResponseInterface $action */
    private function withCsrf(ServerRequestInterface $request, Closure $action): ResponseInterface
    {
        $handler = $this->createHandler($action);
        return $this->csrfMiddleware !== null
            ? $this->csrfMiddleware->process($request, $handler)
            : $handler->handle($request);
    }

    /** @param Closure(ServerRequestInterface): ResponseInterface $action */
    private function withRateLimit(
        ServerRequestInterface $request, string $scope, int $limit, Closure $action
    ): ResponseInterface {
        $handler = $this->createHandler($action);
        if ($this->rateLimiterMiddleware !== null) {
            return $this->rateLimiterMiddleware->process($request, $handler);
        }

        $ip = \App\Core\Security\Http\ClientIpResolver::fromEnvironment()->resolve($request);
        $key = $scope . ':' . $ip;
        $now = time();

        if ($this->isExceededViaApcu($key, $now, $limit) || !$this->recordMemoryRateHit($key, $now, $limit)) {
            return $this->createRateLimitExceededResponse();
        }

        return $handler->handle($request);
    }

    private function recordMemoryRateHit(string $key, int $now, int $limit): bool
    {
        $cutoff = $now - self::RATE_WINDOW_SECONDS;
        $hits = array_values(array_filter(
            self::$rateBuckets[$key] ?? [],
            static fn(int $ts): bool => $ts > $cutoff
        ));
        if (count($hits) >= $limit) {
            return false;
        }

        $hits[] = $now;
        BoundedLruMap::put(self::$rateBuckets, $key, $hits, self::MAX_RATE_BUCKETS, self::class);

        return true;
    }

    private function isExceededViaApcu(string $key, int $now, int $limit): bool
    {
        if (PHP_SAPI === 'cli' || !function_exists('apcu_enabled') || !apcu_enabled()) {
            return false;
        }
        $windowKey = 'ammonly:shop_rl:' . $key . ':' . intdiv($now, self::RATE_WINDOW_SECONDS);
        $ok = false;
        $count = apcu_inc($windowKey, 1, $ok, self::RATE_WINDOW_SECONDS);

        return $ok && is_int($count) && $count > $limit;
    }

    private function createRateLimitExceededResponse(): ResponseInterface
    {
        $res = $this->responseFactory->createResponse(429)->withHeader('Content-Type', 'application/json')
            ->withHeader('Retry-After', (string) self::RATE_WINDOW_SECONDS);
        $res->getBody()->write((string) json_encode([
            'status' => 'error', 'message' => 'Rate limit exceeded. Please try again later.',
        ], JSON_THROW_ON_ERROR));
        return $res;
    }

    /** @param Closure(ServerRequestInterface): ResponseInterface $action */
    private function createHandler(Closure $action): RequestHandlerInterface
    {
        return new class ($action) implements RequestHandlerInterface {
            public function __construct(private readonly Closure $act) {}
            public function handle(ServerRequestInterface $req): ResponseInterface { return ($this->act)($req); }
        };
    }
}
