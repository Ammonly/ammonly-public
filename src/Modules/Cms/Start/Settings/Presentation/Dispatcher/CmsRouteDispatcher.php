<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');
use App\Core\Bootstrap\Dispatcher\ModuleRouteDispatcherInterface;
use App\Core\Cms\{Domain\Contract\MenuRouteNodeInterface, Presentation\Dispatcher\CmsMenuRouteDispatcher};
use App\Core\Security\Http\{SafeRedirectPathNormalizer, WebRouteRateLimiter};
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\{Domain\Model\AppTier, Domain\Service\TierRegistry};
use App\Modules\Cms\Ecommerce\Cart\Presentation\Web\CmsCartWebController;
use App\Modules\Cms\Ecommerce\Catalog\Presentation\Web\{CmsCatalogWebController, CmsSeoWebController};
use App\Modules\Cms\Ecommerce\{
    Checkout\Presentation\Web\CmsCheckoutWebController, Wishlist\Presentation\Web\CmsWishlistWebController
};
use App\Modules\Cms\Start\Pages\Application\Service\{CmsPageService, UrlRedirectService};
use App\Modules\Cms\Start\Pages\Presentation\Web\{CmsContactAndLegalWebController, CmsPageWebController};
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Start\Settings\Infrastructure\Adapter\CmsCatalogAdapter;
use App\Modules\Cms\Start\Settings\Presentation\Service\{
    CmsRequestContextSynchronizer, CmsThemeModeResolver
};
use Closure;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface};

