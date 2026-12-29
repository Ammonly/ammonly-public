<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\{
    Cms\Application\Service\CategoryHierarchyRouter, Security\Http\ClientIpResolver,
    Security\Tier\Policy\CmsViewAccessPolicy, Template\Application\Service\ViewTemplateResolverService
};
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsCartService;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Category;
use App\Modules\Cms\Ecommerce\Catalog\Presentation\Service\CmsCatalogLocalizationPresenter;
use App\Modules\Cms\Ecommerce\Inquiries\Application\Service\CmsProductChatService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerAccountService;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\CmsCustomerSessionManager;
use App\Modules\Cms\Start\Pages\Application\Service\CmsPageService;
use App\Modules\Cms\Start\Pages\Application\Service\UrlRedirectService;
use App\Modules\Cms\Ecommerce\Reviews\Application\DTO\CmsReviewFormRequestDto;
use App\Modules\Cms\Ecommerce\Reviews\Application\Service\CmsProductReviewService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\SchemaOrgAndHreflangBuilder;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogCategoryFilter;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogListingEnricher;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogQueryFilterService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsGpsrComplianceService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsOmnibusPriceService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsPdpMerchandisingService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsProductComparisonService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsProductDetailViewBuilder;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsBaseUrlResolver;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsMultilingualRouteService;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsThemeModeResolver;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsWebContextHelper;
use App\Shared\Infrastructure\{Http\ApiResponseTrait, Validation\RequestValidationService};
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/** Web controller serving public storefront catalog, category navigation, service, and product detail pages. */
final readonly class CmsCatalogWebController
{
    use ApiResponseTrait;

    private const string FLASH_REVIEW_ERROR = 'shop_review_error';
    private const string FLASH_REVIEW_SUCCESS = 'shop_review_success';
    private CmsCatalogQueryFilterService $filterService;
    private CmsViewAccessPolicy $viewAccessPolicy;
    private CmsProductDetailViewBuilder $pdpViewBuilder;
    private RequestValidationService $validationService;
    private CmsCatalogLocalizationPresenter $localizationPresenter;

    public function __construct(
        private CmsCatalogService $catalogService, private CmsCartService $cartService,
        private TwigEnvironment $twig, private ResponseFactoryInterface $responseFactory,
        private ?CmsOmnibusPriceService $omnibusService = null,
        private ?CmsProductReviewService $reviewService = null,
        private ?CmsCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null, private ?CmsProductChatService $chatService = null,
        private ?CmsCustomerAccountService $customerService = null,
        private ?ViewTemplateResolverService $templateResolver = null,
        private ?SchemaOrgAndHreflangBuilder $seoBuilder = null, ?CmsCatalogQueryFilterService $filterService = null,
        ?CmsViewAccessPolicy $viewAccessPolicy = null, private ?UrlRedirectService $redirectService = null,
        ?CmsGpsrComplianceService $gpsrService = null, ?CmsPdpMerchandisingService $pdpMerch = null,
        private ?CmsPageService $pageService = null, ?RequestValidationService $validationService = null,
        private ?CmsCatalogListingEnricher $listingEnricher = null,
        private ?CategoryHierarchyRouter $hierarchyRouter = null,
    ) {
        $this->filterService = $filterService ?? new CmsCatalogQueryFilterService($this->catalogService);
        $this->viewAccessPolicy = $viewAccessPolicy ?? new CmsViewAccessPolicy();
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->pdpViewBuilder = new CmsProductDetailViewBuilder(
            $this->omnibusService, $gpsrService, $this->seoBuilder, $this->reviewService, $this->chatService, $pdpMerch
        );
        $this->localizationPresenter = new CmsCatalogLocalizationPresenter(
            $this->catalogService, $this->viewAccessPolicy, $this->responseFactory,
            $this->twig, $this->hierarchyRouter, $this->seoBuilder, $this->session
        );
    }

    public function home(ServerRequestInterface $request, ?int $templateIdOverride = null): ResponseInterface
    {
        $ctx = $this->buildVisitorContext($request);
        $cats = $this->catalogService->getAllCategories();
        $loc = CmsWebContextHelper::resolveShopLocale($request);
        $articles = $this->pageService !== null ? $this->pageService->filterAccessiblePages(
            $this->pageService->getFeaturedArticles($loc, 3), $this->viewAccessPolicy, $ctx
        ) : [];
        $baseCtx = $this->buildBaseContext($request, 'cms_home', $templateIdOverride);
        $homeMenu = $baseCtx['menu_route'] ?? null;
        $homeTitle = (is_object($homeMenu) && !empty($homeMenu->metaTitle))
            ? trim((string) $homeMenu->metaTitle) : $this->t('store_online', 'Online Storefront');
        $homeMeta = (is_object($homeMenu) && !empty($homeMenu->metaDescription))
            ? ['meta_description' => trim((string) $homeMenu->metaDescription)] : [];
        $visibleCats = CmsCatalogCategoryFilter::filterTree(
            $this->catalogService->filterAccessibleCategories($cats, $this->viewAccessPolicy, $ctx)
        );
        return $this->renderHtml($this->resolveTwigTemplate('cms_home', $templateIdOverride, 'cms/home.twig'),
            array_merge($baseCtx, $this->localizationPresenter->buildHomeCollections($cats, $ctx, $loc), $homeMeta, [
                'page_title' => $homeTitle, 'featured_articles' => $articles,
                'suppliers' => $this->catalogService->getSuppliers(), 'categories' => $visibleCats,
            ])
        );
    }

    public function catalog(ServerRequestInterface $request, ?int $templateIdOverride = null): ResponseInterface
    {
        $productsPath = CmsBaseUrlResolver::resolveShopPathPrefix($request) . '/products';
        $qParams = ['preset' => (string) ($request->getAttribute('storefront_preset') ?? '')]
            + $request->getQueryParams();
        $state = $this->filterCatalogStateForVisitor($this->filterService->resolveCatalogViewState(
            $qParams, CmsWebContextHelper::resolveCatalogPerPage($this->twig), $productsPath,
            CmsWebContextHelper::resolveShopLocale($request)
        ), $this->buildVisitorContext($request));
        if ($state['current_supplier'] === null && $state['current_category'] === null) {
            $state['page_title'] = $this->t('catalog_title', 'Product Catalog');
        }
        $state['pagination_base_url'] = $productsPath;
        $catOrTpl = $templateIdOverride ?? $state['current_category']?->templateId;
        $defTpl = CmsWebContextHelper::resolveCatalogModeTwig($this->twig, (string) $state['view_mode']);
        $tpl = $state['view_mode'] === 'grid'
            ? $this->resolveTwigTemplate('cms_catalog', $catOrTpl, $defTpl) : $defTpl;
        $base = $this->buildBaseContext($request, 'cms_catalog', $catOrTpl);
        return $this->tryRenderWorkspacePartial($request, $state, 'cms_catalog', $catOrTpl)
            ?? $this->renderHtml($tpl, array_merge($base, $state));
    }
    public function suppliers(ServerRequestInterface $request): ResponseInterface
    {
        $cats = CmsCatalogCategoryFilter::filterTree($this->catalogService->filterAccessibleCategories(
            $this->catalogService->getAllCategories(), $this->viewAccessPolicy, $this->buildVisitorContext($request)
        ));
        return $this->renderHtml('cms/suppliers.twig', array_merge($this->buildBaseContext($request), [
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
        $baseUrl = CmsBaseUrlResolver::resolveShopPathPrefix($request) . '/supplier/' . $sup->slug;
        $state = $this->filterCatalogStateForVisitor($this->filterService->resolveCatalogViewState(
            ['supplier' => $slug] + $request->getQueryParams(),
            CmsWebContextHelper::resolveCatalogPerPage($this->twig), $baseUrl,
            CmsWebContextHelper::resolveShopLocale($request)
        ), $this->buildVisitorContext($request));
        $supMeta = ['current_supplier' => $sup, 'page_title' => $sup->name, 'pagination_base_url' => $baseUrl];
        return $this->tryRenderWorkspacePartial($request, $state + $supMeta)
            ?? $this->renderHtml(
                CmsWebContextHelper::resolveCatalogModeTwig($this->twig, (string) $state['view_mode']),
                array_merge($this->buildBaseContext($request), $state, $supMeta)
            );
    }
    /** @param array<string, mixed> $viewData */
    private function tryRenderWorkspacePartial(
        ServerRequestInterface $req, array $viewData, string $type = 'cms_catalog', ?int $tplId = null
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
            ? CmsWebContextHelper::findCategoryInTree($allCategories, '', $entityId)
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
            ? $this->resolveTwigTemplate('cms_category', $catTplId, 'cms/category.twig')
            : CmsWebContextHelper::resolveCatalogModeTwig($this->twig, (string) $enriched['view_mode']);
        $base = $this->buildBaseContext($request, 'cms_category', $catTplId);
        $resp = $this->renderHtml($twigPath, array_merge($base, $enriched, $st['overrides']));
        return CmsMultilingualRouteService::attachLocaleCookie($request, $resp, $st['synced_locale']);
    }
    public function categories(ServerRequestInterface $request): ResponseInterface
    {
        $cats = CmsCatalogCategoryFilter::filterTree($this->catalogService->filterAccessibleCategories(
            $this->catalogService->getAllCategories(), $this->viewAccessPolicy, $this->buildVisitorContext($request)
        ));
        return $this->renderHtml('cms/categories.twig', array_merge($this->buildBaseContext($request), [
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
        $loc = CmsWebContextHelper::resolveShopLocale($request);
        $tpl = $this->resolveTwigTemplate('cms_services', $templateIdOverride, 'cms/services.twig');
        $base = $this->buildBaseContext($request, 'cms_services', $templateIdOverride);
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
        $prefix = CmsBaseUrlResolver::resolveShopPathPrefix($request);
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
            ? CmsWebContextHelper::findCategoryInTree($cats, '', $service->categoryId) : null;
        $resp = $this->renderHtml($this->resolveTwigTemplate('cms_service', $templateIdOverride, 'cms/service.twig'),
            array_merge($this->buildBaseContext($request, 'cms_service', $templateIdOverride), $st['overrides'], [
                'page_title' => $service->serviceName, 'service' => $service, 'category' => $cur,
                'categories' => $cats, 'canonical_url' => $prefix . '/service/' . rawurlencode($service->slug),
            ])
        );
        return CmsMultilingualRouteService::attachLocaleCookie($request, $resp, $st['synced_locale']);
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
            ? CmsWebContextHelper::findCategoryInTree($categories, '', $product->categoryId) : null;
        $relatedProducts = $this->catalogService->filterProductsByCategoryAccess(
            CmsWebContextHelper::resolveRelatedProducts($this->catalogService, $product),
            $allCategories, $this->viewAccessPolicy, $visitorCtx
        );
        [$reviewSuccess, $reviewError] = CmsWebContextHelper::consumeReviewFlash($request, $this->session);
        $resolved = $this->templateResolver?->resolveViewTemplate('cms_product', $templateIdOverride);
        $seo = CmsBaseUrlResolver::buildSeoViewGlobals($request);
        $pdpUrl = CmsBaseUrlResolver::qualifyUrl(
            $seo['shop_path_prefix'] . '/p/' . rawurlencode($product->slug), $seo['app_base_url']
        );
        $pdpCtx = $this->pdpViewBuilder->buildFullProductContext(
            $product, $pdpUrl, $visitorCtx['user_id'], $request->getQueryParams(),
            (string) ($request->getCookieParams()['shop_recent_pids'] ?? ''), $this->viewAccessPolicy, $visitorCtx
        );
        $styleCfg = CmsThemeModeResolver::enrichStyleConfig($request, $resolved['style_config'] ?? []);
        $res = $this->renderHtml($this->resolveTwigTemplate('cms_product', $templateIdOverride, 'cms/product.twig'),
            array_merge($this->buildBaseContext($request), $pdpCtx, $st['overrides'], [
                'page_title' => $product->name, 'product' => $product, 'category' => $currentCategory,
                'categories' => $categories, 'related_products' => $relatedProducts,
                'review_success' => $reviewSuccess, 'review_error' => $reviewError, 'view_template' => $resolved,
                'sidebar_position' => $resolved['sidebar_position'] ?? 'right', 'style_config' => $styleCfg,
            ])
        );
        $res = CmsMultilingualRouteService::attachLocaleCookie($request, $res, $st['synced_locale']);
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
        $prefix = CmsBaseUrlResolver::resolveShopPathPrefix($request);
        $customerId = $visitorCtx['user_id'];
        if ($customerId === null || $this->reviewService === null) {
            $loginUrl = $prefix . '/login?return_url=' . urlencode($prefix . '/p/' . $safeSlug);
            return $this->responseFactory->createResponse(302)->withHeader('Location', $loginUrl);
        }
        $paneUrl = $prefix . '/p/' . $safeSlug . '#reviews-pane';
        $val = $this->validationService->validateRequest($request, CmsReviewFormRequestDto::class);
        $asyncErr = null;
        if (!$val->isValid || !$val->dto instanceof CmsReviewFormRequestDto) {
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
        return CmsWebContextHelper::filterCatalogStateForVisitor(
            $this->catalogService, $this->viewAccessPolicy, $st, $vCtx
        );
    }
    private function buildVisitorContext(ServerRequestInterface $req): array
    { return CmsWebContextHelper::buildVisitorContext($req, $this->sessionManager, $this->session); }
    private function resolveTwigTemplate(string $type, ?int $id, string $fb): string
    { return CmsWebContextHelper::resolveTwigTemplate($this->twig, $this->templateResolver, $type, $id, $fb); }
    private function t(string $k, string $fb): string
    { return CmsWebContextHelper::translateLabel($this->twig, $k, $fb); }
    private function buildBaseContext(
        ServerRequestInterface $req, string $tplType = 'cms_catalog', ?int $tplId = null
    ): array {
        $cart = CmsWebContextHelper::resolveActiveCart(
            $req, $this->cartService, $this->sessionManager, $this->session
        );
        $cnt = $cart !== null ? $cart->totalQuantity() : 0;
        $resolved = $this->templateResolver?->resolveViewTemplate($tplType, $tplId);
        $cmpIds = CmsProductComparisonService::parseIds((string) ($req->getCookieParams()['shop_compare_ids'] ?? ''));
        return CmsBaseUrlResolver::buildSeoViewGlobals($req) + [
            'mini_cart' => $cart, 'cart_count' => $cnt, 'cart_items_count' => $cnt, 'view_template' => $resolved,
            'customer' => CmsWebContextHelper::resolveCustomer(
                $req, $this->sessionManager, $this->session, $this->customerService
            ),
            'shop_theme_mode' => CmsThemeModeResolver::resolveThemeMode($req),
            'current_path' => $req->getUri()->getPath(), 'menu_route' => $req->getAttribute('resolved_menu_route'),
            'compare_ids' => $cmpIds,
            'style_config' => CmsThemeModeResolver::enrichStyleConfig($req, $resolved['style_config'] ?? []),
        ];
    }
    private function redirectToProducts(?ServerRequestInterface $req = null, ?string $fb = null): ResponseInterface
    {
        $target = $fb ?? (CmsBaseUrlResolver::resolveShopPathPrefix($req) . '/products');
        return $req !== null ? CmsWebContextHelper::resolveMissingCatalogEntityResponse(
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
        return CmsWebContextHelper::createHtmlResponse(
            $this->responseFactory, $this->twig->render($tpl, $p), $status
        );
    }
}
