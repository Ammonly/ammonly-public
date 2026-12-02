<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\Service\CategoryHierarchyRouter;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Catalog\Application\Service\SchemaOrgAndHreflangBuilder;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogListingEnricher;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogQueryFilterService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Catalog\Application\Service\ShopCategoryHierarchyService;
use App\Modules\Shop\Catalog\Application\Service\ShopGpsrComplianceService;
use App\Modules\Shop\Catalog\Application\Service\ShopOmnibusPriceService;
use App\Modules\Shop\Catalog\Application\Service\ShopPdpMerchandisingService;
use App\Modules\Shop\Catalog\Application\Service\ShopProductComparisonService;
use App\Modules\Shop\Catalog\Application\Service\ShopProductDetailViewBuilder;
use App\Modules\Shop\Catalog\Domain\Model\Category;
use App\Modules\Shop\Chat\Application\Service\ShopProductChatService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAccountService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Pages\Application\Service\ShopPageService;
use App\Modules\Shop\Pages\Application\Service\UrlRedirectService;
use App\Modules\Shop\Presentation\Service\StorefrontBaseUrlResolver;
use App\Modules\Shop\Presentation\Service\StorefrontThemeModeResolver;
use App\Modules\Shop\Presentation\Service\StorefrontWebContextHelper;
use App\Modules\Shop\Reviews\Application\DTO\ShopReviewFormRequestDto;
use App\Modules\Shop\Reviews\Application\Service\ShopProductReviewService;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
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
    }

    public function home(ServerRequestInterface $request, ?int $templateIdOverride = null): ResponseInterface
    {
        $ctx = $this->buildVisitorContext($request);
        $cats = $this->catalogService->getAllCategories();
        $newest = $this->catalogService->getActiveProducts(limit: 8);
        $feat = $this->catalogService->getFeaturedProducts(8);
        $loc = StorefrontWebContextHelper::resolveShopLocale($request);
        $articles = $this->pageService !== null ? $this->pageService->filterAccessiblePages(
            $this->pageService->getFeaturedArticles($loc, 3), $this->viewAccessPolicy, $ctx
        ) : [];
        $visFeat = $this->catalogService->filterProductsByCategoryAccess(
            $feat !== [] ? $feat : $newest, $cats, $this->viewAccessPolicy, $ctx
        );
        $visNew = $this->catalogService->filterProductsByCategoryAccess($newest, $cats, $this->viewAccessPolicy, $ctx);
        $tpl = $this->resolveTwigTemplate('shop_home', $templateIdOverride, 'shop/home.twig');
        return $this->renderHtml($tpl, array_merge($this->buildBaseContext($request, 'shop_home'), [
            'page_title' => $this->t('store_online', 'Online Storefront'),
            'featured_products' => $visFeat, 'newest_products' => $visNew,
            'bestseller_products' => $visFeat, 'promo_products' => array_reverse($visNew),
            'featured_services' => $this->catalogService->filterServicesByCategoryAccess(
                $this->catalogService->getAllServices(4), $cats, $this->viewAccessPolicy, $ctx
            ),
            'featured_articles' => $articles, 'suppliers' => $this->catalogService->getSuppliers(),
            'categories' => $this->catalogService->filterAccessibleCategories($cats, $this->viewAccessPolicy, $ctx),
        ]));
    }

    public function catalog(ServerRequestInterface $request, ?int $templateIdOverride = null): ResponseInterface
    {
        $visitorCtx = $this->buildVisitorContext($request);
        $locale = StorefrontWebContextHelper::resolveShopLocale($request);
        $productsPath = StorefrontBaseUrlResolver::resolveShopPathPrefix($request) . '/products';
        $qParams = array_merge(
            ['preset' => (string) ($request->getAttribute('storefront_preset') ?? '')], $request->getQueryParams()
        );
        $state = $this->filterCatalogStateForVisitor($this->filterService->resolveCatalogViewState(
            $qParams, StorefrontWebContextHelper::resolveCatalogPerPage($this->twig), $productsPath, $locale
        ), $visitorCtx);
        if ($state['current_supplier'] === null && $state['current_category'] === null) {
            $state['page_title'] = $this->t('catalog_title', 'Product Catalog');
        }
        $state['pagination_base_url'] = $productsPath;
        $defaultTpl = StorefrontWebContextHelper::resolveCatalogModeTwig($this->twig, (string) $state['view_mode']);
        $twigPath = $state['view_mode'] === 'grid' ? $this->resolveTwigTemplate(
            'shop_catalog', $templateIdOverride ?? $state['current_category']?->templateId, $defaultTpl
        ) : $defaultTpl;
        return $this->renderHtml($twigPath, array_merge($this->buildBaseContext($request), $state));
    }

    public function suppliers(ServerRequestInterface $request): ResponseInterface
    {
        $cats = $this->catalogService->filterAccessibleCategories(
            $this->catalogService->getAllCategories(), $this->viewAccessPolicy, $this->buildVisitorContext($request)
        );
        return $this->renderHtml('shop/suppliers.twig', array_merge($this->buildBaseContext($request), [
            'page_title' => $this->t('suppliers_page_title', 'Brands'),
            'suppliers' => $this->catalogService->getSuppliers(), 'categories' => $cats,
        ]));
    }

    public function supplier(ServerRequestInterface $request, string $slug): ResponseInterface
    {
        $currentSupplier = $this->catalogService->getSupplier($slug);
        if ($currentSupplier === null) {
            return $this->redirectToProducts($request);
        }
        $baseUrl = StorefrontBaseUrlResolver::resolveShopPathPrefix($request) . '/supplier/' . $currentSupplier->slug;
        $state = $this->filterCatalogStateForVisitor($this->filterService->resolveCatalogViewState(
            array_merge($request->getQueryParams(), ['supplier' => $slug]),
            StorefrontWebContextHelper::resolveCatalogPerPage($this->twig), $baseUrl,
            StorefrontWebContextHelper::resolveShopLocale($request)
        ), $this->buildVisitorContext($request));
        $state['current_supplier'] = $currentSupplier;
        $state['page_title'] = $currentSupplier->name;
        $state['pagination_base_url'] = $baseUrl;
        return $this->renderHtml(
            StorefrontWebContextHelper::resolveCatalogModeTwig($this->twig, (string) $state['view_mode']),
            array_merge($this->buildBaseContext($request), $state)
        );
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
        $qParams = array_merge(
            ['preset' => (string) ($request->getAttribute('storefront_preset') ?? '')], $request->getQueryParams()
        );
        $deps = [
            'catalog' => $this->catalogService, 'filter' => $this->filterService, 'policy' => $this->viewAccessPolicy,
            'seo' => $this->seoBuilder, 'hierarchy_router' => $this->hierarchyRouter,
            'path_prefix' => StorefrontBaseUrlResolver::resolveShopPathPrefix($request),
        ];
        $enriched = ShopCategoryHierarchyService::resolveFullCategoryPageContext(
            $currentCategory, $allCategories, $deps, $qParams, $visitorCtx,
            StorefrontWebContextHelper::resolveShopLocale($request)
        );
        $effCat = $enriched['current_category'] instanceof Category ? $enriched['current_category'] : $currentCategory;
        $catTplId = $templateIdOverride ?? $effCat->templateId;
        $twigPath = ($enriched['view_mode'] ?? 'grid') === 'grid'
            ? $this->resolveTwigTemplate('shop_category', $catTplId, 'shop/category.twig')
            : StorefrontWebContextHelper::resolveCatalogModeTwig($this->twig, (string) $enriched['view_mode']);
        return $this->renderHtml($twigPath, array_merge($this->buildBaseContext($request, 'shop_category'), $enriched));
    }

    public function categories(ServerRequestInterface $request): ResponseInterface
    {
        $cats = $this->catalogService->filterAccessibleCategories(
            $this->catalogService->getAllCategories(), $this->viewAccessPolicy, $this->buildVisitorContext($request)
        );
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
        $tpl = $this->resolveTwigTemplate('shop_services', $templateIdOverride, 'shop/services.twig');
        return $this->renderHtml($tpl, array_merge($this->buildBaseContext($request, 'shop_services'), [
            'page_title' => $this->t('services_page_title', 'Services & Support Packages'),
            'services' => $srvs, 'categories' => $cats,
        ]));
    }
    public function service(
        ServerRequestInterface $request, string $slug, ?int $entityId = null, ?int $templateIdOverride = null
    ): ResponseInterface {
        $service = $entityId !== null && $entityId > 0
            ? $this->catalogService->getService($entityId) : $this->catalogService->getServiceBySlug($slug);
        $visitorCtx = $this->buildVisitorContext($request);
        $allCategories = $this->catalogService->getAllCategories();
        $prefix = StorefrontBaseUrlResolver::resolveShopPathPrefix($request);
        if ($service === null || !$this->catalogService->isCategoryIdAccessible(
            $service->categoryId, $allCategories, $this->viewAccessPolicy, $visitorCtx
        )) {
            return $this->redirectToProducts($request, $prefix . '/services');
        }
        $cats = $this->catalogService->filterAccessibleCategories($allCategories, $this->viewAccessPolicy, $visitorCtx);
        $cur = $service->categoryId !== null
            ? StorefrontWebContextHelper::findCategoryInTree($cats, '', $service->categoryId) : null;
        $tpl = $this->resolveTwigTemplate('shop_service', $templateIdOverride, 'shop/service.twig');
        return $this->renderHtml($tpl, array_merge($this->buildBaseContext($request, 'shop_service'), [
            'page_title' => $service->serviceName, 'service' => $service,
            'category' => $cur, 'categories' => $cats, 'canonical_url' => $prefix . '/service/' . $service->slug,
        ]));
    }
    public function product(
        ServerRequestInterface $request, string $slug, ?int $entityId = null, ?int $templateIdOverride = null
    ): ResponseInterface {
        $product = $entityId !== null && $entityId > 0
            ? $this->catalogService->getProduct($entityId) : $this->catalogService->getProductBySlug($slug);
        $visitorCtx = $this->buildVisitorContext($request);
        $allCategories = $this->catalogService->getAllCategories();
        if ($product === null || !$this->catalogService->isCategoryIdAccessible(
            $product->categoryId, $allCategories, $this->viewAccessPolicy, $visitorCtx
        )) {
            return $this->redirectToProducts($request);
        }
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
            $seo['shop_path_prefix'] . '/p/' . $product->slug,
            $seo['app_base_url']
        );
        $pdpCtx = $this->pdpViewBuilder->buildFullProductContext(
            $product, $pdpUrl, $visitorCtx['user_id'], $request->getQueryParams(),
            (string) ($request->getCookieParams()['shop_recent_pids'] ?? ''), $this->viewAccessPolicy, $visitorCtx
        );
        $styleCfg = StorefrontThemeModeResolver::enrichStyleConfig($request, $resolved['style_config'] ?? []);
        $res = $this->renderHtml($this->resolveTwigTemplate('shop_product', $templateIdOverride, 'shop/product.twig'),
            array_merge($this->buildBaseContext($request), $pdpCtx, [
                'page_title' => $product->name, 'product' => $product, 'category' => $currentCategory,
                'categories' => $categories, 'related_products' => $relatedProducts,
                'review_success' => $reviewSuccess, 'review_error' => $reviewError, 'view_template' => $resolved,
                'sidebar_position' => $resolved['sidebar_position'] ?? 'right', 'style_config' => $styleCfg,
            ])
        );
        $cookieVal = (string) ($pdpCtx['recent_cookie_value'] ?? '');
        $sec = ClientIpResolver::isHttps($request) ? '; Secure' : '';
        $cookiePath = $seo['shop_path_prefix'] !== '' ? $seo['shop_path_prefix'] : '/';
        $recentHdr = "shop_recent_pids={$cookieVal}; Path={$cookiePath}; Max-Age=2592000; HttpOnly; SameSite=Lax{$sec}";
        return $cookieVal !== '' ? $res->withAddedHeader('Set-Cookie', $recentHdr) : $res;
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
        $response = null;
        $val = $this->validationService->validateRequest($request, ShopReviewFormRequestDto::class);
        if (!$val->isValid || !$val->dto instanceof ShopReviewFormRequestDto) {
            $this->session?->set(self::FLASH_REVIEW_ERROR, $val->getFirstError() ?? 'Invalid review submission.');
            $response = $this->isAsyncReviewRequest($request)
                ? $this->jsonValidation($this->responseFactory, $val->errors) : null;
        } else {
            try {
                $this->reviewService->submitReview($val->dto->toSubmitDto($product->id, $customerId));
                $this->session?->set(self::FLASH_REVIEW_SUCCESS, true);
            } catch (InvalidArgumentException $e) {
                $this->session?->set(self::FLASH_REVIEW_ERROR, $e->getMessage());
            } catch (Exception $e) {
                error_log('[ShopCatalogWebController] submitReview failed: ' . $e->getMessage());
                $this->session?->set(self::FLASH_REVIEW_ERROR, 'Could not submit product review.');
            }
        }
        return $response ?? $this->responseFactory->createResponse(302)->withHeader('Location', $paneUrl);
    }
    private function isAsyncReviewRequest(ServerRequestInterface $request): bool
    {
        return str_contains(strtolower($request->getHeaderLine('Accept')), 'application/json')
            || strtolower($request->getHeaderLine('HX-Request')) === 'true'
            || strtolower($request->getHeaderLine('X-Requested-With')) === 'xmlhttprequest';
    }
    private function filterCatalogStateForVisitor(array $state, array $visitorCtx): array
    {
        return StorefrontWebContextHelper::filterCatalogStateForVisitor(
            $this->catalogService, $this->viewAccessPolicy, $state, $visitorCtx
        );
    }
    /** @return array{is_authenticated: bool, user_id: ?int} */
    private function buildVisitorContext(ServerRequestInterface $request): array
    {
        return StorefrontWebContextHelper::buildVisitorContext($request, $this->sessionManager, $this->session);
    }
    /** @return array<string, mixed> */
    private function buildBaseContext(ServerRequestInterface $request, string $tplType = 'shop_catalog'): array
    {
        $cart = StorefrontWebContextHelper::resolveActiveCart(
            $request, $this->cartService, $this->sessionManager, $this->session
        );
        $cnt = $cart !== null ? $cart->totalQuantity() : 0;
        $resolved = $this->templateResolver?->resolveViewTemplate($tplType, null);
        return array_merge(StorefrontBaseUrlResolver::buildSeoViewGlobals($request), [
            'mini_cart' => $cart, 'cart_count' => $cnt, 'cart_items_count' => $cnt, 'view_template' => $resolved,
            'customer' => StorefrontWebContextHelper::resolveCustomer(
                $request, $this->sessionManager, $this->session, $this->customerService
            ),
            'shop_theme_mode' => StorefrontThemeModeResolver::resolveThemeMode($request),
            'current_path' => $request->getUri()->getPath(),
            'compare_ids' => ShopProductComparisonService::parseIds(
                (string) ($request->getCookieParams()['shop_compare_ids'] ?? '')
            ),
            'menu_route' => $request->getAttribute('resolved_menu_route'),
            'style_config' => StorefrontThemeModeResolver::enrichStyleConfig($request, $resolved['style_config'] ?? []),
        ]);
    }
    private function resolveTwigTemplate(string $targetType, ?int $templateId, string $fallback): string
    {
        return StorefrontWebContextHelper::resolveTwigTemplate(
            $this->twig, $this->templateResolver, $targetType, $templateId, $fallback
        );
    }
    private function redirectToProducts(?ServerRequestInterface $req = null, ?string $fb = null): ResponseInterface
    {
        $target = $fb ?? (StorefrontBaseUrlResolver::resolveShopPathPrefix($req) . '/products');
        return $req !== null ? StorefrontWebContextHelper::resolveMissingCatalogEntityResponse(
            $req, $this->responseFactory, $this->twig, $this->redirectService, $this->buildBaseContext($req), $target
        ) : $this->responseFactory->createResponse(302)->withHeader('Location', $target);
    }
    /** @param array<string, mixed> $params */
    private function renderHtml(string $template, array $params, int $status = 200): ResponseInterface
    {
        if ($this->listingEnricher !== null) {
            $params = $this->listingEnricher->enrichViewParams($params, $this->omnibusService, $this->catalogService);
        } elseif (!isset($params['omnibus_map']) && $this->omnibusService !== null) {
            $params['omnibus_map'] = $this->omnibusService->resolveBatchForProductLists(
                (array) ($params['products'] ?? []), (array) ($params['featured_products'] ?? []),
                (array) ($params['newest_products'] ?? []), (array) ($params['related_products'] ?? [])
            );
        }
        $html = $this->twig->render($template, $params);
        return StorefrontWebContextHelper::createHtmlResponse($this->responseFactory, $html, $status);
    }
    private function t(string $key, string $fallback): string
    {
        return StorefrontWebContextHelper::translateLabel($this->twig, $key, $fallback);
    }
}
