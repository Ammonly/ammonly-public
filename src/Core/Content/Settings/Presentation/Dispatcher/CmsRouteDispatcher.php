<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Settings\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');
use Closure;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface};
use App\Core\{
    Bootstrap\Dispatcher\ModuleRouteDispatcherInterface, Commerce\Cart\Presentation\Web\CmsCartWebController,
    Commerce\Catalog\Presentation\Web\CmsCatalogWebController, Commerce\Catalog\Presentation\Web\CmsSeoWebController,
    Commerce\Checkout\Presentation\Web\CmsCheckoutWebController,
    Commerce\Wishlist\Presentation\Web\CmsWishlistWebController,
    Content\Domain\Contract\MenuRouteNodeInterface, Content\Pages\Application\Service\CmsPageService,
    Content\Pages\Application\Service\UrlRedirectService,
    Content\Pages\Presentation\Web\CmsContactAndLegalWebController,
    Content\Pages\Presentation\Web\CmsPageWebController, Content\Presentation\Dispatcher\CmsMenuRouteDispatcher,
    Content\Settings\Infrastructure\Adapter\CmsCatalogAdapter,
    Content\Settings\Presentation\Service\CmsRequestContextSynchronizer,
    Content\Settings\Presentation\Service\CmsThemeModeResolver,
    Security\Http\SafeRedirectPathNormalizer, Security\Http\WebRouteRateLimiter,
    Settings\Infrastructure\Service\RuntimeSettingResolver,
    Sync\Vault\Presentation\Interceptor\OnDemandTierRouteInterceptor,
    Theme\Application\Service\ThemeRenderFallbackService, Tier\Application\Service\ActiveTierContext,
    Tier\Domain\Model\AppTier, Tier\Domain\Model\TierCapability, Tier\Domain\Service\TierRegistry,
};

