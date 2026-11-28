<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Dispatcher\ModuleRouteDispatcherInterface;
use App\Core\Security\Http\SafeRedirectPathNormalizer;
use App\Core\Security\Http\WebRouteRateLimiter;
use App\Modules\Shop\Cart\Presentation\Web\ShopCartWebController;
use App\Modules\Shop\Catalog\Presentation\Web\ShopCatalogWebController;
use App\Modules\Shop\Catalog\Presentation\Web\ShopSeoWebController;
use App\Modules\Shop\Chat\Presentation\Api\ShopProductChatApiController;
use App\Modules\Shop\Checkout\Presentation\Web\ShopCheckoutWebController;
use App\Modules\Shop\Customer\Presentation\Api\ShopCustomerAccountApiController;
use App\Modules\Shop\Customer\Presentation\Api\ShopCustomerAuthApiController;
use App\Modules\Shop\Customer\Presentation\Api\ShopOrderPdfApiController;
use App\Modules\Shop\Customer\Presentation\Web\ShopCustomerAccountWebController;
use App\Modules\Shop\Customer\Presentation\Web\ShopCustomerAftersalesWebController;
use App\Modules\Shop\Customer\Presentation\Web\ShopCustomerAuthWebController;
use App\Modules\Shop\Customer\Presentation\Web\ShopCustomerInquiriesWebController;
use App\Modules\Shop\Customer\Presentation\Web\ShopCustomerPasswordResetWebController;
use App\Modules\Shop\Pages\Application\Service\ShopPageService;
use App\Modules\Shop\Pages\Application\Service\UrlRedirectService;
use App\Modules\Shop\Pages\Presentation\Web\ShopContactAndLegalWebController;
use App\Modules\Shop\Pages\Presentation\Web\ShopPageWebController;
use App\Modules\Shop\Privacy\Presentation\Web\ShopCustomerPrivacyWebController;
use App\Modules\Shop\Presentation\DTO\ResolvedMenuRouteDto;
use App\Modules\Shop\Presentation\Service\StorefrontMenuRouterService;
use App\Modules\Shop\Presentation\Service\StorefrontRequestContextSynchronizer;
use App\Modules\Shop\Presentation\Service\StorefrontThemeModeResolver;
use App\Modules\Shop\Tax\Presentation\Api\ShopTaxApiController;
use App\Modules\Shop\Wishlist\Presentation\Web\ShopWishlistWebController;
use Closure;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Domain route dispatcher routing storefront and CMS public requests to appropriate controllers. */
final readonly class ShopRouteDispatcher implements ModuleRouteDispatcherInterface
{
    private const string ROUTE_SHOP = '/shop';
    private const string ROUTE_SHOP_SLASH = '/shop/';
    private const string ROUTE_CHECKOUT_PLACE = '/checkout/place';
    private const string ROUTE_CHECKOUT_COUPON = '/checkout/apply-coupon';
    private const string ROUTE_CONTACT_SUBMIT = '/contact/submit';
    private string $activeProfile;
    private ?MiddlewareInterface $csrfMiddleware;
    private ?ShopNewsletterRouteDispatcher $newsletterRouteDispatcher;
    private ?ShopSeoWebController $seoWebController;
    private ?StorefrontMenuRouterService $menuRouter;
    private ?UrlRedirectService $redirectService;
    private ?StorefrontRequestContextSynchronizer $contextSynchronizer;
    private ?ShopContactAndLegalWebController $contactAndLegalController;
    private ?ShopPrivacyRouteDispatcher $privacyRouteDispatcher;
    private ?ShopWishlistWebController $wishlistWebController;
    private ?ModuleRouteDispatcherInterface $extendedRouteDispatcher;
    private ShopApiRouteDispatcher $apiDispatcher;
    private ShopCustomerRouteDispatcher $customerRouteDispatcher;

    /** @param array<string, mixed> $options */
    public function __construct(
        private ShopCatalogWebController $catalogWebController,
        private ShopCartWebController $cartWebController,
        private ShopCheckoutWebController $checkoutWebController,
        private ShopPageWebController $pageWebController,
        private ShopPageService $pageService,
        private ResponseFactoryInterface $responseFactory,
        array $options = []
    ) {
        $csrf = $options['csrfMiddleware'] ?? null;
        $this->activeProfile = (string) ($options['activeProfile'] ?? '');
        $this->csrfMiddleware = $csrf instanceof MiddlewareInterface ? $csrf : null;
        $this->newsletterRouteDispatcher = $options['newsletterRouteDispatcher'] ?? null;
        $this->seoWebController = $options['seoWebController'] ?? null;
        $this->menuRouter = $options['menuRouter'] ?? null;
        $this->redirectService = $options['redirectService'] ?? null;
        $this->contextSynchronizer = $options['contextSynchronizer'] ?? null;
        $this->contactAndLegalController = $options['contactAndLegalController'] ?? null;
        $this->privacyRouteDispatcher = $options['privacyRouteDispatcher'] ?? null;
        $this->wishlistWebController = $options['wishlistWebController'] ?? null;
        $ext = $options['extendedRouteDispatcher'] ?? null;
        $this->extendedRouteDispatcher = $ext instanceof ModuleRouteDispatcherInterface ? $ext : null;
        $this->apiDispatcher = $options['apiDispatcher'] ?? new ShopApiRouteDispatcher(
            $responseFactory, $options['taxApiController'] ?? null, $options['customerAuthApiController'] ?? null,
            $options['customerAccountApiController'] ?? null, $options['orderPdfApiController'] ?? null,
            $options['chatApiController'] ?? null, $this->csrfMiddleware
        );
        $this->customerRouteDispatcher = $options['customerRouteDispatcher'] ?? new ShopCustomerRouteDispatcher(
            $options['customerAuthWebController'] ?? null, $options['customerAccountWebController'] ?? null,
            $options['customerAftersalesWebController'] ?? null, $this->csrfMiddleware,
            $options['customerPrivacyWebController'] ?? null,
            $options['customerPasswordResetWebController'] ?? null,
            $options['customerInquiriesWebController'] ?? null,
            $options['customerTicketsWebController'] ?? null
        );
    }

    public function canDispatch(string $path): bool
    {
        if (str_starts_with($path, '/api/v1/shop/')) {
            $excluded = '#^/api/v1/shop/(openapi\.json|engine|structure|about|audit|auth/sso|auth/webauthn|user'
                . '|access|profiles|settings|cron|mail|layout|search)(/|$)#';
            return !preg_match($excluded, $path);
        }
        $clean = ltrim($path, '/');
        if (in_array(explode('/', $clean, 2)[0], ['install', 'health', 'api', 'panel', 'crm', 'helpdesk'], true)) {
            return false;
        }
        return $this->isShopProfile()
            ? ($path === '/' || $clean === '' || !in_array(explode('/', $clean, 2)[0], [
                'system', 'settings', 'modules', 'admin', 'logs', 'reports', 'customers', 'companies', 'contacts',
            ], true))
            : ($path === self::ROUTE_SHOP || str_starts_with($path, self::ROUTE_SHOP_SLASH));
    }

    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        if (str_starts_with($path, '/api/v1/shop/')) {
            return $this->apiDispatcher->dispatch($path, $request);
        }
        $redirect = $this->resolveTrailingSlashRedirect($path);
        if ($redirect !== null) {
            return $redirect;
        }
        $norm = $this->normalizePath($path);
        $request = $this->contextSynchronizer?->synchronize($path, $norm, $request) ?? $request;
        $method = strtoupper($request->getMethod());
        $response = ($method === 'GET' ? $this->dispatchDynamicMenuRoute($norm, $path, $request) : null)
            ?? $this->extendedRouteDispatcher?->dispatch($norm, $request)
            ?? $this->dispatchCatalogWeb($norm, $method, $request)
            ?? (($method === 'GET' || $method === 'HEAD')
                && ($norm === '/account/wishlist' || $norm === '/account/wishlist/')
                ? $this->wishlistWebController?->index($request) : null)
            ?? $this->customerRouteDispatcher->dispatch($norm, $method, $request)
            ?? $this->privacyRouteDispatcher?->dispatch($norm, $method, $request)
            ?? $this->newsletterRouteDispatcher?->dispatch($norm, $method, $request)
            ?? $this->dispatchCartAndCheckout($norm, $method, $request)
            ?? $this->dispatchPageOrFallback($norm, $path, $request);
        return $this->contextSynchronizer !== null
            ? $this->contextSynchronizer->applyLocaleCookie($request, $response) : $response;
    }

    private function dispatchDynamicMenuRoute(
        string $norm, string $path, ServerRequestInterface $req
    ): ?ResponseInterface {
        $preResolved = $req->getAttribute('resolved_menu_route');
        if ($preResolved instanceof ResolvedMenuRouteDto) {
            return $this->dispatchMenuRoute($preResolved, $req);
        }
        if ($this->menuRouter === null) {
            return null;
        }
        $locale = (string) (
            $req->getAttribute('storefront_locale') ?? StorefrontThemeModeResolver::resolveLanguageCode($req)
        );
        /** @var array<string, mixed> $visitorCtx */
        $visitorCtx = is_array($req->getAttribute('storefront_visitor_context'))
            ? $req->getAttribute('storefront_visitor_context') : [];
        $route = ($norm === '/' || $norm === '')
            ? $this->menuRouter->resolveHomeMenuItem($locale, $visitorCtx)
            : $this->menuRouter->resolveByPathOrUrl($path, $locale, $visitorCtx);
        return $route !== null ? $this->dispatchMenuRoute($route, $req) : null;
    }

    private function resolveTrailingSlashRedirect(string $path): ?ResponseInterface
    {
        if ($path === self::ROUTE_SHOP_SLASH) {
            return $this->responseFactory->createResponse(301)->withHeader('Location', self::ROUTE_SHOP);
        }
        if (!$this->isShopProfile() && str_starts_with($path, self::ROUTE_SHOP_SLASH) && str_ends_with($path, '/')) {
            return $this->responseFactory->createResponse(301)->withHeader('Location', rtrim($path, '/'));
        }

        return null;
    }

    private function dispatchCatalogWeb(string $norm, string $method, ServerRequestInterface $req): ?ResponseInterface
    {
        if ($norm === '/' || $norm === '') {
            return $this->catalogWebController->home($req);
        }
        if (str_starts_with($norm, '/p/')) {
            return $this->dispatchProductDetail($norm, $method, $req);
        }
        return match ($norm) {
            '/products' => $this->catalogWebController->catalog($req),
            '/services' => $this->catalogWebController->services($req),
            '/categories' => $this->catalogWebController->categories($req),
            '/suppliers', '/brands' => $this->catalogWebController->suppliers($req),
            '/pages' => $this->pageWebController->categoryBlog($req, ''),
            '/featured' => $this->pageWebController->featuredArticles($req),
            '/search' => $this->pageWebController->search($req),
            '/search/suggest' => $this->pageWebController->searchSuggest($req),
            '/robots.txt' => $this->seoWebController?->robots($req),
            '/sitemap.xml' => $this->seoWebController?->sitemap($req),
            '/feed.xml', '/google-shopping.xml' => $this->seoWebController?->feed($req),
            default => $this->dispatchPrefixedCatalogRoute($norm, $req),
        };
    }

    private function dispatchPrefixedCatalogRoute(string $norm, ServerRequestInterface $req): ?ResponseInterface
    {
        return match (true) {
            str_starts_with($norm, '/category/') => $this->catalogWebController->category($req, substr($norm, 10)),
            str_starts_with($norm, '/service/') => $this->catalogWebController->service($req, substr($norm, 9)),
            str_starts_with($norm, '/blog/') => $this->pageWebController->categoryBlog($req, substr($norm, 6)),
            str_starts_with($norm, '/articles/') => $this->pageWebController->categoryList($req, substr($norm, 10)),
            str_starts_with($norm, '/supplier/') => $this->catalogWebController->supplier($req, substr($norm, 10)),
            str_starts_with($norm, '/brand/') => $this->catalogWebController->supplier($req, substr($norm, 7)),
            str_starts_with($norm, '/legal/') => $this->contactAndLegalController?->legalModal($req, substr($norm, 7)),
            str_starts_with($norm, '/legal-modal/') =>
                $this->contactAndLegalController?->legalModal($req, substr($norm, 13)),
            default => null,
        };
    }

    private function dispatchProductDetail(string $norm, string $method, ServerRequestInterface $req): ResponseInterface
    {
        $slugAndAction = substr($norm, 3);
        if (str_ends_with($slugAndAction, '/review') && $method === 'POST') {
            $slug = substr($slugAndAction, 0, -7);
            $cat = $this->catalogWebController;
            return WebRouteRateLimiter::checkOrReject($req, $this->responseFactory, 'shop_product_review', 10)
                ?? $this->withCsrf($req, static fn(ServerRequestInterface $r) => $cat->submitReview($r, $slug))
                ?? $this->responseFactory->createResponse(404);
        }
        return $this->catalogWebController->product($req, $slugAndAction);
    }

    private function dispatchCartAndCheckout(
        string $norm, string $method, ServerRequestInterface $req
    ): ?ResponseInterface {
        if (str_starts_with($norm, '/order/confirmation/')) {
            return $this->checkoutWebController->confirmation($req, urldecode(substr($norm, 20)));
        }
        if ($method === 'POST') {
            return $this->dispatchProtectedPost($norm, $req);
        }

        $postOnlyRoutes = [
            '/cart/add', '/cart/update', '/cart/remove', self::ROUTE_CONTACT_SUBMIT,
            self::ROUTE_CHECKOUT_PLACE, '/checkout/recalculate', self::ROUTE_CHECKOUT_COUPON,
            '/subscriptions/subscribe', '/newsletter/subscribe',
        ];
        if (in_array($norm, $postOnlyRoutes, true)) {
            $response = $this->responseFactory->createResponse(405)->withHeader('Allow', 'POST');
        } else {
            $response = match ($norm) {
                '/cart' => $this->cartWebController->index($req),
                '/cart/restore' => $this->cartWebController->restore($req),
                '/checkout' => $this->checkoutWebController->index($req),
                default => null,
            };
        }

        return $response;
    }

    private function dispatchProtectedPost(string $norm, ServerRequestInterface $request): ?ResponseInterface
    {
        $rateScopes = [
            self::ROUTE_CHECKOUT_PLACE => ['shop_checkout_place', 15],
            self::ROUTE_CHECKOUT_COUPON => ['shop_coupon', 20],
            self::ROUTE_CONTACT_SUBMIT => ['shop_web_contact', 10],
        ];
        if (isset($rateScopes[$norm])) {
            [$scope, $limit] = $rateScopes[$norm];
            $throttled = WebRouteRateLimiter::checkOrReject($request, $this->responseFactory, $scope, $limit);
            if ($throttled !== null) {
                return $throttled;
            }
        }
        $cart = $this->cartWebController;
        $checkout = $this->checkoutWebController;
        $contact = $this->contactAndLegalController;
        $action = match ($norm) {
            '/cart/add' => static fn(ServerRequestInterface $r) => $cart->add($r),
            '/cart/update' => static fn(ServerRequestInterface $r) => $cart->update($r),
            '/cart/remove' => static fn(ServerRequestInterface $r) => $cart->remove($r),
            self::ROUTE_CHECKOUT_PLACE => static fn(ServerRequestInterface $r) => $checkout->placeOrder($r),
            '/checkout/recalculate' => static fn(ServerRequestInterface $r) => $checkout->recalculate($r),
            self::ROUTE_CHECKOUT_COUPON => static fn(ServerRequestInterface $r) => $checkout->applyCoupon($r),
            self::ROUTE_CONTACT_SUBMIT => $contact !== null
                ? static fn(ServerRequestInterface $r) => $contact->submitContact($r) : null,
            default => null,
        };
        return $action !== null ? $this->withCsrf($request, $action) : null;
    }

    /** @param Closure(ServerRequestInterface): ?ResponseInterface $action */
    private function withCsrf(ServerRequestInterface $request, Closure $action): ?ResponseInterface
    {
        if ($this->csrfMiddleware === null) {
            return ($action)($request);
        }
        return $this->csrfMiddleware->process($request, new class ($action, $this->responseFactory)
            implements RequestHandlerInterface {
            public function __construct(private readonly Closure $act, private readonly ResponseFactoryInterface $f) {}
            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return ($this->act)($req) ?? $this->f->createResponse(404);
            }
        });
    }

    private function dispatchPageOrFallback(string $norm, string $path, ServerRequestInterface $req): ?ResponseInterface
    {
        if (str_starts_with($norm, '/page/')) {
            $res = $this->pageWebController->show($req, substr($norm, 6));
            return $res->getStatusCode() === 404 ? ($this->resolveConfiguredRedirect($path) ?? $res) : $res;
        }
        $cleanSlug = ltrim($norm, '/');
        if ($cleanSlug !== '' && !str_contains($cleanSlug, '/') && $this->pageService->getPageBySlug($cleanSlug)) {
            return $this->pageWebController->show($req, $cleanSlug);
        }
        $red = $this->resolveConfiguredRedirect($path);
        $inShop = $path === self::ROUTE_SHOP || str_starts_with($path, self::ROUTE_SHOP_SLASH)
            || $this->isShopProfile();
        return $red ?? ($inShop ? $this->pageWebController->notFound($req) : null);
    }

    private function resolveConfiguredRedirect(string $path): ?ResponseInterface
    {
        if ($this->redirectService === null) {
            return null;
        }
        $shopPrefixed = str_starts_with($path, self::ROUTE_SHOP_SLASH)
            ? $path
            : self::ROUTE_SHOP_SLASH . ltrim($path, '/');
        $candidates = array_values(array_unique([$path, $shopPrefixed]));
        foreach ($candidates as $cand) {
            $rule = $this->redirectService->resolveRedirect($cand);
            if ($rule !== null && SafeRedirectPathNormalizer::isSafe($rule['new_url'])) {
                return $this->responseFactory->createResponse($rule['status_code'])
                    ->withHeader('Location', $rule['new_url']);
            }
        }
        $this->redirectService->recordNotFoundHit($path);
        return null;
    }

    private function dispatchMenuRoute(ResolvedMenuRouteDto $route, ServerRequestInterface $req): ?ResponseInterface
    {
        $req = $req->withAttribute('resolved_menu_route', $route);
        $slug = $this->extractEntitySlugFromRoute($route);
        [$eid, $tid] = [$route->targetEntityId, $route->templateId];
        return match ($route->targetType) {
            'single_article', 'cms_article' => $eid !== null && $eid > 0
                ? $this->pageWebController->showById($req, $eid, $tid)
                : $this->pageWebController->show($req, $slug, $tid),
            'category_blog' => $this->pageWebController->categoryBlog($req, $slug, $tid, $route->sortMode, $eid),
            'category_list' => $this->pageWebController->categoryList($req, $slug, $tid, $route->sortMode, $eid),
            'featured_articles' => $this->pageWebController->featuredArticles($req, $tid),
            'shop_home' => $this->catalogWebController->home($req, $tid),
            'shop_catalog' => $this->catalogWebController->catalog($req, $tid),
            'shop_categories' => $this->catalogWebController->categories($req),
            'shop_suppliers' => $this->catalogWebController->suppliers($req),
            'shop_category', 'category_view' => $this->catalogWebController->category($req, $slug, $eid, $tid),
            'shop_product' => $this->catalogWebController->product($req, $slug, $eid, $tid),
            'shop_services' => $this->catalogWebController->services($req, $tid),
            'shop_cart' => $this->cartWebController->index($req),
            'shop_checkout' => $this->checkoutWebController->index($req),
            default => null,
        };
    }

    private function extractEntitySlugFromRoute(ResolvedMenuRouteDto $route): string
    {
        $raw = ltrim($this->normalizePath($route->routeUrl ?? $route->path ?? ''), '/');
        foreach (['page/', 'blog/', 'articles/', 'category/', 'p/'] as $prefix) {
            if (str_starts_with($raw, $prefix)) {
                return substr($raw, strlen($prefix));
            }
        }
        return $raw === 'pages' ? '' : $raw;
    }

    private function isShopProfile(): bool
    {
        return $this->activeProfile === 'shop'
            || (defined('AMMONLY_APP_PROFILE') && constant('AMMONLY_APP_PROFILE') === 'shop');
    }

    private function normalizePath(string $path): string
    {
        if ($path === self::ROUTE_SHOP || $path === self::ROUTE_SHOP_SLASH) {
            return '/';
        }

        return str_starts_with($path, self::ROUTE_SHOP_SLASH) ? substr($path, 5) : $path;
    }
}
