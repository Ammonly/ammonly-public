<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Pages\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Catalog\Application\Service\SchemaOrgAndHreflangBuilder;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogListingEnricher;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogQueryFilterService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Catalog\Application\Service\ShopOmnibusPriceService;
use App\Modules\Shop\Catalog\Application\Service\ShopProductComparisonService;
use App\Modules\Shop\Catalog\Application\Service\SmartSearchFinderService;
use App\Modules\Shop\Catalog\Domain\Model\Category;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAccountService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Pages\Application\Service\CmsContentPluginProcessor;
use App\Modules\Shop\Pages\Application\Service\ShopPageService;
use App\Modules\Shop\Pages\Domain\Model\ShopPage;
use App\Modules\Shop\Presentation\Block\ArticleTocPluginBlock;
use App\Modules\Shop\Presentation\DTO\ResolvedMenuRouteDto;
use App\Modules\Shop\Presentation\Service\StorefrontThemeModeResolver;
use App\Modules\Shop\Presentation\Service\StorefrontWebContextHelper;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/** Web controller rendering public storefront CMS articles, blogs, category lists, search, and 404 pages. */
final readonly class ShopPageWebController
{
    private const string DEFAULT_PAGE_TWIG = 'shop/page.twig';
    private StorefrontViewAccessPolicy $accessPolicy;

    public function __construct(
        private ShopPageService $pageService, private ?ShopCatalogService $catalogService,
        private ?ShopCartService $cartService, private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory, private ?ShopCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null, private ?ShopCustomerAccountService $customerService = null,
        private ?ViewTemplateResolverService $templateResolver = null,
        ?StorefrontViewAccessPolicy $viewAccessPolicy = null,
        private ?CmsContentPluginProcessor $contentPluginProcessor = null,
        private ?SmartSearchFinderService $searchFinder = null,
        private ?SchemaOrgAndHreflangBuilder $seoBuilder = null,
        private ?ShopCatalogQueryFilterService $catalogFilterService = null,
        private ?ShopOmnibusPriceService $omnibusService = null,
        private ?ShopCatalogListingEnricher $listingEnricher = null
    ) {
        $this->accessPolicy = $viewAccessPolicy ?? new StorefrontViewAccessPolicy();
    }

    public function show(ServerRequestInterface $req, string $slug, ?int $tplId = null): ResponseInterface
    {
        $lang = $this->resolveRequestLocale($req, '*');
        $page = $this->pageService->getPageBySlug($slug, $lang !== '*' ? $lang : null);
        return $page !== null ? $this->renderArticlePage($req, $page, $tplId) : $this->notFound($req);
    }

    public function showById(ServerRequestInterface $req, int $pageId, ?int $tplId = null): ResponseInterface
    {
        $page = $this->pageService->getPageById($pageId);
        $lang = $this->resolveRequestLocale($req, '*');
        if ($page !== null && $lang !== '*' && $page->languageCode !== '*' && $page->languageCode !== $lang) {
            $page = $this->pageService->getPageBySlug($page->slug, $lang) ?? $page;
        }
        return $page !== null ? $this->renderArticlePage($req, $page, $tplId) : $this->notFound($req);
    }

    public function categoryBlog(
        ServerRequestInterface $req, string $slug, ?int $tplId = null,
        string $sort = 'publish_desc', ?int $catId = null
    ): ResponseInterface {
        return $this->renderCategoryArticlesView(
            $req, $slug, 'category_blog', 'shop/cms/category_blog.twig', $tplId, $sort, $catId
        );
    }

    public function categoryList(
        ServerRequestInterface $req, string $slug, ?int $tplId = null,
        string $sort = 'title_asc', ?int $catId = null
    ): ResponseInterface {
        return $this->renderCategoryArticlesView(
            $req, $slug, 'category_list', 'shop/cms/category_list.twig', $tplId, $sort, $catId
        );
    }

    public function featuredArticles(ServerRequestInterface $request, ?int $tplId = null): ResponseInterface
    {
        $lang = $this->resolveRequestLocale($request, '*');
        $visitorCtx = $this->buildVisitorContext($request);
        $rawFeatured = $this->pageService->getFeaturedArticles($lang, 9);
        $articles = $this->filterPagesWithCategoryAccess($rawFeatured, $visitorCtx);
        $resolvedTpl = ($this->templateResolver ?? new ViewTemplateResolverService())
            ->resolveViewTemplate('featured_articles', $tplId);
        $twigPath = $this->resolveSafeTwigPath($resolvedTpl['twig_template'], 'shop/cms/featured_articles.twig');
        $title = StorefrontWebContextHelper::translateLabel(
            $this->twig,
            'featured_articles_title',
            'Featured Articles'
        );
        return $this->htmlResponse($this->twig->render($twigPath, array_merge($this->buildCommonContext($request), [
            'articles' => $articles, 'page_title' => $title, 'view_template' => $resolvedTpl,
            'style_config' => StorefrontThemeModeResolver::enrichStyleConfig($request, $resolvedTpl['style_config']),
        ])), 200);
    }

    public function search(ServerRequestInterface $request): ResponseInterface
    {
        $qParams = $request->getQueryParams();
        $query = trim((string) ($qParams['q'] ?? $qParams['search'] ?? ''));
        $rawLang = trim((string) ($qParams['lang'] ?? ''));
        $lang = $rawLang !== '' ? $rawLang : $this->resolveRequestLocale($request, '*');
        $visitorCtx = $this->buildVisitorContext($request);
        $searchResults = $this->searchFinder !== null
            ? $this->searchFinder->search($query, $lang, $visitorCtx['is_authenticated'], $visitorCtx['user_id'])
            : ['query' => $query, 'total_count' => 0, 'items' => []];
        $catalogState = ShopCatalogListingEnricher::buildSearchCatalogState(
            $this->catalogService, $this->catalogFilterService, $this->accessPolicy,
            $qParams, $visitorCtx, $lang, StorefrontWebContextHelper::resolveCatalogPerPage($this->twig)
        );
        $compareIds = ShopProductComparisonService::parseIds(
            (string) ($request->getCookieParams()['shop_compare_ids'] ?? '')
        );
        $baseTitle = StorefrontWebContextHelper::translateLabel($this->twig, 'search_results_title', 'Search');
        $params = array_merge($this->buildCommonContext($request), $catalogState, [
            'search_results' => $searchResults, 'compare_ids' => $compareIds,
            'page_title' => $query !== '' ? $baseTitle . ': ' . $query : $baseTitle,
        ]);
        if ($this->listingEnricher !== null) {
            $params = $this->listingEnricher->enrichViewParams($params, $this->omnibusService, $this->catalogService);
        } elseif ($this->omnibusService !== null && !empty($params['products'])) {
            $params['omnibus_map'] = $this->omnibusService->resolveBatchForProductLists((array) $params['products']);
        }
        return $this->htmlResponse(
            $this->twig->render($this->resolveSafeTwigPath('shop/search.twig', self::DEFAULT_PAGE_TWIG), $params), 200
        );
    }

    public function searchSuggest(ServerRequestInterface $request): ResponseInterface
    {
        $query = trim((string) ($request->getQueryParams()['q'] ?? ''));
        if (mb_strlen($query) < 2 || $this->searchFinder === null
            || !$this->twig->getLoader()->exists('shop/partials/search_suggestions.twig')
        ) {
            return $this->htmlResponse('', 200);
        }
        $lang = $this->resolveRequestLocale($request, StorefrontThemeModeResolver::resolveLanguageCode($request));
        $cid = $this->sessionManager?->getAuthenticatedCustomerId($request, $this->session);
        $results = $this->searchFinder->search($query, $lang, $cid !== null, $cid, 4);
        return $this->htmlResponse(
            $this->twig->render('shop/partials/search_suggestions.twig', ['search_results' => $results]), 200
        );
    }

    public function notFound(ServerRequestInterface $request): ResponseInterface
    {
        $title = StorefrontWebContextHelper::translateLabel($this->twig, 'page_not_found_title', 'Page Not Found');
        $ctx = array_merge($this->buildCommonContext($request), ['page_title' => $title]);
        return $this->htmlResponse($this->twig->render('shop/404.twig', $ctx), 404);
    }

    private function renderArticlePage(
        ServerRequestInterface $request, ShopPage $page, ?int $templateIdOverride
    ): ResponseInterface {
        $visitorCtx = $this->buildVisitorContext($request);
        if (!$this->isArticleAccessible($page, $visitorCtx)) {
            return $this->notFound($request);
        }

        $menuRoute = $this->extractMenuRoute($request);
        $this->pageService->recordPageView($page->id);
        [$page, $headings] = $this->enrichArticleContentAndToc($page, $request, $menuRoute, $visitorCtx);

        $effectiveTemplateId = $templateIdOverride ?? $menuRoute->templateId ?? $page->templateId;
        $resolvedTpl = ($this->templateResolver ?? new ViewTemplateResolverService())
            ->resolveViewTemplate('single_article', $effectiveTemplateId);
        $twigPath = $this->resolveSafeTwigPath($resolvedTpl['twig_template'], self::DEFAULT_PAGE_TWIG);

        $canonicalUrl = $page->canonicalUrl ?: ('/shop/' . ltrim($page->slug, '/'));
        $schemaJsonLd = ($this->seoBuilder ?? new SchemaOrgAndHreflangBuilder())
            ->buildArticleJsonLd($page, $canonicalUrl);
        $sidebarPos = $menuRoute !== null && $menuRoute->sidebarPosition !== 'default'
            ? $menuRoute->sidebarPosition : $page->effectiveSidebarPosition('left');
        $styleCfg = StorefrontThemeModeResolver::enrichStyleConfig($request, $resolvedTpl['style_config']);

        return $this->htmlResponse($this->twig->render($twigPath, array_merge($this->buildCommonContext($request), [
            'page' => $page, 'contentHtml' => $page->content, 'article_headings' => $headings,
            'menu_route' => $menuRoute, 'sidebar_position' => $sidebarPos,
            'page_title' => $menuRoute?->metaTitle ?: ($page->metaTitle ?: $page->title),
            'meta_description' => $menuRoute?->metaDescription ?: ($page->metaDescription ?: $page->excerpt),
            'meta_robots' => $menuRoute?->metaRobots ?: $page->metaRobots,
            'canonical_url' => $canonicalUrl, 'style_config' => $styleCfg,
            'view_template' => $resolvedTpl, 'schema_json_ld' => $schemaJsonLd,
        ])), 200);
    }

    /** @param array<string, mixed> $visitorCtx */
    private function isArticleAccessible(ShopPage $page, array $visitorCtx): bool
    {
        if (!$this->accessPolicy->canAccess($page->viewAccess, $visitorCtx, $page->toArray())) {
            return false;
        }
        if ($page->categoryId === null || $this->catalogService === null) {
            return true;
        }

        return $this->catalogService->isCategoryIdAccessible(
            $page->categoryId, $this->catalogService->getAllCategories(), $this->accessPolicy, $visitorCtx
        );
    }

    /**
     * @param array<string, mixed> $visitorCtx
     * @return array{0: ShopPage, 1: list<array{id: string, text: string, level: int}>}
     */
    private function enrichArticleContentAndToc(
        ShopPage $page, ServerRequestInterface $request, ?ResolvedMenuRouteDto $menuRoute, array $visitorCtx
    ): array {
        $contentHtml = $page->content;
        $hasShortcodes = str_contains($contentHtml, '{{')
            || str_contains($contentHtml, '{loadposition')
            || str_contains($contentHtml, '{loadmodule');

        if ($this->contentPluginProcessor !== null && $hasShortcodes) {
            $lang = $page->languageCode !== '*' ? $page->languageCode : $this->resolveRequestLocale($request, 'pl');
            $contentHtml = $this->contentPluginProcessor->process($contentHtml, [
                'language_code' => $lang, 'active_menu_id' => $menuRoute?->menuItemId, 'visitor_context' => $visitorCtx,
            ]);
        }
        $tocData = ArticleTocPluginBlock::injectHeadingAnchors($contentHtml);
        if ($tocData['html'] !== $page->content) {
            $page = $page->withProcessedContent($tocData['html']);
        }

        return [$page, $tocData['headings']];
    }

    private function renderCategoryArticlesView(
        ServerRequestInterface $request, string $categorySlug, string $targetType, string $defaultTwig,
        ?int $templateIdOverride, string $sortMode, ?int $categoryId = null
    ): ResponseInterface {
        $visitorCtx = $this->buildVisitorContext($request);
        $allCategories = $this->catalogService?->getAllCategories() ?? [];
        $rawTarget = StorefrontWebContextHelper::findCategoryInTree($allCategories, $categorySlug, $categoryId);
        if ($rawTarget !== null && !$this->accessPolicy->canAccess($rawTarget->viewAccess, $visitorCtx)) {
            return $this->notFound($request);
        }
        $visibleCategories = $this->catalogService?->filterAccessibleCategories(
            $allCategories, $this->accessPolicy, $visitorCtx
        ) ?? [];
        $currentCategory = StorefrontWebContextHelper::findCategoryInTree(
            $visibleCategories, $categorySlug, $categoryId
        );
        $hasTarget = $categorySlug !== '' || ($categoryId !== null && $categoryId > 0);
        if ($this->catalogService !== null && $hasTarget && $currentCategory === null) {
            return $this->notFound($request);
        }
        $articles = $this->loadCategoryArticles($request, $currentCategory, $sortMode, $visitorCtx);
        $menuRoute = $this->extractMenuRoute($request);
        $effectiveTplId = $templateIdOverride ?? $menuRoute->templateId ?? $currentCategory?->templateId;
        $resolvedTpl = ($this->templateResolver ?? new ViewTemplateResolverService())
            ->resolveViewTemplate($targetType, $effectiveTplId);
        $twigPath = $this->resolveSafeTwigPath($resolvedTpl['twig_template'], $defaultTwig);

        return $this->htmlResponse($this->twig->render($twigPath, array_merge(
            $this->buildCommonContext($request, $visibleCategories),
            $this->buildCategoryViewContext($request, $currentCategory, $articles, $menuRoute, $resolvedTpl)
        )), 200);
    }

    /**
     * @param array<string, mixed> $visitorCtx
     * @return list<ShopPage>
     */
    private function loadCategoryArticles(
        ServerRequestInterface $request, ?Category $cat, string $sortMode, array $visitorCtx
    ): array {
        $effectiveSort = ($sortMode === 'use_default' && $cat !== null) ? $cat->defaultSortMode : $sortMode;
        $catIds = $cat !== null ? StorefrontWebContextHelper::collectCategorySubtreeIds($cat) : [];
        $lang = $this->resolveRequestLocale($request, '*');
        $raw = $catIds !== []
            ? $this->pageService->getCategoryArticles($catIds, $lang, $effectiveSort)
            : $this->pageService->getNavigationPages($lang);

        return $this->filterPagesWithCategoryAccess($raw, $visitorCtx);
    }

    /**
     * @param list<ShopPage>       $pages
     * @param array<string, mixed> $visitorCtx
     * @return list<ShopPage>
     */
    private function filterPagesWithCategoryAccess(array $pages, array $visitorCtx): array
    {
        $filtered = $this->pageService->filterAccessiblePages($pages, $this->accessPolicy, $visitorCtx);
        if ($this->catalogService === null) {
            return $filtered;
        }
        $allCats = $this->catalogService->getAllCategories();

        return array_values(array_filter(
            $filtered,
            fn(ShopPage $p): bool => $this->catalogService->isCategoryIdAccessible(
                $p->categoryId, $allCats, $this->accessPolicy, $visitorCtx
            )
        ));
    }

    /** @param list<ShopPage> $articles @param array<string, mixed> $resolvedTpl @return array<string, mixed> */
    private function buildCategoryViewContext(
        ServerRequestInterface $request, ?Category $cat, array $articles,
        ?ResolvedMenuRouteDto $menuRoute, array $resolvedTpl
    ): array {
        $sidebarPos = $menuRoute !== null && $menuRoute->sidebarPosition !== 'default'
            ? $menuRoute->sidebarPosition : ($cat?->effectiveSidebarPosition('none') ?? 'none');
        $catName = $cat !== null ? $cat->categoryName
            : StorefrontWebContextHelper::translateLabel($this->twig, 'knowledge_blog_title', 'Knowledge & Blog');
        $catRobots = $cat !== null ? $cat->metaRobots : 'index, follow';
        return [
            'category' => $cat, 'subcategories' => ($cat !== null && $cat->showSubcategories) ? $cat->children : [],
            'articles' => $articles, 'menu_route' => $menuRoute, 'sidebar_position' => $sidebarPos,
            'page_title' => $menuRoute?->metaTitle ?: ($cat?->metaTitle ?: $catName),
            'meta_description' => $menuRoute?->metaDescription ?: ($cat?->metaDescription ?: $cat?->description),
            'meta_robots' => $menuRoute?->metaRobots ?: $catRobots, 'canonical_url' => $cat?->canonicalUrl,
            'style_config' => StorefrontThemeModeResolver::enrichStyleConfig($request, $resolvedTpl['style_config']),
            'view_template' => $resolvedTpl,
        ];
    }

    /** @param list<Category>|null $categories @return array<string, mixed> */
    private function buildCommonContext(ServerRequestInterface $request, ?array $categories = null): array
    {
        $visitorCtx = $this->buildVisitorContext($request);
        $miniCart = StorefrontWebContextHelper::resolveActiveCart(
            $request, $this->cartService, $this->sessionManager, $this->session
        );
        $lang = $this->resolveRequestLocale($request, '*');
        $navPages = $this->filterPagesWithCategoryAccess($this->pageService->getNavigationPages($lang), $visitorCtx);
        $visibleCategories = $categories ?? ($this->catalogService !== null
            ? $this->catalogService->filterAccessibleCategories(
                $this->catalogService->getAllCategories(), $this->accessPolicy, $visitorCtx
            )
            : []);
        $qty = $miniCart !== null ? $miniCart->totalQuantity() : 0;
        return [
            'nav_pages' => $navPages, 'mini_cart' => $miniCart, 'cart_count' => $qty, 'cart_items_count' => $qty,
            'categories' => $visibleCategories,
            'customer' => StorefrontWebContextHelper::resolveCustomer(
                $request, $this->sessionManager, $this->session, $this->customerService
            ),
            'shop_theme_mode' => StorefrontThemeModeResolver::resolveThemeMode($request),
            'current_path' => $request->getUri()->getPath(),
        ];
    }

    /** @return array{is_authenticated: bool, user_id: ?int} */
    private function buildVisitorContext(ServerRequestInterface $request): array
    {
        return StorefrontWebContextHelper::buildVisitorContext($request, $this->sessionManager, $this->session);
    }
    private function resolveRequestLocale(ServerRequestInterface $request, string $fallback): string
    {
        $attr = $request->getAttribute('storefront_locale');
        return is_string($attr) && trim($attr) !== '' ? trim($attr) : $fallback;
    }
    private function extractMenuRoute(ServerRequestInterface $request): ?ResolvedMenuRouteDto
    {
        $attr = $request->getAttribute('resolved_menu_route');
        return $attr instanceof ResolvedMenuRouteDto ? $attr : null;
    }
    private function resolveSafeTwigPath(string $preferred, string $fallback): string
    {
        $loader = $this->twig->getLoader();
        if ($loader->exists($preferred)) {
            return $preferred;
        }
        return $loader->exists($fallback) ? $fallback : self::DEFAULT_PAGE_TWIG;
    }
    private function htmlResponse(string $html, int $status): ResponseInterface
    {
        return StorefrontWebContextHelper::createHtmlResponse($this->responseFactory, $html, $status);
    }
}
