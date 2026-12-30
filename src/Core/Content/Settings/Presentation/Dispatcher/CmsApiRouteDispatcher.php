<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Commerce\Catalog\Presentation\Api\CmsCatalogApiController;
use App\Core\Commerce\Catalog\Presentation\Api\CmsCatalogTranslationApiController;
use App\Core\Commerce\Checkout\Presentation\Api\CmsCartCheckoutApiController;
use App\Core\Commerce\Checkout\Presentation\Api\CmsGuestCheckoutApiController;
use App\Core\Portal\Account\Presentation\Api\CmsCustomerAccountApiController;
use App\Core\Portal\Account\Presentation\Api\CmsCustomerAuthApiController;
use App\Core\Portal\Account\Presentation\Api\CmsCustomerTicketsApiController;
use App\Core\Portal\Account\Presentation\Api\CmsOrderPdfApiController;
use App\Core\Portal\Inquiries\Presentation\Api\CmsProductChatApiController;
use App\Core\Commerce\Tax\Presentation\Api\CmsTaxApiController;
use App\Core\Commerce\Wishlist\Presentation\Api\CmsWishlistApiController;
use App\Core\Content\Forms\Presentation\Api\CmsB2bLeadModalApiController;
use App\Core\Content\Forms\Presentation\Api\CmsFormApiController;
use App\Core\Content\Forms\Presentation\Api\CmsNewsletterApiController;
use App\Core\Content\Pages\Presentation\Api\CmsPagesApiController;
use Closure;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface};

/** Dispatches storefront REST API endpoints under `/api/v1/cms/*`. */
final class CmsApiRouteDispatcher implements ResettableCacheInterface
{
    private const int AUTH_RATE_LIMIT = 15;
    private const int CHAT_RATE_LIMIT = 30;
    private const int INQUIRY_START_RATE_LIMIT = 8;
    private const int RATE_WINDOW_SECONDS = 60;
    private const int MAX_RATE_BUCKETS = 1024;

