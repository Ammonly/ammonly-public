<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Dispatcher\ModuleRouteDispatcherInterface;
use App\Core\Cms\Domain\Contract\MenuRouteNodeInterface;
use App\Core\Cms\Presentation\Dispatcher\CmsMenuRouteDispatcher;
use App\Core\Security\Http\SafeRedirectPathNormalizer;
use App\Core\Security\Http\WebRouteRateLimiter;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Shop\Cart\Presentation\Web\ShopCartWebController;
use App\Modules\Shop\Catalog\Presentation\Web\{ShopCatalogWebController, ShopSeoWebController};
use App\Modules\Shop\Checkout\Presentation\Web\ShopCheckoutWebController;
use App\Modules\Shop\Infrastructure\Adapter\ShopCmsCatalogAdapter;
use App\Modules\Shop\Pages\Application\Service\{ShopPageService, UrlRedirectService};
use App\Modules\Shop\Pages\Presentation\Web\{ShopContactAndLegalWebController, ShopPageWebController};
use App\Modules\Shop\Presentation\Service\{StorefrontRequestContextSynchronizer, StorefrontThemeModeResolver};
use App\Modules\Shop\Wishlist\Presentation\Web\ShopWishlistWebController;
use Closure;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface};

/** Domain route dispatcher routing storefront and CMS public requests to appropriate controllers. */
final readonly class ShopRouteDispatcher implements ModuleRouteDispatcherInterface
{
    private const string ROUTE_SHOP = '/shop';
    private const string ROUTE_SHOP_SLASH = '/shop/';
    private const string ROUTE_CHECKOUT_PLACE = '/checkout/place';
    private const string ROUTE_CONTACT_SUBMIT = '/contact/submit';
    private string $activeProfile;
    private ?MiddlewareInterface $csrfMiddleware;
    private ?ShopNewsletterRouteDispatcher $newsletterRouteDispatcher;
    private ?ShopSeoWebController $seoWebController;
    private ?UrlRedirectService $redirectService;
    private ?StorefrontRequestContextSynchronizer $contextSynchronizer;
    private ?ShopContactAndLegalWebController $contactAndLegalController;
    private ?ShopPrivacyRouteDispatcher $privacyRouteDispatcher;
    private ?ShopWishlistWebController $wishlistWebController;
    private ?ModuleRouteDispatcherInterface $extendedRouteDispatcher;
    private ?OnDemandStorefrontRouteInterceptor $onDemandInterceptor;
    private ShopApiRouteDispatcher $apiDispatcher;
    private ShopCustomerRouteDispatcher $customerRouteDispatcher;
    private CmsMenuRouteDispatcher $cmsMenuDispatcher;

    /** @param array<string, mixed> $options */
    public function __construct(
        private ShopCatalogWebController $catalogWebController, private ShopCartWebController $cartWebController,
        private ShopCheckoutWebController $checkoutWebController, private ShopPageWebController $pageWebController,
        private ShopPageService $pageService, private ResponseFactoryInterface $responseFactory, array $options = []
    ) {
        $csrf = $options['csrfMiddleware'] ?? null;
        $this->activeProfile = (string) ($options['activeProfile'] ?? '');
        $this->csrfMiddleware = $csrf instanceof MiddlewareInterface ? $csrf : null;
        $this->newsletterRouteDispatcher = $options['newsletterRouteDispatcher'] ?? null;
        $this->seoWebController = $options['seoWebController'] ?? null;
        $this->redirectService = $options['redirectService'] ?? null;
        $this->contextSynchronizer = $options['contextSynchronizer'] ?? null;
        $this->contactAndLegalController = $options['contactAndLegalController'] ?? null;
        $this->privacyRouteDispatcher = $options['privacyRouteDispatcher'] ?? null;
        $this->wishlistWebController = $options['wishlistWebController'] ?? null;
        $ext = $options['extendedRouteDispatcher'] ?? null;
        $this->extendedRouteDispatcher = $ext instanceof ModuleRouteDispatcherInterface ? $ext : null;
        $od = $options['onDemandInterceptor'] ?? null;
        $this->onDemandInterceptor = $od instanceof OnDemandStorefrontRouteInterceptor ? $od : null;
        $this->apiDispatcher = $options['apiDispatcher'] ?? new ShopApiRouteDispatcher(
            $responseFactory, $options['taxApiController'] ?? null, $options['customerAuthApiController'] ?? null,
            $options['customerAccountApiController'] ?? null, $options['orderPdfApiController'] ?? null,
            $options['chatApiController'] ?? null, $this->csrfMiddleware
        );
        $this->customerRouteDispatcher = $options['customerRouteDispatcher'] ?? new ShopCustomerRouteDispatcher(
            $options['customerAuthWebController'] ?? null, $options['customerAccountWebController'] ?? null,
            $options['customerAftersalesWebController'] ?? null, $this->csrfMiddleware,
            $options['customerPrivacyWebController'] ?? null, $options['customerPasswordResetWebController'] ?? null,
            $options['customerInquiriesWebController'] ?? null, $options['customerTicketsWebController'] ?? null,
            $options['customerEmailVerificationWebController'] ?? null
        );
        $catalogAdapter = $options['cmsCatalogProvider']
            ?? new ShopCmsCatalogAdapter($options['catalogService'] ?? null, $pageService);
        $this->cmsMenuDispatcher = $options['cmsMenuDispatcher'] ?? new CmsMenuRouteDispatcher(
            $pageWebController, $responseFactory, $options['menuRouter'] ?? null, $options['hierarchyRouter'] ?? null,
            $catalogAdapter,
            fn(MenuRouteNodeInterface $r, string $s, ServerRequestInterface $req): ?ResponseInterface =>
                $this->dispatchShopMenuTarget($r, $s, $req),
            self::ROUTE_SHOP
        );
    }

    public function canDispatch(string $path): bool
    {
        if (str_starts_with($path, '/api/v1/shop/')) {
            $excluded = '#^/api/v1/shop/(openapi\.json|system|cluster|server|engine|structure|about|audit'
                . '|auth/sso|auth/webauthn|user|access|profiles|settings|cron|mail|layout|search)(/|$)#';
            return !preg_match($excluded, $path);
        }
        $clean = ltrim($path, '/');
        $first = explode('/', $clean, 2)[0];
        if ($this->isExcludedFromShopDispatch($path, $first)) { return false; }
        $adminRoots = [
            'system', 'settings', 'modules', 'admin', 'logs', 'reports', 'customers', 'companies', 'contacts',
        ];
        return $this->isShopProfile()
            ? ($path === '/' || $clean === '' || !in_array($first, $adminRoots, true))
            : ($path === self::ROUTE_SHOP || str_starts_with($path, self::ROUTE_SHOP_SLASH));
    }

    private function isExcludedFromShopDispatch(string $path, string $first): bool
    {
        $nonStorefront = array_values(array_map(
            static fn($d): string => $d->name,
            array_filter(TierRegistry::all(), static fn($d): bool => !$d->hasCapability('storefront'))
        ));
        if ($path === '/.well-known/mcp.json'
            || in_array($first, ['install', 'health', 'api', 'docs', ...$nonStorefront], true)
        ) {
            return true;
        }
        if (!str_starts_with($path, self::ROUTE_SHOP_SLASH)) { return false; }
        $sub = substr($path, strlen(self::ROUTE_SHOP));
        return $sub === '/.well-known/mcp.json'
            || in_array(explode('/', ltrim($sub, '/'), 2)[0], ['api', 'docs'], true);
    }

    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        if (str_starts_with($path, '/api/v1/shop/')) {
            return $this->onDemandInterceptor?->interceptApi($path, $method, $request)
                ?? $this->apiDispatcher->dispatch($path, $request);
        }
        $redirect = $this->resolveCanonicalPathRedirect($path, $request);
        if ($redirect !== null) { return $redirect; }
        $norm = $this->normalizePath($path);
        $request = $this->contextSynchronizer?->synchronize($path, $norm, $request) ?? $request;
        $langTarget = $request->getAttribute('storefront_lang_redirect_target');
        $langRedirect = (is_string($langTarget) && SafeRedirectPathNormalizer::isSafe($langTarget))
            ? $this->responseFactory->createResponse(302)->withHeader('Location', $langTarget) : null;
        $shopPrefix = $this->isShopProfile() ? '' : self::ROUTE_SHOP;
        $fallbackLocale = StorefrontThemeModeResolver::resolveLanguageCode($request);
        $response = $langRedirect ?? $this->onDemandInterceptor?->interceptWeb($norm, $method, $request)
            ?? (($method === 'GET' || $method === 'HEAD')
                ? $this->cmsMenuDispatcher->dispatchDynamicRoute(
                    $norm, $path, $shopPrefix, $request, $fallbackLocale, 'Home'
                ) : null)
            ?? $this->extendedRouteDispatcher?->dispatch($norm, $request)
            ?? $this->dispatchCatalogWeb($norm, $method, $request)
            ?? (($method === 'GET' || $method === 'HEAD')
                && ($norm === '/account/wishlist' || $norm === '/account/wishlist/')
                ? $this->wishlistWebController?->index($request) : null)
            ?? $this->customerRouteDispatcher->dispatch($norm, $method, $request)
            ?? $this->privacyRouteDispatcher?->dispatch($norm, $method, $request)
            ?? $this->newsletterRouteDispatcher?->dispatch($norm, $method, $request)
            ?? $this->dispatchCartAndCheckout($norm, $method, $request)
            ?? $this->dispatchPageOrFallback($norm, $path, $shopPrefix, $request);
        return $this->contextSynchronizer !== null
            ? $this->contextSynchronizer->applyLocaleCookie($request, $response) : $response;
    }

    private function dispatchShopMenuTarget(
        MenuRouteNodeInterface $route, string $slug, ServerRequestInterface $req
    ): ?ResponseInterface {
        [$eid, $tid] = [$route->targetEntityId(), $route->templateId()];
        if (in_array($route->targetType(), ['shop_catalog', 'shop_category', 'category_view'], true)) {
            $catThrottle = $this->checkCatalogRateLimit($req);
            if ($catThrottle !== null) { return $catThrottle; }
        }
        return match ($route->targetType()) {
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

    private function resolveCanonicalPathRedirect(string $path, ServerRequestInterface $req): ?ResponseInterface
    {
        $isReadMethod = in_array(strtoupper($req->getMethod()), ['GET', 'HEAD'], true);
        if ($this->isShopProfile() && $isReadMethod) {
            $target = $this->resolveShopProfileRedirectTarget($path, $req->getUri()->getQuery());
            return $target !== null
                ? $this->responseFactory->createResponse(301)->withHeader('Location', $target) : null;
        }
        if ($path === self::ROUTE_SHOP_SLASH) {
            return $this->responseFactory->createResponse(301)->withHeader('Location', self::ROUTE_SHOP);
        }
        return (str_starts_with($path, self::ROUTE_SHOP_SLASH) && str_ends_with($path, '/'))
            ? $this->responseFactory->createResponse(301)->withHeader('Location', rtrim($path, '/')) : null;
    }

    private function resolveShopProfileRedirectTarget(string $path, string $qs): ?string
    {
        if ($path === self::ROUTE_SHOP || str_starts_with($path, self::ROUTE_SHOP_SLASH)) {
            $rest = trim(substr($path, strlen(self::ROUTE_SHOP)), '/');
            $base = '/' . $rest;
            if ($rest === '') {
                $base = '/';
            }
            if (!SafeRedirectPathNormalizer::isSafe($base)) { return '/'; }
            if ($qs !== '') {
                $base .= '?' . $qs;
            }
            return $base;
        }
        return ($path !== '/' && str_ends_with($path, '/')) ? rtrim($path, '/') : null;
    }

    private function dispatchCatalogWeb(string $norm, string $method, ServerRequestInterface $req): ?ResponseInterface
    {
        if ($norm === '/' || $norm === '') { return $this->catalogWebController->home($req); }
        if (str_starts_with($norm, '/p/')) { return $this->dispatchProductDetail($norm, $method, $req); }
        $searchLim = $this->resolveRateLimit('shop.search_rate_limit_per_minute', 60);
        $suggestLim = $this->resolveRateLimit('shop.search_suggest_rate_limit_per_minute', 120);
        return match ($norm) {
            '/products' => $this->checkCatalogRateLimit($req) ?? $this->catalogWebController->catalog($req),
            '/services' => $this->catalogWebController->services($req),
            '/categories' => $this->catalogWebController->categories($req),
            '/suppliers', '/brands' => $this->catalogWebController->suppliers($req),
            '/pages' => $this->pageWebController->categoryBlog($req, ''),
            '/featured' => $this->pageWebController->featuredArticles($req),
            '/search' => WebRouteRateLimiter::checkOrReject($req, $this->responseFactory, 'shop_search', $searchLim)
                ?? $this->pageWebController->search($req),
            '/search/suggest' => WebRouteRateLimiter::checkOrReject(
                $req, $this->responseFactory, 'shop_search_suggest', $suggestLim
            ) ?? $this->pageWebController->searchSuggest($req),
            '/robots.txt' => $this->seoWebController?->robots($req),
            '/sitemap.xml' => $this->seoWebController?->sitemap($req),
            '/blog/rss.xml', '/rss.xml' => $this->seoWebController?->blogFeed($req),
            '/feed.xml', '/google-shopping.xml' => $this->seoWebController?->feed($req),
            default => $this->dispatchPrefixedCatalogRoute($norm, $req),
        };
    }

    private function dispatchPrefixedCatalogRoute(string $norm, ServerRequestInterface $req): ?ResponseInterface
    {
        [$cat, $page] = [$this->catalogWebController, $this->pageWebController];
        return match (true) {
            str_starts_with($norm, '/category/') => $this->checkCatalogRateLimit($req)
                ?? $cat->category($req, substr($norm, 10)),
            str_starts_with($norm, '/service/') => $cat->service($req, substr($norm, 9)),
            str_starts_with($norm, '/blog/') => $page->categoryBlog($req, substr($norm, 6)),
            str_starts_with($norm, '/articles/') => $page->categoryList($req, substr($norm, 10)),
            str_starts_with($norm, '/supplier/') => $this->checkCatalogRateLimit($req)
                ?? $cat->supplier($req, substr($norm, 10)),
            str_starts_with($norm, '/brand/') => $this->checkCatalogRateLimit($req)
                ?? $cat->supplier($req, substr($norm, 7)),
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
        if ($method === 'POST') { return $this->dispatchProtectedPost($norm, $req); }
        $postOnlyRoutes = [
            '/cart/add', '/cart/update', '/cart/remove', self::ROUTE_CONTACT_SUBMIT, self::ROUTE_CHECKOUT_PLACE,
            '/checkout/recalculate', '/subscriptions/subscribe', '/newsletter/subscribe',
        ];
        return in_array($norm, $postOnlyRoutes, true)
            ? $this->responseFactory->createResponse(405)->withHeader('Allow', 'POST')
            : match ($norm) {
                '/cart' => $this->cartWebController->index($req),
                '/cart/restore' => $this->cartWebController->restore($req),
                '/checkout' => $this->checkoutWebController->index($req),
                default => null,
            };
    }

    private function dispatchProtectedPost(string $norm, ServerRequestInterface $request): ?ResponseInterface
    {
        $rateScopes = [
            self::ROUTE_CHECKOUT_PLACE => ['shop_checkout_place', 15],
            '/checkout/recalculate' => ['shop_checkout_recalc', 30],
            self::ROUTE_CONTACT_SUBMIT => ['shop_web_contact', 10],
        ];
        if (isset($rateScopes[$norm])) {
            [$scope, $limit] = $rateScopes[$norm];
            $throttled = WebRouteRateLimiter::checkOrReject($request, $this->responseFactory, $scope, $limit);
            if ($throttled !== null) { return $throttled; }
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
            self::ROUTE_CONTACT_SUBMIT => $contact !== null
                ? static fn(ServerRequestInterface $r) => $contact->submitContact($r) : null,
            default => null,
        };
        return $action !== null ? $this->withCsrf($request, $action) : null;
    }

    private function checkCatalogRateLimit(ServerRequestInterface $req): ?ResponseInterface
    {
        $limit = max(5, min(5000, (int) RuntimeSettingResolver::getFloat(
            'shop.catalog_rate_limit_per_minute', default: 120.0
        )));
        return WebRouteRateLimiter::checkOrReject($req, $this->responseFactory, 'shop_catalog_browse', $limit);
    }

    private function resolveRateLimit(string $settingKey, int $default): int
    {
        return max(5, min(5000, (int) RuntimeSettingResolver::getFloat($settingKey, default: (float) $default)));
    }

    /** @param Closure(ServerRequestInterface): ?ResponseInterface $action */
    private function withCsrf(ServerRequestInterface $request, Closure $action): ?ResponseInterface
    {
        if ($this->csrfMiddleware === null) { return ($action)($request); }
        return $this->csrfMiddleware->process($request, new class ($action, $this->responseFactory)
            implements RequestHandlerInterface {
            public function __construct(private readonly Closure $act, private readonly ResponseFactoryInterface $f) {}
            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return ($this->act)($req) ?? $this->f->createResponse(404);
            }
        });
    }

    private function dispatchPageOrFallback(
        string $norm, string $path, string $shopPrefix, ServerRequestInterface $req
    ): ?ResponseInterface {
        if (str_starts_with($norm, '/page/')) {
            $slug = substr($norm, 6);
            $res = $this->cmsMenuDispatcher->resolveAnchoredArticleRedirect($slug, $path, $shopPrefix, $req)
                ?? $this->pageWebController->show($req, $slug);
            return $res->getStatusCode() === 404 ? ($this->resolveConfiguredRedirect($path) ?? $res) : $res;
        }
        $cleanSlug = ltrim($norm, '/');
        if ($cleanSlug !== '' && !str_contains($cleanSlug, '/') && $this->pageService->getPageBySlug($cleanSlug)) {
            return $this->cmsMenuDispatcher->resolveAnchoredArticleRedirect($cleanSlug, $path, $shopPrefix, $req)
                ?? $this->pageWebController->show($req, $cleanSlug);
        }
        $inShop = $path === self::ROUTE_SHOP
            || str_starts_with($path, self::ROUTE_SHOP_SLASH) || $this->isShopProfile();
        return $this->resolveConfiguredRedirect($path) ?? ($inShop ? $this->pageWebController->notFound($req) : null);
    }

    private function resolveConfiguredRedirect(string $path): ?ResponseInterface
    {
        if ($this->redirectService === null) { return null; }
        $shopPrefixed = str_starts_with($path, self::ROUTE_SHOP_SLASH)
            ? $path : self::ROUTE_SHOP_SLASH . ltrim($path, '/');
        foreach (array_values(array_unique([$path, $shopPrefixed])) as $cand) {
            $rule = $this->redirectService->resolveRedirect($cand);
            if ($rule !== null && SafeRedirectPathNormalizer::isSafe($rule['new_url'])) {
                return $this->responseFactory->createResponse($rule['status_code'])
                    ->withHeader('Location', $rule['new_url']);
            }
        }
        $this->redirectService->recordNotFoundHit($path);
        return null;
    }
    private function isShopProfile(): bool
    {
        return $this->activeProfile === 'shop'
            || (defined('AMMONLY_APP_PROFILE') && constant('AMMONLY_APP_PROFILE') === 'shop')
            || ($_SERVER['AMMONLY_APP_PROFILE'] ?? ($_ENV['AMMONLY_APP_PROFILE'] ?? '')) === 'shop';
    }
    private function normalizePath(string $path): string
    {
        if ($path === self::ROUTE_SHOP || $path === self::ROUTE_SHOP_SLASH) { return '/'; }
        return str_starts_with($path, self::ROUTE_SHOP_SLASH) ? substr($path, 5) : $path;
    }
}