/** Domain route dispatcher routing storefront and CMS public requests to appropriate controllers. */
final readonly class CmsRouteDispatcher implements ModuleRouteDispatcherInterface
{
    private const string ROUTE_SHOP = '/cms';
    private const string ROUTE_SHOP_SLASH = '/cms/';
    private const string API_CMS_PREFIX = '/api/v1/cms/';
    private const string ROUTE_CHECKOUT_PLACE = '/checkout/place';
    private const string ROUTE_CONTACT_SUBMIT = '/contact/submit';
    private string $activeProfile;
    private ?MiddlewareInterface $csrfMiddleware;
    private ?CmsNewsletterRouteDispatcher $newsletterRouteDispatcher;
    private ?CmsSeoWebController $seoWebController;
    private ?UrlRedirectService $redirectService;
    private ?CmsRequestContextSynchronizer $contextSynchronizer;
    private ?CmsContactAndLegalWebController $contactAndLegalController;
    private ?CmsPrivacyRouteDispatcher $privacyRouteDispatcher;
    private ?CmsWishlistWebController $wishlistWebController;
    private ?ModuleRouteDispatcherInterface $extendedRouteDispatcher;
    private ?OnDemandCmsRouteInterceptor $onDemandInterceptor;
    private CmsApiRouteDispatcher $apiDispatcher;
    private CmsCustomerRouteDispatcher $customerRouteDispatcher;
    private CmsMenuRouteDispatcher $cmsMenuDispatcher;

    /** @param array<string, mixed> $options */
    public function __construct(
        private CmsCatalogWebController $catalogWebController, private CmsCartWebController $cartWebController,
        private CmsCheckoutWebController $checkoutWebController, private CmsPageWebController $pageWebController,
        private CmsPageService $pageService, private ResponseFactoryInterface $responseFactory, array $options = []
    ) {
        [$o, $this->activeProfile] = [$options, (string) ($options['activeProfile'] ?? '')];
        $this->csrfMiddleware = ($o['csrfMiddleware'] ?? null) instanceof MiddlewareInterface
            ? $o['csrfMiddleware'] : null;
        [$this->newsletterRouteDispatcher, $this->seoWebController, $this->redirectService] = [
            $o['newsletterRouteDispatcher'] ?? null, $o['seoWebController'] ?? null, $o['redirectService'] ?? null,
        ];
        [$this->contextSynchronizer, $this->contactAndLegalController, $this->privacyRouteDispatcher] = [
            $o['contextSynchronizer'] ?? null, $o['contactAndLegalController'] ?? null,
            $o['privacyRouteDispatcher'] ?? null,
        ];
        $this->wishlistWebController = $o['wishlistWebController'] ?? null;
        $ext = $o['extendedRouteDispatcher'] ?? null;
        $this->extendedRouteDispatcher = $ext instanceof ModuleRouteDispatcherInterface ? $ext : null;
        $this->onDemandInterceptor = ($o['onDemandInterceptor'] ?? null) instanceof OnDemandCmsRouteInterceptor
            ? $o['onDemandInterceptor'] : null;
        $this->apiDispatcher = $o['apiDispatcher'] ?? new CmsApiRouteDispatcher(
            $responseFactory, $o['taxApiController'] ?? null, $o['customerAuthApiController'] ?? null,
            $o['customerAccountApiController'] ?? null, $o['orderPdfApiController'] ?? null,
            $o['chatApiController'] ?? null, $this->csrfMiddleware
        );
        $this->customerRouteDispatcher = $o['customerRouteDispatcher'] ?? new CmsCustomerRouteDispatcher(
            $o['customerAuthWebController'] ?? null, $o['customerAccountWebController'] ?? null,
            $o['customerAftersalesWebController'] ?? null, $this->csrfMiddleware,
            $o['customerPrivacyWebController'] ?? null, $o['customerPasswordResetWebController'] ?? null,
            $o['customerInquiriesWebController'] ?? null, $o['customerTicketsWebController'] ?? null,
            $o['customerEmailVerificationWebController'] ?? null
        );
        $catAdapter = $o['cmsCatalogProvider'] ?? new CmsCatalogAdapter($o['catalogService'] ?? null, $pageService);
        $this->cmsMenuDispatcher = $o['cmsMenuDispatcher'] ?? new CmsMenuRouteDispatcher(
            $pageWebController, $responseFactory, $o['menuRouter'] ?? null, $o['hierarchyRouter'] ?? null,
            $catAdapter, fn(MenuRouteNodeInterface $r, string $s, ServerRequestInterface $req): ?ResponseInterface =>
                $this->dispatchShopMenuTarget($r, $s, $req), self::ROUTE_SHOP
        );
    }

    public function canDispatch(string $path): bool
    {
        if ($this->isStorefrontApiPath($path)) {
            $excluded = '#^/api/v1/(?:shop|cms)/(openapi\.json|system|cluster|server|engine|structure|about|audit'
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
            : ($this->detectMountPrefix($path) !== '');
    }
    private function isStorefrontApiPath(string $path): bool { return str_starts_with($path, self::API_CMS_PREFIX); }

    private function isExcludedFromShopDispatch(string $path, string $first): bool
    {
        $nonCms = array_values(array_map(static fn($d): string => $d->name, array_filter(
            TierRegistry::all(), static fn($d): bool => !$d->hasCapability('cms')
        )));
        $sys = ['install', 'health', 'api', 'docs', ...$nonCms];
        if ($path === '/.well-known/mcp.json' || in_array($first, $sys, true)) { return true; }
        $pfx = $this->detectMountPrefix($path);
        $sub = ($pfx !== '' && strlen($path) > strlen($pfx)) ? substr($path, strlen($pfx)) : '';
        return $sub !== '' && ($sub === '/.well-known/mcp.json'
            || in_array(explode('/', ltrim($sub, '/'), 2)[0], ['api', 'docs'], true));
    }

    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        if ($this->isStorefrontApiPath($path)) {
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
        $isRead = $method === 'GET' || $method === 'HEAD';
        $locale = CmsThemeModeResolver::resolveLanguageCode($request);
        $response = $langRedirect ?? $this->onDemandInterceptor?->interceptWeb($norm, $method, $request)
            ?? ($isRead ? $this->cmsMenuDispatcher->dispatchDynamicRoute(
                $norm, $path, $shopPrefix, $request, $locale, 'Home'
            ) : null)
            ?? $this->extendedRouteDispatcher?->dispatch($norm, $request)
            ?? $this->dispatchCatalogWeb($norm, $method, $request)
            ?? ($isRead && ($norm === '/account/wishlist' || $norm === '/account/wishlist/')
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
        if (in_array($route->targetType(), ['cms_catalog', 'cms_category', 'category_view'], true)) {
            $catThrottle = $this->checkCatalogRateLimit($req);
            if ($catThrottle !== null) { return $catThrottle; }
        }
        return match ($route->targetType()) {
            'cms_home' => $this->catalogWebController->home($req, $tid),
            'cms_catalog' => $this->catalogWebController->catalog($req, $tid),
            'cms_categories' => $this->catalogWebController->categories($req),
            'cms_suppliers' => $this->catalogWebController->suppliers($req),
            'cms_category', 'category_view' => $this->catalogWebController->category($req, $slug, $eid, $tid),
            'cms_product' => $this->catalogWebController->product($req, $slug, $eid, $tid),
            'cms_services' => $this->catalogWebController->services($req, $tid),
            'cms_cart' => $this->cartWebController->index($req),
            'cms_checkout' => $this->checkoutWebController->index($req),
            default => null,
        };
    }

    private function resolveCanonicalPathRedirect(string $path, ServerRequestInterface $req): ?ResponseInterface
    {
        if ($this->isShopProfile() && in_array(strtoupper($req->getMethod()), ['GET', 'HEAD'], true)) {
            $t = $this->resolveShopProfileRedirectTarget($path, $req->getUri()->getQuery());
            return $t !== null ? $this->responseFactory->createResponse(301)->withHeader('Location', $t) : null;
        }
        if ($path === self::ROUTE_SHOP_SLASH) {
            return $this->responseFactory->createResponse(301)->withHeader('Location', self::ROUTE_SHOP);
        }
        return (str_starts_with($path, self::ROUTE_SHOP_SLASH) && str_ends_with($path, '/'))
            ? $this->responseFactory->createResponse(301)->withHeader('Location', rtrim($path, '/')) : null;
    }
    private function resolveShopProfileRedirectTarget(string $path, string $qs): ?string
    {
        $pfx = $this->detectMountPrefix($path);
        if ($pfx === '') {
            return ($path !== '/' && str_ends_with($path, '/')) ? rtrim($path, '/') : null;
        }
        $rest = trim(substr($path, strlen($pfx)), '/');
        $base = '/' . $rest;
        if ($rest === '' || !SafeRedirectPathNormalizer::isSafe($base)) { return '/'; }
        if ($qs !== '') { $base .= '?' . $qs; }
        return $base;
    }
    private function detectMountPrefix(string $path): string
    {
        $hit = array_find(TierRegistry::all(), static fn($d): bool =>
            $d->hasCapability('cms') && ($path === $d->route || str_starts_with($path, $d->route . '/'))
        );
        if ($hit !== null) { return $hit->route; }
        return ($path === self::ROUTE_SHOP || str_starts_with($path, self::ROUTE_SHOP_SLASH)) ? self::ROUTE_SHOP : '';
    }
    private function dispatchCatalogWeb(string $norm, string $method, ServerRequestInterface $req): ?ResponseInterface
    {
        if ($norm === '/' || $norm === '') { return $this->catalogWebController->home($req); }
        if (str_starts_with($norm, '/p/')) { return $this->dispatchProductDetail($norm, $method, $req); }
        $sLim = $this->resolveRateLimit('cms.search_rate_limit_per_minute', 60);
        $sgLim = $this->resolveRateLimit('cms.search_suggest_rate_limit_per_minute', 120);
        return match ($norm) {
            '/products' => $this->checkCatalogRateLimit($req) ?? $this->catalogWebController->catalog($req),
            '/services' => $this->catalogWebController->services($req),
            '/categories' => $this->catalogWebController->categories($req),
            '/suppliers', '/brands' => $this->catalogWebController->suppliers($req),
            '/pages' => $this->pageWebController->categoryBlog($req, ''),
            '/featured' => $this->pageWebController->featuredArticles($req),
            '/search' => WebRouteRateLimiter::checkOrReject($req, $this->responseFactory, 'shop_search', $sLim)
                ?? $this->pageWebController->search($req),
            '/search/suggest' => WebRouteRateLimiter::checkOrReject(
                $req, $this->responseFactory, 'shop_search_suggest', $sgLim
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
        [$cat, $page, $legal] = [
            $this->catalogWebController, $this->pageWebController, $this->contactAndLegalController,
        ];
        $lim = fn(): ?ResponseInterface => $this->checkCatalogRateLimit($req);
        return match (true) {
            str_starts_with($norm, '/category/') => $lim() ?? $cat->category($req, substr($norm, 10)),
            str_starts_with($norm, '/service/') => $cat->service($req, substr($norm, 9)),
            str_starts_with($norm, '/blog/') => $page->categoryBlog($req, substr($norm, 6)),
            str_starts_with($norm, '/articles/') => $page->categoryList($req, substr($norm, 10)),
            str_starts_with($norm, '/supplier/') => $lim() ?? $cat->supplier($req, substr($norm, 10)),
            str_starts_with($norm, '/brand/') => $lim() ?? $cat->supplier($req, substr($norm, 7)),
            str_starts_with($norm, '/legal/') => $legal?->legalModal($req, substr($norm, 7)),
            str_starts_with($norm, '/legal-modal/') => $legal?->legalModal($req, substr($norm, 13)),
            default => null,
        };
    }
    private function dispatchProductDetail(string $norm, string $method, ServerRequestInterface $req): ResponseInterface
    {
        $slugAct = substr($norm, 3);
        if (str_ends_with($slugAct, '/review') && $method === 'POST') {
            [$slug, $cat] = [substr($slugAct, 0, -7), $this->catalogWebController];
            return WebRouteRateLimiter::checkOrReject($req, $this->responseFactory, 'shop_product_review', 10)
                ?? $this->withCsrf($req, static fn(ServerRequestInterface $r) => $cat->submitReview($r, $slug))
                ?? $this->responseFactory->createResponse(404);
        }
        return $this->catalogWebController->product($req, $slugAct);
    }
    private function dispatchCartAndCheckout(
        string $norm, string $method, ServerRequestInterface $req
    ): ?ResponseInterface {
        if (str_starts_with($norm, '/order/confirmation/')) {
            return $this->checkoutWebController->confirmation($req, urldecode(substr($norm, 20)));
        }
        if ($method === 'POST') { return $this->dispatchProtectedPost($norm, $req); }
        $postOnly = [
            '/cart/add', '/cart/update', '/cart/remove', self::ROUTE_CONTACT_SUBMIT, self::ROUTE_CHECKOUT_PLACE,
            '/checkout/recalculate', '/subscriptions/subscribe', '/newsletter/subscribe',
        ];
        return in_array($norm, $postOnly, true)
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
        [$cart, $checkout, $contact] = [
            $this->cartWebController, $this->checkoutWebController, $this->contactAndLegalController,
        ];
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
        $lim = $this->resolveRateLimit('cms.catalog_rate_limit_per_minute', 120);
        return WebRouteRateLimiter::checkOrReject($req, $this->responseFactory, 'shop_catalog_browse', $lim);
    }
    private function resolveRateLimit(string $key, int $def): int
    {
        return max(5, min(5000, (int) RuntimeSettingResolver::getFloat($key, default: (float) $def)));
    }
    /** @param Closure(ServerRequestInterface): ?ResponseInterface $action */
    private function withCsrf(ServerRequestInterface $request, Closure $action): ?ResponseInterface
    {
        return $this->csrfMiddleware === null ? ($action)($request) : $this->csrfMiddleware->process(
            $request,
            new class ($action, $this->responseFactory) implements RequestHandlerInterface {
                public function __construct(private readonly Closure $a, private readonly ResponseFactoryInterface $f)
                {}
                public function handle(ServerRequestInterface $r): ResponseInterface
                {
                    return ($this->a)($r) ?? $this->f->createResponse(404);
                }
            }
        );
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
        $inShop = $this->detectMountPrefix($path) !== '' || $this->isShopProfile();
        return $this->resolveConfiguredRedirect($path) ?? ($inShop ? $this->pageWebController->notFound($req) : null);
    }
    private function resolveConfiguredRedirect(string $path): ?ResponseInterface
    {
        if ($this->redirectService === null) { return null; }
        $shopPfx = str_starts_with($path, self::ROUTE_SHOP_SLASH) ? $path : self::ROUTE_SHOP_SLASH . ltrim($path, '/');
        foreach (array_values(array_unique([$path, $shopPfx])) as $cand) {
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
        $env = (string) ($_SERVER['AMMONLY_APP_PROFILE'] ?? ($_ENV['AMMONLY_APP_PROFILE'] ?? ''));
        $const = defined('AMMONLY_APP_PROFILE') ? (string) constant('AMMONLY_APP_PROFILE') : '';
        return array_any([$this->activeProfile, $env, $const], static fn(string $c): bool =>
            trim($c) !== '' && CmsTierContext::isCmsCapable(AppTier::tryFromProfile(trim($c)))
        );
    }
    private function normalizePath(string $path): string
    {
        $pfx = $this->detectMountPrefix($path);
        $sub = $pfx !== '' ? substr($path, strlen($pfx)) : $path;
        return ($pfx !== '' && ($sub === '' || $sub === '/')) ? '/' : $sub;
    }
}
