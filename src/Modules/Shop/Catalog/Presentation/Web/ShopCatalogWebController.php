<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\{
    Cms\Application\Service\CategoryHierarchyRouter, Security\Http\ClientIpResolver,
    Security\Tier\Policy\StorefrontViewAccessPolicy, Template\Application\Service\ViewTemplateResolverService
};
use App\Modules\Shop\{
    Cart\Application\Service\ShopCartService, Catalog\Domain\Model\Category,
    Catalog\Presentation\Service\ShopCatalogLocalizationPresenter, Chat\Application\Service\ShopProductChatService,
    Customer\Application\Service\ShopCustomerAccountService, Customer\Application\Service\ShopCustomerSessionManager,
    Pages\Application\Service\ShopPageService, Pages\Application\Service\UrlRedirectService,
    Reviews\Application\DTO\ShopReviewFormRequestDto, Reviews\Application\Service\ShopProductReviewService
};
use App\Modules\Shop\Catalog\Application\Service\{
    SchemaOrgAndHreflangBuilder, ShopCatalogCategoryFilter, ShopCatalogListingEnricher, ShopCatalogQueryFilterService,
    ShopCatalogService, ShopGpsrComplianceService, ShopOmnibusPriceService, ShopPdpMerchandisingService,
    ShopProductComparisonService, ShopProductDetailViewBuilder
};
use App\Modules\Shop\Presentation\Service\{
    StorefrontBaseUrlResolver, StorefrontMultilingualRouteService,
    StorefrontThemeModeResolver, StorefrontWebContextHelper
};
use App\Shared\Infrastructure\{Http\ApiResponseTrait, Validation\RequestValidationService};
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/** Web controller serving public storefront catalog, category navigation, service, and product detail pages. */
final readonly class ShopCatalogWebController
{
    use ApiResponseTrait;

    private const string FLASH_REVIEW_ERROR = 'shop_review_error';
    private const string FLASH_REVIEW_SUCCESS = 'shop_review_success';
    private ShopCatalogQueryFilterService $filterService;
    private StorefrontViewAccessPolicy $viewAccessPolicy;
    private ShopProductDetailViewBuilder $pdpViewBuilder;
    private RequestValidationService $validationService;
    private ShopCatalogLocalizationPresenter $localizationPresenter;

    public function __construct(
        private ShopCatalogService $catalogService, private ShopCartService $cartService,
        private TwigEnvironment $twig, private ResponseFactoryInterface $responseFactory,
        private ?ShopOmnibusPriceService $omnibusService = null,
        private ?ShopProductReviewService $reviewService = null,
        private ?ShopCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null, private ?ShopProductChatService $chatService = null,
        private ?ShopCustomerAccountService $customerService = null,
        private ?ViewTemplateResolverService $templateResolver = null,
        private ?SchemaOrgAndHreflangBuilder $seoBuilder = null, ?ShopCatalogQueryFilterService $filterService = null,
        ?StorefrontViewAccessPolicy $viewAccessPolicy = null, private ?UrlRedirectService $redirectService = null,
        ?ShopGpsrComplianceService $gpsrService = null, ?ShopPdpMerchandisingService $pdpMerch = null,
        private ?ShopPageService $pageService = null, ?RequestValidationService $validationService = null,
        private ?ShopCatalogListingEnricher $listingEnricher = null,
        private ?CategoryHierarchyRouter $hierarchyRouter = null,
    ) {
        $this->filterService = $filterService ?? new ShopCatalogQueryFilterService($this->catalogService);
        $this->viewAccessPolicy = $viewAccessPolicy ?? new StorefrontViewAccessPolicy();
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->pdpViewBuilder = new ShopProductDetailViewBuilder(
            $this->omnibusService, $gpsrService, $this->seoBuilder, $this->reviewService, $this->chatService, $pdpMerch
        );
        $this->localizationPresenter = new ShopCatalogLocalizationPresenter(
            $this->catalogService, $this->viewAccessPolicy, $this->responseFactory,
            $this->twig, $this->hierarchyRouter, $this->seoBuilder, $this->session
        );
    }

    public function home(ServerRequestInterface $request, ?int $templateIdOverride = null): ResponseInterface
    {
        $ctx = $this->buildVisitorContext($request);
        $cats = $this->catalogService->getAllCategories();
        $loc = StorefrontWebContextHelper::resolveShopLocale($request);
        $articles = $this->pageService !== null ? $this->pageService->filterAccessiblePages(
            $this->pageService->getFeaturedArticles($loc, 3), $this->viewAccessPolicy, $ctx
        ) : [];
        $baseCtx = $this->buildBaseContext($request, 'shop_home', $templateIdOverride);
        $homeMenu = $baseCtx['menu_route'] ?? null;
        $homeTitle = (is_object($homeMenu) && !empty($homeMenu->metaTitle))
            ? trim((string) $homeMenu->metaTitle) : $this->t('store_online', 'Online Storefront');
        $homeMeta = (is_object($homeMenu) && !empty($homeMenu->metaDescription))
            ? ['meta_description' => trim((string) $homeMenu->metaDescription)] : [];
        $visibleCats = ShopCatalogCategoryFilter::filterTree(
            $this->catalogService->filterAccessibleCategories($cats, $this->viewAccessPolicy, $ctx)
        );
        return $this->renderHtml($this->resolveTwigTemplate('shop_home', $templateIdOverride, 'shop/home.twig'),
            array_merge($baseCtx, $this->localizationPresenter->buildHomeCollections($cats, $ctx, $loc), $homeMeta, [
                'page_title' => $homeTitle, 'featured_articles' => $articles,
                'suppliers' => $this->catalogService->getSuppliers(), 'categories' => $visibleCats,
            ])
        );
    }

    public function catalog(ServerRequestInterface $request, ?int $templateIdOverride = null): ResponseInterface
    {
        $productsPath = StorefrontBaseUrlResolver::resolveShopPathPrefix($request) . '/products';
        $qParams = ['preset' => (string) ($request->getAttribute('storefront_preset') ?? '')]
            + $request->getQueryParams();
        $state = $this->filterCatalogStateForVisitor($this->filterService->resolveCatalogViewState(
            $qParams, StorefrontWebContextHelper::resolveCatalogPerPage($this->twig), $productsPath,
            StorefrontWebContextHelper::resolveShopLocale($request)
        ), $this->buildVisitorContext($request));
        if ($state['current_supplier'] === null && $state['current_category'] === null) {
            $state['page_title'] = $this->t('catalog_title', 'Product Catalog');
        }
        $state['pagination_base_url'] = $productsPath;
        $catOrTpl = $templateIdOverride ?? $state['current_category']?->templateId;
        $defTpl = StorefrontWebContextHelper::resolveCatalogModeTwig($this->twig, (string) $state['view_mode']);
        $tpl = $state['view_mode'] === 'grid'
            ? $this->resolveTwigTemplate('shop_catalog', $catOrTpl, $defTpl) : $defTpl;
        $base = $this->buildBaseContext($request, 'shop_catalog', $catOrTpl);
        return $this->tryRenderWorkspacePartial($request, $state, 'shop_catalog', $catOrTpl)
            ?? $this->renderHtml($tpl, array_merge($base, $state));
    }
    public function suppliers(ServerRequestInterface $request): ResponseInterface
    {
        $cats = ShopCatalogCategoryFilter::filterTree($this->catalogService->filterAccessibleCategories(
            $this->catalogService->getAllCategories(), $this->viewAccessPolicy, $this->buildVisitorContext($request)
        ));
        return $this->renderHtml('shop/suppliers.twig', array_merge($this->buildBaseContext($request), [
            'page_title' => $this->t('suppliers_page_title', 'Brands'),
            'suppliers' => $this->catalogService->getSuppliers(), 'categories' => $cats,
        ]));
    }
    public function supplier(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $sup = $this->catalogService->getSupplier($slug);
        if ($sup === null) {
            return $this->redirectToProducts($request);
        }
        $baseUrl = StorefrontBaseUrlResolver::resolveShopPathPrefix($request) . '/supplier/' . $sup->slug;
        $state = $this->filterCatalogStateForVisitor($this->filterService->resolveCatalogViewState(
            ['supplier' => $slug] + $request->getQueryParams(),
            StorefrontWebContextHelper::resolveCatalogPerPage($this->twig), $baseUrl,
            StorefrontWebContextHelper::resolveShopLocale($request)
        ), $this->buildVisitorContext($request));
        $supMeta = ['current_supplier' => $sup, 'page_title' => $sup->name, 'pagination_base_url' => $baseUrl];
        return $this->tryRenderWorkspacePartial($request, $state + $supMeta)
            ?? $this->renderHtml(
                StorefrontWebContextHelper::resolveCatalogModeTwig($this->twig, (string) $state['view_mode']),
                array_merge($this->buildBaseContext($request), $state, $supMeta)
            );
    }
    /** @param array<string, mixed> $viewData */
    private function tryRenderWorkspacePartial(
        ServerRequestInterface $req, array $viewData, string $type = 'shop_catalog', ?int $tplId = null
    ): ?ResponseInterface {
        $p = $this->localizationPresenter->tryResolveWorkspacePartialContext(
            $req, $this->templateResolver, $type, $tplId
        );
        return $p !== null
            ? $this->renderHtml($p['template'], array_merge($p['context'], $viewData))
                ->withHeader('Vary', 'HX-Request, HX-Target')
            : null;
    }
    public function category(
        ServerRequestInterface $request, string $slug, ?int $entityId = null, ?int $templateIdOverride = null
    ): ResponseInterface {
        $visitorCtx = $this->buildVisitorContext($request);
        $allCategories = $this->catalogService->getAllCategories();
        $currentCategory = $entityId !== null && $entityId > 0
            ? StorefrontWebContextHelper::findCategoryInTree($allCategories, '', $entityId)
            : $this->catalogService->getCategoryBySlug($slug);
        if ($currentCategory === null || !$this->viewAccessPolicy->canAccess($currentCategory->viewAccess, $visitorCtx)
            || !$this->catalogService->isCategoryIdAccessible(
                $currentCategory->id, $allCategories, $this->viewAccessPolicy, $visitorCtx
            )) {
            return $this->redirectToProducts($request);
        }
        $st = $this->localizationPresenter->resolveCategoryState(
            $request, $currentCategory, $allCategories, $this->filterService, $visitorCtx
        );
        if ($st['redirect'] !== null) {
            return $st['redirect'];
        }
        $request = $st['request'];
        $enriched = $st['enriched'];
        $effCat = ($enriched['current_category'] ?? null) instanceof Category
            ? $enriched['current_category'] : $currentCategory;
        $catTplId = $templateIdOverride ?? $effCat->templateId;
        $twigPath = ($enriched['view_mode'] ?? 'grid') === 'grid'
            ? $this->resolveTwigTemplate('shop_category', $catTplId, 'shop/category.twig')
            : StorefrontWebContextHelper::resolveCatalogModeTwig($this->twig, (string) $enriched['view_mode']);
        $base = $this->buildBaseContext($request, 'shop_category', $catTplId);
        $resp = $this->renderHtml($twigPath, array_merge($base, $enriched, $st['overrides']));
        return StorefrontMultilingualRouteService::attachLocaleCookie($request, $resp, $st['synced_locale']);
    }
    public function categories(ServerRequestInterface $request): ResponseInterface
    {
        $cats = ShopCatalogCategoryFilter::filterTree($this->catalogService->filterAccessibleCategories(
            $this->catalogService->getAllCategories(), $this->viewAccessPolicy, $this->buildVisitorContext($request)
        ));
        return $this->renderHtml('shop/categories.twig', array_merge($this->buildBaseContext($request), [
            'page_title' => $this->t('categories_page_title', 'Product & Service Categories'), 'categories' => $cats,
        ]));
    }
    public function services(ServerRequestInterface $request, ?int $templateIdOverride = null): ResponseInterface
    {
        $ctx = $this->buildVisitorContext($request);
        $allCats = $this->catalogService->getAllCategories();
        $cats = $this->catalogService->filterAccessibleCategories($allCats, $this->viewAccessPolicy, $ctx);
        $srvs = $this->catalogService->filterServicesByCategoryAccess(
            $this->catalogService->getAllServices(48), $allCats, $this->viewAccessPolicy, $ctx
        );
        $tr = $this->catalogService->translations();
        $loc = StorefrontWebContextHelper::resolveShopLocale($request);
        $tpl = $this->resolveTwigTemplate('shop_services', $templateIdOverride, 'shop/services.twig');
        $base = $this->buildBaseContext($request, 'shop_services', $templateIdOverride);
        return $this->renderHtml($tpl, array_merge($base, [
            'page_title' => $this->t('services_page_title', 'Services & Support Packages'),
            'services' => $tr !== null ? $tr->overlayServices($srvs, $loc) : $srvs, 'categories' => $cats,
        ]));
    }
    public function service(
        ServerRequestInterface $request, string $slug, ?int $entityId = null, ?int $templateIdOverride = null
    ): ResponseInterface {
        $visitorCtx = $this->buildVisitorContext($request);
        $allCategories = $this->catalogService->getAllCategories();
        $prefix = StorefrontBaseUrlResolver::resolveShopPathPrefix($request);
        $st = $this->localizationPresenter->resolveServiceState(
            $request, $slug, $entityId, $allCategories, $visitorCtx
        );
        if ($st['redirect'] !== null) {
            return $st['redirect'];
        }
        $service = $st['service'];
        if ($service === null) {
            return $this->redirectToProducts($request, $prefix . '/services');
        }
        $request = $st['request'];
        $cats = $this->catalogService->filterAccessibleCategories($allCategories, $this->viewAccessPolicy, $visitorCtx);
        $cur = $service->categoryId !== null
            ? StorefrontWebContextHelper::findCategoryInTree($cats, '', $service->categoryId) : null;
        $resp = $this->renderHtml($this->resolveTwigTemplate('shop_service', $templateIdOverride, 'shop/service.twig'),
            array_merge($this->buildBaseContext($request, 'shop_service', $templateIdOverride), $st['overrides'], [
                'page_title' => $service->serviceName, 'service' => $service, 'category' => $cur,
                'categories' => $cats, 'canonical_url' => $prefix . '/service/' . rawurlencode($service->slug),
            ])
        );
        return StorefrontMultilingualRouteService::attachLocaleCookie($request, $resp, $st['synced_locale']);
    }
    public function product(
        ServerRequestInterface $request, string $slug, ?int $entityId = null, ?int $templateIdOverride = null
    ): ResponseInterface {
        $visitorCtx = $this->buildVisitorContext($request);
        $allCategories = $this->catalogService->getAllCategories();
        $st = $this->localizationPresenter->resolveProductState(
            $request, $slug, $entityId, $allCategories, $visitorCtx
        );
        if ($st['redirect'] !== null) {
            return $st['redirect'];
        }
        $product = $st['product'];
        if ($product === null) {
            return $this->redirectToProducts($request);
        }
        $request = $st['request'];
        $categories = $this->catalogService->filterAccessibleCategories(
            $allCategories, $this->viewAccessPolicy, $visitorCtx
        );
        $currentCategory = $product->categoryId !== null
            ? StorefrontWebContextHelper::findCategoryInTree($categories, '', $product->categoryId) : null;
        $relatedProducts = $this->catalogService->filterProductsByCategoryAccess(
            StorefrontWebContextHelper::resolveRelatedProducts($this->catalogService, $product),
            $allCategories, $this->viewAccessPolicy, $visitorCtx
        );
        [$reviewSuccess, $reviewError] = StorefrontWebContextHelper::consumeReviewFlash($request, $this->session);
        $resolved = $this->templateResolver?->resolveViewTemplate('shop_product', $templateIdOverride);
        $seo = StorefrontBaseUrlResolver::buildSeoViewGlobals($request);
        $pdpUrl = StorefrontBaseUrlResolver::qualifyUrl(
            $seo['shop_path_prefix'] . '/p/' . rawurlencode($product->slug), $seo['app_base_url']
        );
        $pdpCtx = $this->pdpViewBuilder->buildFullProductContext(
            $product, $pdpUrl, $visitorCtx['user_id'], $request->getQueryParams(),
            (string) ($request->getCookieParams()['shop_recent_pids'] ?? ''), $this->viewAccessPolicy, $visitorCtx
        );
        $styleCfg = StorefrontThemeModeResolver::enrichStyleConfig($request, $resolved['style_config'] ?? []);
        $res = $this->renderHtml($this->resolveTwigTemplate('shop_product', $templateIdOverride, 'shop/product.twig'),
            array_merge($this->buildBaseContext($request), $pdpCtx, $st['overrides'], [
                'page_title' => $product->name, 'product' => $product, 'category' => $currentCategory,
                'categories' => $categories, 'related_products' => $relatedProducts,
                'review_success' => $reviewSuccess, 'review_error' => $reviewError, 'view_template' => $resolved,
                'sidebar_position' => $resolved['sidebar_position'] ?? 'right', 'style_config' => $styleCfg,
            ])
        );
        $res = StorefrontMultilingualRouteService::attachLocaleCookie($request, $res, $st['synced_locale']);
        $cookieVal = (string) ($pdpCtx['recent_cookie_value'] ?? '');
        $sec = ClientIpResolver::isHttps($request) ? '; Secure' : '';
        $cPath = $seo['shop_path_prefix'] !== '' ? $seo['shop_path_prefix'] : '/';
        return $cookieVal !== '' ? $res->withAddedHeader(
            'Set-Cookie', "shop_recent_pids={$cookieVal}; Path={$cPath}; Max-Age=2592000; HttpOnly; SameSite=Lax{$sec}"
        ) : $res;
    }
    public function submitReview(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $product = $this->catalogService->getProductBySlug($slug);
        $visitorCtx = $this->buildVisitorContext($request);
        $allCats = $this->catalogService->getAllCategories();
        if ($product === null || !$this->catalogService->isCategoryIdAccessible(
            $product->categoryId, $allCats, $this->viewAccessPolicy, $visitorCtx
        )) {
            return $this->redirectToProducts($request);
        }
        $safeSlug = rawurlencode($product->slug);
        $prefix = StorefrontBaseUrlResolver::resolveShopPathPrefix($request);
        $customerId = $visitorCtx['user_id'];
        if ($customerId === null || $this->reviewService === null) {
            $loginUrl = $prefix . '/login?return_url=' . urlencode($prefix . '/p/' . $safeSlug);
            return $this->responseFactory->createResponse(302)->withHeader('Location', $loginUrl);
        }
        $paneUrl = $prefix . '/p/' . $safeSlug . '#reviews-pane';
        $val = $this->validationService->validateRequest($request, ShopReviewFormRequestDto::class);
        $asyncErr = null;
        if (!$val->isValid || !$val->dto instanceof ShopReviewFormRequestDto) {
            $this->session?->set(self::FLASH_REVIEW_ERROR, $val->getFirstError() ?? 'Invalid review submission.');
            $hdr = strtolower($request->getHeaderLine('Accept') . ' ' . $request->getHeaderLine('HX-Request')
                . ' ' . $request->getHeaderLine('X-Requested-With'));
            $isAsync = str_contains($hdr, 'application/json')
                || str_contains($hdr, 'true') || str_contains($hdr, 'xmlhttprequest');
            $asyncErr = $isAsync ? $this->jsonValidation($this->responseFactory, $val->errors) : null;
        } else {
            $err = $this->pdpViewBuilder->submitProductReview($val->dto, $product->id, $customerId);
            $this->session?->set($err === null ? self::FLASH_REVIEW_SUCCESS : self::FLASH_REVIEW_ERROR, $err ?? true);
        }
        return $asyncErr ?? $this->responseFactory->createResponse(302)->withHeader('Location', $paneUrl);
    }
    private function filterCatalogStateForVisitor(array $st, array $vCtx): array
    {
        return StorefrontWebContextHelper::filterCatalogStateForVisitor(
            $this->catalogService, $this->viewAccessPolicy, $st, $vCtx
        );
    }
    private function buildVisitorContext(ServerRequestInterface $req): array
    { return StorefrontWebContextHelper::buildVisitorContext($req, $this->sessionManager, $this->session); }
    private function resolveTwigTemplate(string $type, ?int $id, string $fb): string
    { return StorefrontWebContextHelper::resolveTwigTemplate($this->twig, $this->templateResolver, $type, $id, $fb); }
    private function t(string $k, string $fb): string
    { return StorefrontWebContextHelper::translateLabel($this->twig, $k, $fb); }
    private function buildBaseContext(
        ServerRequestInterface $req, string $tplType = 'shop_catalog', ?int $tplId = null
    ): array {
        $cart = StorefrontWebContextHelper::resolveActiveCart(
            $req, $this->cartService, $this->sessionManager, $this->session
        );
        $cnt = $cart !== null ? $cart->totalQuantity() : 0;
        $resolved = $this->templateResolver?->resolveViewTemplate($tplType, $tplId);
        $cmpIds = ShopProductComparisonService::parseIds((string) ($req->getCookieParams()['shop_compare_ids'] ?? ''));
        return StorefrontBaseUrlResolver::buildSeoViewGlobals($req) + [
            'mini_cart' => $cart, 'cart_count' => $cnt, 'cart_items_count' => $cnt, 'view_template' => $resolved,
            'customer' => StorefrontWebContextHelper::resolveCustomer(
                $req, $this->sessionManager, $this->session, $this->customerService
            ),
            'shop_theme_mode' => StorefrontThemeModeResolver::resolveThemeMode($req),
            'current_path' => $req->getUri()->getPath(), 'menu_route' => $req->getAttribute('resolved_menu_route'),
            'compare_ids' => $cmpIds,
            'style_config' => StorefrontThemeModeResolver::enrichStyleConfig($req, $resolved['style_config'] ?? []),
        ];
    }
    private function redirectToProducts(?ServerRequestInterface $req = null, ?string $fb = null): ResponseInterface
    {
        $target = $fb ?? (StorefrontBaseUrlResolver::resolveShopPathPrefix($req) . '/products');
        return $req !== null ? StorefrontWebContextHelper::resolveMissingCatalogEntityResponse(
            $req, $this->responseFactory, $this->twig, $this->redirectService, $this->buildBaseContext($req), $target
        ) : $this->responseFactory->createResponse(302)->withHeader('Location', $target);
    }
    /** @param array<string, mixed> $p */
    private function renderHtml(string $tpl, array $p, int $status = 200): ResponseInterface
    {
        if ($this->listingEnricher !== null) {
            $p = $this->listingEnricher->enrichViewParams($p, $this->omnibusService, $this->catalogService);
        } elseif (!isset($p['omnibus_map']) && $this->omnibusService !== null) {
            $p['omnibus_map'] = $this->omnibusService->resolveBatchForProductLists(
                (array) ($p['products'] ?? []), (array) ($p['featured_products'] ?? []),
                (array) ($p['newest_products'] ?? []), (array) ($p['related_products'] ?? [])
            );
        }
        return StorefrontWebContextHelper::createHtmlResponse(
            $this->responseFactory, $this->twig->render($tpl, $p), $status
        );
    }
}
