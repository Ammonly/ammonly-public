<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Pages\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\Service\CategoryHierarchyRouter;
use App\Core\Cms\Domain\Contract\MenuRouteNodeInterface;
use App\Core\Cms\Presentation\Contract\ExtendedCmsRouteActionHandlerInterface;
use App\Core\Cms\Presentation\Service\CmsViewContextAssembler;
use App\Core\Security\Middleware\SecurityHeadersMiddleware;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Modules\Shop\Cart\Application\Service\ShopCartService;
use App\Modules\Shop\Catalog\Application\Service\SchemaOrgAndHreflangBuilder;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogListingEnricher;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogQueryFilterService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Catalog\Application\Service\ShopOmnibusPriceService;
use App\Modules\Shop\Catalog\Application\Service\SmartSearchFinderService;
use App\Modules\Shop\Catalog\Domain\Model\Category;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerAccountService;
use App\Modules\Shop\Customer\Application\Service\ShopCustomerSessionManager;
use App\Modules\Shop\Infrastructure\Adapter\ShopCmsCatalogAdapter;
use App\Modules\Shop\Pages\Application\Service\CmsContentPluginProcessor;
use App\Modules\Shop\Pages\Application\Service\ShopPageService;
use App\Modules\Shop\Pages\Domain\Model\ShopPage;
use App\Modules\Shop\Pages\Presentation\Service\ShopCmsExtendedRenderer;
use App\Modules\Shop\Presentation\Service\StorefrontThemeModeResolver;
use App\Modules\Shop\Presentation\Service\StorefrontWebContextHelper;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/** Web controller rendering public storefront CMS articles, Knowledge Base hubs, category lists, and search. */
final readonly class ShopPageWebController implements ExtendedCmsRouteActionHandlerInterface
{
    private const string DEFAULT_PAGE_TWIG = 'shop/page.twig';
    private StorefrontViewAccessPolicy $accessPolicy;
    private CmsViewContextAssembler $cmsAssembler;
    private ShopCmsExtendedRenderer $extendedRenderer;

    public function __construct(
        private ShopPageService $pageService, private ?ShopCatalogService $catalogService,
        private ?ShopCartService $cartService, private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory, private ?ShopCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null, private ?ShopCustomerAccountService $customerService = null,
        private ?ViewTemplateResolverService $templateResolver = null,
        ?StorefrontViewAccessPolicy $viewAccessPolicy = null,
        ?CmsContentPluginProcessor $contentPluginProcessor = null,
        private ?SmartSearchFinderService $searchFinder = null, ?SchemaOrgAndHreflangBuilder $seoBuilder = null,
        private ?ShopCatalogQueryFilterService $catalogFilterService = null,
        private ?ShopOmnibusPriceService $omnibusService = null,
        private ?ShopCatalogListingEnricher $listingEnricher = null, ?CategoryHierarchyRouter $hierarchyRouter = null,
    ) {
        $this->accessPolicy = $viewAccessPolicy ?? new StorefrontViewAccessPolicy();
        $catalogAdapter = new ShopCmsCatalogAdapter($catalogService, $pageService, $this->accessPolicy);
        $shortcodeExpander = $contentPluginProcessor !== null
            ? static fn(string $html, array $opts): string => $contentPluginProcessor->process($html, $opts)
            : null;
        $kgBuilder = ($seoBuilder ?? new SchemaOrgAndHreflangBuilder())->knowledgeGraphBuilder();
        $this->cmsAssembler = new CmsViewContextAssembler(
            $catalogAdapter, $shortcodeExpander, $contentPluginProcessor?->richMediaParser(),
            $kgBuilder, $hierarchyRouter, 'Ammonly Store'
        );
        $this->extendedRenderer = new ShopCmsExtendedRenderer(
            $pageService, $catalogService, $twig, $responseFactory, $this->accessPolicy,
            $templateResolver, $hierarchyRouter, $kgBuilder
        );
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
        ServerRequestInterface $r, string $slug, ?int $tpl = null, string $sort = 'publish_desc', ?int $cid = null
    ): ResponseInterface {
        return $this->renderCategoryArticlesView(
            $r, $slug, 'category_blog', 'shop/cms/category_blog.twig', $tpl, $sort, $cid
        );
    }

    public function categoryList(
        ServerRequestInterface $r, string $slug, ?int $tpl = null, string $sort = 'title_asc', ?int $cid = null
    ): ResponseInterface {
        return $this->renderCategoryArticlesView(
            $r, $slug, 'category_list', 'shop/cms/category_list.twig', $tpl, $sort, $cid
        );
    }

    public function categoryTreeHub(
        ServerRequestInterface $r, string $slug, ?int $tpl = null, string $sort = 'publish_desc', ?int $cid = null
    ): ResponseInterface {
        return $this->renderCategoryArticlesView(
            $r, $slug, 'category_tree_hub', 'shop/cms/category_tree_hub.twig', $tpl, $sort, $cid
        );
    }

    public function categoryFaq(
        ServerRequestInterface $r, string $slug, ?int $tpl = null, string $sort = 'manual_order', ?int $cid = null
    ): ResponseInterface {
        return $this->renderCategoryArticlesView($r, $slug, 'category_faq', 'cms/category_faq.twig', $tpl, $sort, $cid);
    }

    public function landingPage(
        ServerRequestInterface $r, ?MenuRouteNodeInterface $rt = null, ?int $tpl = null
    ): ResponseInterface {
        return $this->extendedRenderer->renderLanding(
            $r, $rt ?? $this->extractMenuRoute($r), $tpl,
            $this->buildCommonContext($r), $this->buildVisitorContext($r), $this->resolveRequestLocale($r, '*')
        );
    }

    public function taggedItems(ServerRequestInterface $r, ?string $tag = null, ?int $tpl = null): ResponseInterface
    {
        return $this->extendedRenderer->renderTagged(
            $r, $tag, $this->extractMenuRoute($r), $tpl, $this->buildRenderCtx($r)
        );
    }

    public function archivedArticles(
        ServerRequestInterface $r, ?int $y = null, ?int $m = null, ?int $tpl = null
    ): ResponseInterface {
        return $this->extendedRenderer->renderArchive(
            $r, $y, $m, $this->extractMenuRoute($r), $tpl, $this->buildRenderCtx($r)
        );
    }

    public function contactCard(
        ServerRequestInterface $r, ?MenuRouteNodeInterface $rt = null, ?int $tpl = null
    ): ResponseInterface {
        return $this->extendedRenderer->renderContactCard(
            $r, $rt ?? $this->extractMenuRoute($r), $tpl, $this->buildCommonContext($r), $this->resolveShopPrefix($r)
        );
    }

    public function downloadContactVcard(ServerRequestInterface $r, int $menuItemId): ResponseInterface
    {
        return $this->extendedRenderer->renderVcard($this->extractMenuRoute($r), $menuItemId) ?? $this->notFound($r);
    }

    public function directoryCards(
        ServerRequestInterface $r, string $slug = '', ?int $tpl = null, string $sort = 'manual_order', ?int $cid = null
    ): ResponseInterface {
        return $this->extendedRenderer->renderSupplierDirectory(
            $r, $this->extractMenuRoute($r), $tpl, $this->buildCommonContext($r), $this->resolveShopPrefix($r)
        ) ?? $this->renderCategoryArticlesView(
            $r, $slug, 'directory_cards', 'cms/directory_cards.twig', $tpl, $sort, $cid
        );
    }

    public function smartSearch(
        ServerRequestInterface $r, ?MenuRouteNodeInterface $rt = null, ?int $tpl = null
    ): ResponseInterface {
        return $this->search($r);
    }

    public function featuredArticles(ServerRequestInterface $r, ?int $tplId = null): ResponseInterface
    {
        $rCtx = $this->buildRenderCtx($r);
        $articles = $this->filterPagesWithCategoryAccess(
            $this->pageService->getFeaturedArticles($rCtx['lang'], 9), $rCtx['visitor']
        );

        return $this->extendedRenderer->renderFeatured($r, $articles, $this->extractMenuRoute($r), $tplId, $rCtx);
    }

    public function search(ServerRequestInterface $request): ResponseInterface
    {
        $rawLang = trim((string) ($request->getQueryParams()['lang'] ?? ''));
        $lang = $rawLang !== '' ? $rawLang : $this->resolveRequestLocale($request, '*');

        return $this->extendedRenderer->renderStorefrontSearch(
            $request, $this->buildCommonContext($request), $this->buildVisitorContext($request), $lang, [
                'finder' => $this->searchFinder, 'filter_service' => $this->catalogFilterService,
                'omnibus' => $this->omnibusService, 'enricher' => $this->listingEnricher,
            ]
        );
    }

    public function searchSuggest(ServerRequestInterface $req): ResponseInterface
    {
        $lang = $this->resolveRequestLocale($req, StorefrontThemeModeResolver::resolveLanguageCode($req));
        $cid = $this->sessionManager?->getAuthenticatedCustomerId($req, $this->session);

        return $this->extendedRenderer->renderSearchSuggest($req, $this->searchFinder, $lang, $cid);
    }

    public function notFound(ServerRequestInterface $request): ResponseInterface
    {
        return $this->extendedRenderer->renderNotFound($this->buildCommonContext($request));
    }

    private function renderArticlePage(
        ServerRequestInterface $request, ShopPage $page, ?int $templateIdOverride
    ): ResponseInterface {
        $visitorCtx = $this->buildVisitorContext($request);
        if (!$this->isArticleAccessible($page, $visitorCtx)) {
            return $this->notFound($request);
        }
        $this->pageService->recordPageView($page->id);
        $commonCtx = $this->buildCommonContext($request);
        $homeLabel = StorefrontWebContextHelper::translateLabel($this->twig, 'breadcrumb_store', 'Store');
        $enriched = $this->cmsAssembler->buildArticleEnrichment(
            $request, $page, $this->extractMenuRoute($request),
            $this->resolveRequestLocale($request, '*'), $this->resolveShopPrefix($request), $homeLabel,
            array_merge($visitorCtx, ['preloaded_pages' => $commonCtx['nav_pages']])
        );
        $effectiveTplId = $templateIdOverride ?? $enriched['menu_route']?->templateId() ?? $page->templateId;
        $resolvedTpl = ($this->templateResolver ?? new ViewTemplateResolverService())
            ->resolveViewTemplate('single_article', $effectiveTplId);
        $isEditorialBlog = $effectiveTplId === null
            && ($page->schemaType === 'BlogPosting' || $enriched['menu_route']?->targetType() === 'category_blog');
        $preferredTwig = $isEditorialBlog ? 'cms/blog_post.twig' : $resolvedTpl['twig_template'];
        $twigPath = $this->resolveSafeTwigPath($preferredTwig, self::DEFAULT_PAGE_TWIG);
        $styleCfg = StorefrontThemeModeResolver::enrichStyleConfig($request, $resolvedTpl['style_config']);
        $viewParams = array_merge($commonCtx, $enriched['view_params'], [
            'base_layout_twig' => 'shop/layout.twig', 'style_config' => $styleCfg, 'view_template' => $resolvedTpl,
        ]);
        $resp = $this->htmlResponse($this->twig->render($twigPath, $viewParams), 200);

        return $enriched['frame_origins'] !== []
            ? $resp->withHeader(
                SecurityHeadersMiddleware::INTERNAL_FRAME_SRC_HEADER, implode(' ', $enriched['frame_origins'])
            ) : $resp;
    }

    /** @param array<string, mixed> $visitorCtx */
    private function isArticleAccessible(ShopPage $page, array $visitorCtx): bool
    {
        if (!$this->accessPolicy->canAccess($page->viewAccess, $visitorCtx, $page->toArray())) {
            return false;
        }
        return $page->categoryId === null || $this->catalogService === null
            || $this->catalogService->isCategoryIdAccessible(
                $page->categoryId, $this->catalogService->getAllCategories(), $this->accessPolicy, $visitorCtx
            );
    }

    private function renderCategoryArticlesView(
        ServerRequestInterface $req, string $slug, string $type, string $defTwig,
        ?int $tplOverride, string $sort, ?int $cid = null
    ): ResponseInterface {
        $vCtx = $this->buildVisitorContext($req);
        $allCats = $this->catalogService?->getAllCategories() ?? [];
        $rawTarget = StorefrontWebContextHelper::findCategoryInTree($allCats, $slug, $cid);
        if ($rawTarget !== null && !$this->accessPolicy->canAccess($rawTarget->viewAccess, $vCtx)) {
            return $this->notFound($req);
        }
        $visCats = $this->catalogService?->filterAccessibleCategories($allCats, $this->accessPolicy, $vCtx) ?? [];
        $curCat = StorefrontWebContextHelper::findCategoryInTree($visCats, $slug, $cid);
        if ($this->catalogService !== null && ($slug !== '' || ($cid ?? 0) > 0) && $curCat === null) {
            return $this->notFound($req);
        }
        $articles = $this->loadCategoryArticles($req, $curCat, $sort, $vCtx);
        $fbTitle = StorefrontWebContextHelper::translateLabel($this->twig, 'knowledge_blog_title', 'Knowledge & Blog');
        $enriched = $this->cmsAssembler->buildCategoryEnrichment(
            $req, $curCat, $articles, $this->extractMenuRoute($req), $type, [
                'fallback_title' => $fbTitle,
                'home_label' => StorefrontWebContextHelper::translateLabel($this->twig, 'breadcrumb_store', 'Store'),
                'lang' => $this->resolveRequestLocale($req, '*'), 'prefix' => $this->resolveShopPrefix($req),
                'all_cats' => $allCats, 'visitor_ctx' => $vCtx,
            ]
        );
        /** @var ?MenuRouteNodeInterface $effMenu */
        $effMenu = $enriched['menu_route'] ?? null;
        $resolved = ($this->templateResolver ?? new ViewTemplateResolverService())
            ->resolveViewTemplate($type, $tplOverride ?? $effMenu?->templateId() ?? $curCat?->templateId);
        $twigPath = $this->resolveSafeTwigPath($resolved['twig_template'], $defTwig);
        $styleCfg = StorefrontThemeModeResolver::enrichStyleConfig($req, $resolved['style_config']);

        return $this->htmlResponse($this->twig->render($twigPath, array_merge(
            $this->buildCommonContext($req, $visCats), $enriched, [
                'base_layout_twig' => 'shop/layout.twig', 'style_config' => $styleCfg, 'view_template' => $resolved,
            ]
        )), 200);
    }

    /** @param array<string, mixed> $vCtx @return list<ShopPage> */
    private function loadCategoryArticles(ServerRequestInterface $req, ?Category $cat, string $sort, array $vCtx): array
    {
        $effSort = ($sort === 'use_default' && $cat !== null) ? $cat->defaultSortMode : $sort;
        $ids = $cat !== null ? StorefrontWebContextHelper::collectCategorySubtreeIds($cat) : [];
        $lang = $this->resolveRequestLocale($req, '*');
        $raw = $ids !== []
            ? $this->pageService->getCategoryArticles($ids, $lang, $effSort)
            : $this->pageService->getNavigationPages($lang);
        return $this->filterPagesWithCategoryAccess($raw, $vCtx);
    }

    /** @param list<ShopPage> $pages @param array<string, mixed> $vCtx @return list<ShopPage> */
    private function filterPagesWithCategoryAccess(array $pages, array $vCtx): array
    {
        $filtered = $this->pageService->filterAccessiblePages($pages, $this->accessPolicy, $vCtx);
        if ($this->catalogService === null) {
            return $filtered;
        }
        $all = $this->catalogService->getAllCategories();
        return array_values(array_filter($filtered, fn(ShopPage $p): bool =>
            $this->catalogService->isCategoryIdAccessible($p->categoryId, $all, $this->accessPolicy, $vCtx)));
    }

    /** @param list<Category>|null $cats @return array<string, mixed> */
    private function buildCommonContext(ServerRequestInterface $req, ?array $cats = null): array
    {
        $vCtx = $this->buildVisitorContext($req);
        $cart = StorefrontWebContextHelper::resolveActiveCart(
            $req, $this->cartService, $this->sessionManager, $this->session
        );
        $nav = $this->filterPagesWithCategoryAccess(
            $this->pageService->getNavigationPages($this->resolveRequestLocale($req, '*')), $vCtx
        );
        $vis = $cats ?? ($this->catalogService?->filterAccessibleCategories(
            $this->catalogService->getAllCategories(), $this->accessPolicy, $vCtx
        ) ?? []);
        $qty = $cart !== null ? $cart->totalQuantity() : 0;
        $seo = \App\Modules\Shop\Presentation\Service\StorefrontBaseUrlResolver::buildSeoViewGlobals($req);
        return array_merge($seo, [
            'nav_pages' => $nav, 'mini_cart' => $cart, 'cart_count' => $qty, 'cart_items_count' => $qty,
            'categories' => $vis, 'shop_theme_mode' => StorefrontThemeModeResolver::resolveThemeMode($req),
            'customer' => StorefrontWebContextHelper::resolveCustomer(
                $req, $this->sessionManager, $this->session, $this->customerService
            ),
            'base_path' => $this->resolveShopPrefix($req),
            'active_tier' => 'shop',
            'current_path' => $req->getUri()->getPath(),
        ]);
    }

    /**
     * @return array{common: array<string, mixed>, visitor: array{is_authenticated: bool, user_id: ?int},
     *     lang: string, prefix: string}
     */
    private function buildRenderCtx(ServerRequestInterface $r): array
    {
        return [
            'common' => $this->buildCommonContext($r), 'visitor' => $this->buildVisitorContext($r),
            'lang' => $this->resolveRequestLocale($r, '*'), 'prefix' => $this->resolveShopPrefix($r),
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
    private function extractMenuRoute(ServerRequestInterface $request): ?MenuRouteNodeInterface
    {
        $attr = $request->getAttribute('resolved_menu_route');
        return $attr instanceof MenuRouteNodeInterface ? $attr : null;
    }
    private function resolveShopPrefix(ServerRequestInterface $request): string
    {
        $path = $request->getUri()->getPath();
        $isShopProfile = (defined('AMMONLY_APP_PROFILE') && constant('AMMONLY_APP_PROFILE') === 'shop')
            || ($_SERVER['AMMONLY_APP_PROFILE'] ?? ($_ENV['AMMONLY_APP_PROFILE'] ?? '')) === 'shop';

        return ($path === '/shop' || str_starts_with($path, '/shop/') || !$isShopProfile) ? '/shop' : '';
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