    /** @var array<string, list<int>> */
    private static array $rateBuckets = [];
    private ?CmsNewsletterApiController $newsletterApiController = null;
    private ?CmsB2bLeadModalApiController $leadApiController = null;
    private ?CmsFormApiController $cmsFormApiController = null;
    private ?CmsCustomerTicketsApiController $ticketsApiController = null;
    private ?CmsWishlistApiController $wishlistApiController = null;
    private ?CmsCatalogTranslationApiController $catalogTranslationApiController = null;
    private ?CmsGuestCheckoutApiController $guestCheckoutApiController = null;

    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly ?CmsTaxApiController $taxApiController = null,
        private readonly ?CmsCustomerAuthApiController $customerAuthApiController = null,
        private readonly ?CmsCustomerAccountApiController $customerAccountApiController = null,
        private readonly ?CmsOrderPdfApiController $orderPdfApiController = null,
        private readonly ?CmsProductChatApiController $chatApiController = null,
        private readonly ?MiddlewareInterface $csrfMiddleware = null,
        private readonly ?MiddlewareInterface $rateLimiterMiddleware = null,
        private readonly ?CmsCatalogApiController $catalogApiController = null,
        private readonly ?CmsCartCheckoutApiController $cartCheckoutApiController = null,
        private readonly ?CmsPagesApiController $pagesApiController = null
    ) {
    }

    public static function resetMemoryState(): void { self::resetRateLimiter(); }
    public static function resetRateLimiter(): void { self::$rateBuckets = []; }

    public function withNewsletterApiController(?CmsNewsletterApiController $c): self
    { $x = clone $this; $x->newsletterApiController = $c; return $x; }
    public function withLeadApiController(?CmsB2bLeadModalApiController $c): self
    { $x = clone $this; $x->leadApiController = $c; return $x; }
    public function withCmsFormApiController(?CmsFormApiController $c): self
    { $x = clone $this; $x->cmsFormApiController = $c; return $x; }
    public function withTicketsApiController(?CmsCustomerTicketsApiController $c): self
    { $x = clone $this; $x->ticketsApiController = $c; return $x; }
    public function withWishlistApiController(?CmsWishlistApiController $c): self
    { $x = clone $this; $x->wishlistApiController = $c; return $x; }
    public function withCatalogTranslationApiController(?CmsCatalogTranslationApiController $c): self
    { $x = clone $this; $x->catalogTranslationApiController = $c; return $x; }
    public function withGuestCheckoutApiController(?CmsGuestCheckoutApiController $c): self
    { $x = clone $this; $x->guestCheckoutApiController = $c; return $x; }

    public function dispatch(string $path, ServerRequestInterface $request): ResponseInterface
    {
        $path = self::normalizeTierApiPath($path);
        $method = strtoupper($request->getMethod());
        $transSub = new CmsCatalogTranslationApiSubDispatcher(
            $this->catalogTranslationApiController, $this->withCsrf(...), $this->withRateLimit(...)
        );
        $guestSub = new CmsGuestCheckoutApiSubDispatcher(
            $this->guestCheckoutApiController, $this->withCsrf(...), $this->withRateLimit(...)
        );
        $nlSub = new CmsNewsletterAndLeadApiSubDispatcher(
            $this->newsletterApiController, $this->leadApiController,
            $this->withCsrf(...), $this->withRateLimit(...), $this->cmsFormApiController
        );

        return $transSub->dispatch($path, $method, $request)
            ?? $guestSub->dispatch($path, $method, $request)
            ?? $this->dispatchTaxApi($path, $method, $request)
            ?? $this->dispatchCustomerAuthApi($path, $method, $request)
            ?? $this->dispatchCustomerAccountApi($path, $method, $request)
            ?? $this->dispatchChatApi($path, $method, $request)
            ?? $nlSub->dispatch($path, $method, $request)
            ?? $this->dispatchStorefrontCatalogAndCartApi($path, $method, $request)
            ?? $this->responseFactory->createResponse(404);
    }

    private function dispatchStorefrontCatalogAndCartApi(
        string $path, string $method, ServerRequestInterface $request
    ): ?ResponseInterface {
        if ($method === 'GET') {
            $catLimit = max(5, min(5000, (int) \App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver
                ::getFloat('cms.catalog_rate_limit_per_minute', default: 120.0)));
            return match (true) {
                $path === '/api/v1/cms/products' => $this->catalogApiController !== null
                    ? $this->withRateLimit(
                        $request, 'shop_api_catalog', $catLimit, $this->catalogApiController->listProducts(...)
                    )
                    : null,
                $path === '/api/v1/cms/categories' => $this->catalogApiController?->listCategories($request),
                $path === '/api/v1/cms/pages' => $this->pagesApiController?->list($request),
                $path === '/api/v1/cms/cart/items' => $this->cartCheckoutApiController?->getCartItems($request),
                (bool) preg_match('#^/api/v1/cms/pages/([^/]+)$#', $path, $m) =>
                    $this->pagesApiController?->detail($m[1], $request),
                (bool) preg_match('#^/api/v1/cms/products/([^/]+)$#', $path, $m) =>
                    $this->catalogApiController?->getProductBySlug($request, $m[1]),
                (bool) preg_match('#^/api/v1/cms/services/([^/]+)$#', $path, $m) =>
                    $this->catalogApiController?->getServiceBySlug($request, $m[1]),
                (bool) preg_match('#^/api/v1/cms/orders/([^/]+)$#', $path, $m) =>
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
            && preg_match('#^/api/v1/cms/orders/([^/]+)$#', $path, $m) === 1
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
        string $path, ServerRequestInterface $request, CmsCartCheckoutApiController $ctrl
    ): ?ResponseInterface {
        return match ($path) {
            '/api/v1/cms/cart/items' => $this->withCsrf($request, fn(ServerRequestInterface $req) =>
                $this->withRateLimit($req, 'shop_api_cart_add', 60, $ctrl->addCartItem(...))),
            '/api/v1/cms/cart/checkout' => $this->withCsrf($request, fn(ServerRequestInterface $req) =>
                $this->withRateLimit($req, 'shop_api_checkout', 15, $ctrl->checkout(...))),
            '/api/v1/cms/webhooks/payment' => $this->withRateLimit(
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
            '/api/v1/cms/tax/calculate' => $this->withCsrf($request, fn(ServerRequestInterface $req) =>
                $this->withRateLimit($req, 'shop_tax_calc', 60, $ctrl->calculate(...))),
            '/api/v1/cms/vat/verify-vies' => $this->withCsrf($request, fn(ServerRequestInterface $req) =>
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
            '/api/v1/cms/auth/register' => $this->withCsrf($request, fn(ServerRequestInterface $req) =>
                $this->withRateLimit($req, 'auth_register', self::AUTH_RATE_LIMIT, $ctrl->register(...))),
            '/api/v1/cms/auth/login' => $this->withCsrf($request, fn(ServerRequestInterface $req) =>
                $this->withRateLimit($req, 'auth_login', self::AUTH_RATE_LIMIT, $ctrl->login(...))),
            '/api/v1/cms/auth/mfa-verify' => $this->withCsrf($request, fn(ServerRequestInterface $req) =>
                $this->withRateLimit($req, 'auth_mfa', self::AUTH_RATE_LIMIT, $ctrl->mfaVerify(...))),
            '/api/v1/cms/auth/logout' => $this->withCsrf($request, $ctrl->logout(...)),
            default => null,
        };
    }

    private function dispatchCustomerAccountApi(
        string $path, string $method, ServerRequestInterface $request
    ): ?ResponseInterface {
        return (new CmsWishlistApiSubDispatcher(
            $this->wishlistApiController, $this->withCsrf(...), $this->withRateLimit(...)
        ))->dispatch($path, $method, $request)
            ?? (new CmsCustomerAccountApiSubDispatcher(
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
        if ($path === '/api/v1/cms/contact') {
            $scope = 'shop_contact';
            $action = static fn(ServerRequestInterface $r) => $ctrl->submitContact($r);
        } elseif (preg_match('#^/api/v1/cms/products/(\d+)/inquiry$#', $path, $m)) {
            $pid = (int) $m[1];
            $limit = self::INQUIRY_START_RATE_LIMIT;
            $scope = 'inquiry_start';
            $action = static fn(ServerRequestInterface $r) => $ctrl->submitInquiry($r, $pid);
        } elseif (preg_match('#^/api/v1/cms/products/(\d+)/chat/(start|message)$#', $path, $m)) {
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

        if (preg_match('#^/api/v1/cms/products/(\d+)/(chat/messages|faq)$#', $path, $m)) {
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

    private static function normalizeTierApiPath(string $path): string
    {
        if (preg_match('#^/api/v1/([a-z0-9_-]+)(/.*)$#i', $path, $m) !== 1) {
            return $path;
        }
        $tier = \App\Core\Tier\Domain\Model\AppTier::tryFromProfile(strtolower($m[1]));

        return ($tier !== null && \App\Core\Tier\Domain\Model\TierCapability::hasAnyWebFeature($tier))
            ? ('/api/v1/cms' . $m[2])
            : $path;
    }

    private function createHandler(Closure $action): RequestHandlerInterface
    {
        return new class ($action) implements RequestHandlerInterface {
            public function __construct(private readonly Closure $act) {}
            public function handle(ServerRequestInterface $req): ResponseInterface { return ($this->act)($req); }
        };
    }
}