/** Domain route dispatcher routing multi-tier content, portal, and commerce requests. */
final readonly class CmsRouteDispatcher implements ModuleRouteDispatcherInterface
{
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
    private ?OnDemandTierRouteInterceptor $onDemandInterceptor;
    private ThemeRenderFallbackService $themeFallback;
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
        [$csrf, $ext, $vault, $fb] = [
            $o['csrfMiddleware'] ?? null, $o['extendedRouteDispatcher'] ?? null,
            $o['onDemandInterceptor'] ?? null, $o['themeFallback'] ?? null,
        ];
        $this->csrfMiddleware = $csrf instanceof MiddlewareInterface ? $csrf : null;
        [$this->newsletterRouteDispatcher, $this->seoWebController, $this->redirectService] = [
            $o['newsletterRouteDispatcher'] ?? null, $o['seoWebController'] ?? null, $o['redirectService'] ?? null,
        ];
        [$this->contextSynchronizer, $this->contactAndLegalController, $this->privacyRouteDispatcher,
            $this->wishlistWebController] = [
            $o['contextSynchronizer'] ?? null, $o['contactAndLegalController'] ?? null,
            $o['privacyRouteDispatcher'] ?? null, $o['wishlistWebController'] ?? null,
        ];
        $this->extendedRouteDispatcher = $ext instanceof ModuleRouteDispatcherInterface ? $ext : null;
        $this->onDemandInterceptor = $vault instanceof OnDemandTierRouteInterceptor ? $vault : null;
        $this->themeFallback = $fb instanceof ThemeRenderFallbackService
            ? $fb : new ThemeRenderFallbackService($o['twig'] ?? null, $o['session'] ?? null);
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
                $this->dispatchShopMenuTarget($r, $s, $req), ActiveTierContext::tier()->route()
        );
    }

    public function canDispatch(string $path): bool
    {
        if ($this->isStorefrontApiPath($path)) {
            $excluded = '#^/api/v1/[A-Za-z0-9_-]+/(openapi\.json|system|cluster|server|engine|structure|about|audit'
                . '|auth/sso|auth/webauthn|user|access|profiles|settings|cron|mail|layout|search)(/|$)#';
            return !preg_match($excluded, $path);
        }
        $clean = ltrim($path, '/');
        $first = explode('/', $clean, 2)[0];
        if ($this->isExcludedFromShopDispatch($path, $first)) { return false; }
        $roots = ['system', 'settings', 'modules', 'admin', 'logs', 'reports', 'customers', 'companies', 'contacts'];
        return $this->isShopProfile()
            ? ($path === '/' || $clean === '' || !in_array($first, $roots, true))
            : ($this->detectMountPrefix($path) !== '');
    }
    private function isStorefrontApiPath(string $path): bool
    {
        return str_starts_with($path, '/api/v1/cms/') || array_any(TierRegistry::all(), static fn($d): bool =>
            TierCapability::hasAnyWebFeature($d) && str_starts_with($path, '/api/v1/' . $d->folderName . '/')
        );
    }
    private function isExcludedFromShopDispatch(string $path, string $first): bool
    {
        $nonWeb = array_values(array_map(static fn($d): string => $d->name, array_filter(
            TierRegistry::all(), static fn($d): bool => !TierCapability::hasAnyWebFeature($d)
        )));
        $sys = ['install', 'health', 'api', 'docs', ...$nonWeb];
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
        return $this->themeFallback->executeWithFallback(
            $request, fn(ServerRequestInterface $req): ?ResponseInterface =>
                $this->dispatchStorefrontWeb($path, $norm, $method, $req)
        );
    }
    private function dispatchStorefrontWeb(
        string $path, string $norm, string $method, ServerRequestInterface $request
    ): ?ResponseInterface {
        $request = $this->contextSynchronizer?->synchronize($path, $norm, $request) ?? $request;
        $langTarget = $request->getAttribute('storefront_lang_redirect_target');
        $langRedirect = (is_string($langTarget) && SafeRedirectPathNormalizer::isSafe($langTarget))
            ? $this->responseFactory->createResponse(302)->withHeader('Location', $langTarget) : null;
        $mountPfx = $this->detectMountPrefix($path) ?: ActiveTierContext::tier()->route();
        $shopPrefix = $this->isShopProfile() ? '' : $mountPfx;
        $isRead = $method === 'GET' || $method === 'HEAD';
        $locale = CmsThemeModeResolver::resolveLanguageCode($request);
        $hasPortal = ActiveTierContext::hasCapability(TierCapability::SelfServicePortal)
            || ActiveTierContext::hasCapability(TierCapability::PublicRegistration);
        $menuRes = $isRead
            ? $this->cmsMenuDispatcher->dispatchDynamicRoute($norm, $path, $shopPrefix, $request, $locale, 'Home')
            : null;
        $wishRes = ($hasPortal && $isRead && ($norm === '/account/wishlist' || $norm === '/account/wishlist/'))
            ? $this->wishlistWebController?->index($request) : null;
        $response = $langRedirect ?? $this->onDemandInterceptor?->interceptWeb($norm, $method, $request)
            ?? $menuRes ?? $this->extendedRouteDispatcher?->dispatch($norm, $request)
            ?? $this->dispatchCatalogWeb($norm, $method, $request) ?? $wishRes
            ?? ($hasPortal ? $this->customerRouteDispatcher->dispatch($norm, $method, $request) : null)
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
        $m = $this->detectMountPrefix($path);
        $strip = $m !== '' && ($path === $m . '/' || (str_starts_with($path, $m . '/') && str_ends_with($path, '/')));
        return $strip ? $this->responseFactory->createResponse(301)->withHeader('Location', rtrim($path, '/')) : null;
    }
    private function resolveShopProfileRedirectTarget(string $path, string $qs): ?string
    {
        $pfx = $this->detectMountPrefix($path);
        if ($pfx === '') { return ($path !== '/' && str_ends_with($path, '/')) ? rtrim($path, '/') : null; }
        $rest = trim(substr($path, strlen($pfx)), '/');
        $base = '/' . $rest;
        if ($rest === '' || !SafeRedirectPathNormalizer::isSafe($base)) { return '/'; }
        if ($qs !== '') { $base .= '?' . $qs; }
        return $base;
    }
    private function detectMountPrefix(string $path): string
    {
        $hit = array_find(TierRegistry::all(), static fn($d): bool =>
            !$d->hasCapability('panel') && !$d->hasCapability('workspace')
            && TierCapability::hasAnyWebFeature($d) && ($path === $d->route || str_starts_with($path, $d->route . '/'))
        );
        return $hit !== null ? $hit->route : '';
    }
    private function dispatchCatalogWeb(string $norm, string $method, ServerRequestInterface $req): ?ResponseInterface
    {
        $hasShop = ActiveTierContext::hasCapability(TierCapability::CommerceStorefront);
        $shopOnly = [
            '/products', '/services', '/categories', '/suppliers', '/brands', '/feed.xml', '/google-shopping.xml',
        ];
        if (!$hasShop && (in_array($norm, $shopOnly, true) || str_starts_with($norm, '/p/'))) { return null; }
        if ($norm === '/' || $norm === '') {
            $accUrl = ActiveTierContext::baseUri() . '/account';
            return $hasShop ? $this->catalogWebController->home($req)
                : $this->responseFactory->createResponse(302)->withHeader('Location', $accUrl);
        }
        $sLim = $this->resolveRateLimit('cms.search_rate_limit_per_minute', 60);
        $sgLim = $this->resolveRateLimit('cms.search_suggest_rate_limit_per_minute', 120);
        return str_starts_with($norm, '/p/') ? $this->dispatchProductDetail($norm, $method, $req) : match ($norm) {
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
        $hasShop = ActiveTierContext::hasCapability(TierCapability::CommerceStorefront);
        [$cat, $page, $legal] = [
            $this->catalogWebController, $this->pageWebController, $this->contactAndLegalController,
        ];
        $lim = fn(): ?ResponseInterface => $this->checkCatalogRateLimit($req);
        return match (true) {
            $hasShop && str_starts_with($norm, '/category/') => $lim() ?? $cat->category($req, substr($norm, 10)),
            $hasShop && str_starts_with($norm, '/service/') => $cat->service($req, substr($norm, 9)),
            str_starts_with($norm, '/blog/') => $page->categoryBlog($req, substr($norm, 6)),
            str_starts_with($norm, '/articles/') => $page->categoryList($req, substr($norm, 10)),
            $hasShop && str_starts_with($norm, '/supplier/') => $lim() ?? $cat->supplier($req, substr($norm, 10)),
            $hasShop && str_starts_with($norm, '/brand/') => $lim() ?? $cat->supplier($req, substr($norm, 7)),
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
        $hasCommerce = ActiveTierContext::hasCapability(TierCapability::CommerceStorefront);
        if (!$hasCommerce && $norm !== self::ROUTE_CONTACT_SUBMIT) { return null; }
        if ($method === 'POST') { return $this->dispatchProtectedPost($norm, $req); }
        $posts = [
            '/cart/add', '/cart/update', '/cart/remove', self::ROUTE_CONTACT_SUBMIT, self::ROUTE_CHECKOUT_PLACE,
            '/checkout/recalculate', '/subscriptions/subscribe', '/newsletter/subscribe',
        ];
        return match (true) {
            str_starts_with($norm, '/order/confirmation/')
                => $this->checkoutWebController->confirmation($req, urldecode(substr($norm, 20))),
            in_array($norm, $posts, true) => $this->responseFactory->createResponse(405)->withHeader('Allow', 'POST'),
            $norm === '/cart' => $this->cartWebController->index($req),
            $norm === '/cart/restore' => $this->cartWebController->restore($req),
            $norm === '/checkout' => $this->checkoutWebController->index($req),
            default => null,
        };
    }
    private function dispatchProtectedPost(string $norm, ServerRequestInterface $request): ?ResponseInterface
    {
        $scopes = [
            self::ROUTE_CHECKOUT_PLACE => ['shop_checkout_place', 15],
            '/checkout/recalculate' => ['shop_checkout_recalc', 30],
            self::ROUTE_CONTACT_SUBMIT => ['shop_web_contact', 10],
        ];
        if (isset($scopes[$norm])) {
            $throttled = WebRouteRateLimiter::checkOrReject($request, $this->responseFactory, ...$scopes[$norm]);
            if ($throttled !== null) { return $throttled; }
        }
        $cnt = $this->contactAndLegalController;
        $action = match ($norm) {
            '/cart/add' => fn(ServerRequestInterface $r) => $this->cartWebController->add($r),
            '/cart/update' => fn(ServerRequestInterface $r) => $this->cartWebController->update($r),
            '/cart/remove' => fn(ServerRequestInterface $r) => $this->cartWebController->remove($r),
            self::ROUTE_CHECKOUT_PLACE => fn(ServerRequestInterface $r) => $this->checkoutWebController->placeOrder($r),
            '/checkout/recalculate' => fn(ServerRequestInterface $r) => $this->checkoutWebController->recalculate($r),
            self::ROUTE_CONTACT_SUBMIT => $cnt !== null
                ? static fn(ServerRequestInterface $r) => $cnt->submitContact($r) : null,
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
            $request, new class ($action, $this->responseFactory) implements RequestHandlerInterface {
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
        string $norm, string $path, string $shopPfx, ServerRequestInterface $req
    ): ?ResponseInterface {
        if (str_starts_with($norm, '/page/')) {
            $slug = substr($norm, 6);
            $res = $this->cmsMenuDispatcher->resolveAnchoredArticleRedirect($slug, $path, $shopPfx, $req)
                ?? $this->pageWebController->show($req, $slug);
            return $res->getStatusCode() === 404 ? ($this->resolveConfiguredRedirect($path) ?? $res) : $res;
        }
        $clean = ltrim($norm, '/');
        if ($clean !== '' && !str_contains($clean, '/') && $this->pageService->getPageBySlug($clean)) {
            return $this->cmsMenuDispatcher->resolveAnchoredArticleRedirect($clean, $path, $shopPfx, $req)
                ?? $this->pageWebController->show($req, $clean);
        }
        $inShop = $this->detectMountPrefix($path) !== '' || $this->isShopProfile();
        return $this->resolveConfiguredRedirect($path) ?? ($inShop ? $this->pageWebController->notFound($req) : null);
    }
    private function resolveConfiguredRedirect(string $path): ?ResponseInterface
    {
        if ($this->redirectService === null) { return null; }
        $mountSlash = rtrim(ActiveTierContext::tier()->route(), '/') . '/';
        $prefixed = str_starts_with($path, $mountSlash) ? $path : $mountSlash . ltrim($path, '/');
        foreach (array_values(array_unique([$path, $prefixed])) as $cand) {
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
            trim($c) !== '' && ActiveTierContext::isFeatureCapable(AppTier::tryFromProfile(trim($c)))
        );
    }
    private function normalizePath(string $path): string
    {
        $pfx = $this->detectMountPrefix($path);
        $sub = $pfx !== '' ? substr($path, strlen($pfx)) : $path;
        return ($pfx !== '' && ($sub === '' || $sub === '/')) ? '/' : $sub;
    }
}
