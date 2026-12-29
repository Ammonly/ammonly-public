<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Pages\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');
use App\Core\Cms\Application\Service\{CategoryHierarchyRouter, CmsDisplayOptionsResolver};
use App\Core\Cms\Domain\Contract\MenuRouteNodeInterface;
use App\Core\Cms\Presentation\{Contract\ExtendedCmsRouteActionHandlerInterface, Service\CmsViewContextAssembler};
use App\Core\Security\{Middleware\SecurityHeadersMiddleware, Tier\Policy\CmsViewAccessPolicy};
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsCartService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\{SchemaOrgAndHreflangBuilder, CmsCatalogListingEnricher};
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\{CmsCatalogQueryFilterService, CmsCatalogService};
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\{CmsOmnibusPriceService, SmartSearchFinderService};
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Category;
use App\Modules\Cms\Ecommerce\Customer\Application\Service\{CmsCustomerAccountService, CmsCustomerSessionManager};
use App\Modules\Cms\Start\Settings\Infrastructure\Adapter\CmsCatalogAdapter;
use App\Modules\Cms\Start\Pages\Application\Service\{CmsContentPluginProcessor, CmsPageService};
use App\Modules\Cms\Start\Pages\Domain\Model\CmsPage;
use App\Modules\Cms\Start\Pages\Presentation\Service\{CmsArticleLocalizationService, CmsExtendedRenderer};
use App\Modules\Cms\Start\Settings\Presentation\Service\{CmsBaseUrlResolver, CmsThemeModeResolver};
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsWebContextHelper;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/** Web controller rendering public storefront CMS articles, Knowledge Base hubs, category lists, and search. */
final readonly class CmsPageWebController implements ExtendedCmsRouteActionHandlerInterface
{
    private const string DEFAULT_PAGE_TWIG = 'cms/page.twig';
    private CmsViewAccessPolicy $accessPolicy;
    private CmsViewContextAssembler $cmsAssembler;
    private CmsExtendedRenderer $extendedRenderer;
    private CmsArticleLocalizationService $localizationService;

    public function __construct(
        private CmsPageService $pageService, private ?CmsCatalogService $catalogService,
        private ?CmsCartService $cartService, private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory, private ?CmsCustomerSessionManager $sessionManager = null,
        private ?SessionInterface $session = null, private ?CmsCustomerAccountService $customerService = null,
        private ?ViewTemplateResolverService $templateResolver = null,
        ?CmsViewAccessPolicy $viewAccessPolicy = null,
        ?CmsContentPluginProcessor $contentPluginProcessor = null,
        private ?SmartSearchFinderService $searchFinder = null, ?SchemaOrgAndHreflangBuilder $seoBuilder = null,
        private ?CmsCatalogQueryFilterService $catalogFilterService = null,
        private ?CmsOmnibusPriceService $omnibusService = null,
        private ?CmsCatalogListingEnricher $listingEnricher = null, ?CategoryHierarchyRouter $hierarchyRouter = null,
    ) {
        $this->accessPolicy = $viewAccessPolicy ?? new CmsViewAccessPolicy();
        $effSeoBuilder = $seoBuilder ?? new SchemaOrgAndHreflangBuilder();
        $catalogAdapter = new CmsCatalogAdapter($catalogService, $pageService, $this->accessPolicy);
        $shortcodeExpander = $contentPluginProcessor !== null
            ? static fn(string $html, array $opts): string => $contentPluginProcessor->process($html, $opts)
            : null;
        $kgBuilder = $effSeoBuilder->knowledgeGraphBuilder();
        $this->cmsAssembler = new CmsViewContextAssembler(
            $catalogAdapter, $shortcodeExpander, $contentPluginProcessor?->richMediaParser(),
            $kgBuilder, $hierarchyRouter, $kgBuilder->defaultPublisherName()
        );
        $this->extendedRenderer = new CmsExtendedRenderer(
            $pageService, $catalogService, $twig, $responseFactory, $this->accessPolicy,
            $templateResolver, $hierarchyRouter, $kgBuilder
        );
        $this->localizationService = new CmsArticleLocalizationService(
            $pageService, $catalogService, $this->accessPolicy, $responseFactory,
            $twig, $hierarchyRouter, $effSeoBuilder, $session
        );
    }

    public function show(ServerRequestInterface $req, string $slug, ?int $tplId = null): ResponseInterface {
        $initial = $this->pageService->getPageBySlug($slug);
        $redir = $initial !== null ? $this->tryArticleLangRedirect($req, $initial) : null;
        if ($redir !== null) { return $redir; }
        $page = $this->localizationService->resolveForSlugAction(
            $req, $slug, $this->resolveRequestLocale($req, '*'), $initial
        );
        return $page !== null ? $this->renderArticlePage($req, $page, $tplId) : $this->notFound($req);
    }
    public function showById(ServerRequestInterface $req, int $pageId, ?int $tplId = null): ResponseInterface {
        $initial = $this->pageService->getPageById($pageId);
        $redir = $initial !== null ? $this->tryArticleLangRedirect($req, $initial) : null;
        if ($redir !== null) { return $redir; }
        $page = $this->localizationService->resolveForIdAction($req, $pageId, $this->resolveRequestLocale($req, '*'));
        return $page !== null ? $this->renderArticlePage($req, $page, $tplId) : $this->notFound($req);
    }

    public function categoryBlog(
        ServerRequestInterface $r, string $slug, ?int $tpl = null, string $sort = 'publish_desc', ?int $cid = null
    ): ResponseInterface {
        return $this->renderCategoryArticlesView(
            $r, $slug, 'category_blog', 'cms/category_blog.twig', $tpl, $sort, $cid
        );
    }
    public function categoryList(
        ServerRequestInterface $r, string $slug, ?int $tpl = null, string $sort = 'title_asc', ?int $cid = null
    ): ResponseInterface {
        return $this->renderCategoryArticlesView(
            $r, $slug, 'category_list', 'cms/category_list.twig', $tpl, $sort, $cid
        );
    }
    public function categoryTreeHub(
        ServerRequestInterface $r, string $slug, ?int $tpl = null, string $sort = 'publish_desc', ?int $cid = null
    ): ResponseInterface {
        return $this->renderCategoryArticlesView(
            $r, $slug, 'category_tree_hub', 'cms/category_tree_hub.twig', $tpl, $sort, $cid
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
    public function cmsForm(
        ServerRequestInterface $r, ?MenuRouteNodeInterface $rt = null, ?int $tpl = null
    ): ResponseInterface {
        return $this->extendedRenderer->renderCmsForm(
            $r, $rt ?? $this->extractMenuRoute($r), $tpl, $this->buildRenderCtx($r)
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
    ): ResponseInterface { return $this->search($r); }
    public function notFound(ServerRequestInterface $request): ResponseInterface {
        return $this->extendedRenderer->renderNotFound($this->buildCommonContext($request));
    }
    public function featuredArticles(ServerRequestInterface $r, ?int $tplId = null): ResponseInterface
    {
        $rCtx = $this->buildRenderCtx($r);
        $articles = $this->localizationService->filterPagesWithCategoryAccess(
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
        $lang = $this->resolveRequestLocale($req, CmsThemeModeResolver::resolveLanguageCode($req));
        $cid = $this->sessionManager?->getAuthenticatedCustomerId($req, $this->session);
        return $this->extendedRenderer->renderSearchSuggest($req, $this->searchFinder, $lang, $cid);
    }

    private function tryArticleLangRedirect(ServerRequestInterface $req, CmsPage $initial): ?ResponseInterface
    {
        $vCtx = $this->buildVisitorContext($req);
        return $this->localizationService->tryBuildExplicitLangRedirect(
            $req, $initial, $vCtx, $this->localizationService->resolveVisibleCategories($vCtx),
            $this->resolveShopPrefix($req)
        );
    }

    private function renderArticlePage(
        ServerRequestInterface $request, CmsPage $page, ?int $templateIdOverride
    ): ResponseInterface {
        if ($this->isCmsFormPage($page, $templateIdOverride, $this->extractMenuRoute($request))) {
            return $this->extendedRenderer->renderCmsForm(
                $request, $this->extractMenuRoute($request), $templateIdOverride, $this->buildRenderCtx($request), $page
            );
        }
        $visitorCtx = $this->buildVisitorContext($request);
        $visCats = $this->localizationService->resolveVisibleCategories($visitorCtx);
        if (!$this->localizationService->isArticleAccessible($page, $visitorCtx, $visCats)) {
            return $this->notFound($request);
        }
        ['request' => $request, 'synced_locale' => $syncedLocale, 'menu_overrides' => $menuOverrides] =
            $this->localizationService->synchronizeDirectArticleLocale($request, $page, $visitorCtx);
        $this->pageService->recordPageView($page->id);
        $commonCtx = $this->buildCommonContext($request, $visCats);
        $shopPrefix = $this->resolveShopPrefix($request);
        $activeLocale = $this->resolveRequestLocale($request, '*');
        $enriched = $this->cmsAssembler->buildArticleEnrichment(
            $request, $page, $this->extractMenuRoute($request), $activeLocale, $shopPrefix,
            CmsWebContextHelper::translateLabel($this->twig, 'breadcrumb_store', 'Store'),
            array_merge($visitorCtx, ['preloaded_pages' => $commonCtx['nav_pages']])
        );
        $locMeta = $this->localizationService->buildArticleLocalizationMetadata(
            $page, $visCats, $shopPrefix, $visitorCtx
        );
        $locOverrides = array_filter($locMeta, static fn(array $v): bool => $v !== []);
        $effectiveTplId = $templateIdOverride ?? $enriched['menu_route']?->templateId() ?? $page->templateId;
        $resolvedTpl = ($this->templateResolver ?? new ViewTemplateResolverService())
            ->resolveViewTemplate('single_article', $effectiveTplId);
        $isEditorialBlog = $effectiveTplId === null
            && ($page->schemaType === 'BlogPosting' || $enriched['menu_route']?->targetType() === 'category_blog');
        $twigPath = $this->resolveSafeTwigPath(
            $isEditorialBlog ? 'cms/blog_post.twig' : $resolvedTpl['twig_template'], self::DEFAULT_PAGE_TWIG
        );
        $styleCfg = CmsThemeModeResolver::enrichStyleConfig($request, $resolvedTpl['style_config']);
        $catNode = ($enriched['view_params']['category'] ?? null) instanceof Category
            ? $enriched['view_params']['category'] : null;
        $viewParams = array_merge($commonCtx, $enriched['view_params'], $menuOverrides, $locOverrides, [
            'base_layout_twig' => 'cms/layout.twig', 'view_template' => $resolvedTpl, 'style_config' => $styleCfg,
            'presentation_params' => CmsDisplayOptionsResolver::resolve(
                $styleCfg, $catNode, $enriched['menu_route'], $page
            ),
            'current_locale' => $this->resolveRequestLocale($request, 'en'), 'page_kind' => 'detail',
        ]);
        $rawResp = CmsWebContextHelper::createHtmlResponse(
            $this->responseFactory, $this->twig->render($twigPath, $viewParams), 200
        );
        $resp = $this->localizationService->attachSyncedCookieIfNeeded($request, $rawResp, $syncedLocale);

        return $enriched['frame_origins'] !== []
            ? $resp->withHeader(
                SecurityHeadersMiddleware::INTERNAL_FRAME_SRC_HEADER, implode(' ', $enriched['frame_origins'])
            ) : $resp;
    }

    private function renderCategoryArticlesView(
        ServerRequestInterface $req, string $slug, string $type, string $defTwig,
        ?int $tplOverride, string $sort, ?int $cid = null
    ): ResponseInterface {
        $vCtx = $this->buildVisitorContext($req);
        $allCats = $this->catalogService?->getAllCategories() ?? [];
        $rawTarget = CmsWebContextHelper::findCategoryInTree($allCats, $slug, $cid);
        $visCats = $this->catalogService?->filterAccessibleCategories($allCats, $this->accessPolicy, $vCtx) ?? [];
        $curCat = CmsWebContextHelper::findCategoryInTree($visCats, $slug, $cid);
        $isDenied = ($rawTarget !== null && !$this->accessPolicy->canAccess($rawTarget->viewAccess, $vCtx))
            || ($this->catalogService !== null && ($slug !== '' || ($cid ?? 0) > 0) && $curCat === null);
        if ($isDenied) {
            return $this->notFound($req);
        }
        $prefix = $this->resolveShopPrefix($req);
        $langRedir = $this->localizationService->tryBuildCategoryLangRedirect($req, $curCat, $visCats, $vCtx, $prefix);
        if ($langRedir !== null) {
            return $langRedir;
        }
        ['request' => $req, 'synced_locale' => $syncedLoc, 'menu_overrides' => $menuOv] =
            $this->localizationService->synchronizeDirectCategoryLocale($req, $curCat, $vCtx);
        $articles = $this->loadCategoryArticles($req, $curCat, $sort, $vCtx, $visCats);
        $fbTitle = CmsWebContextHelper::translateLabel($this->twig, 'knowledge_blog_title', 'Knowledge & Blog');
        $enriched = $this->cmsAssembler->buildCategoryEnrichment(
            $req, $curCat, $articles, $this->extractMenuRoute($req), $type, [
                'fallback_title' => $fbTitle, 'lang' => $this->resolveRequestLocale($req, '*'), 'prefix' => $prefix,
                'home_label' => CmsWebContextHelper::translateLabel($this->twig, 'breadcrumb_store', 'Store'),
                'all_cats' => $visCats, 'visitor_ctx' => $vCtx,
            ]
        );
        /** @var ?MenuRouteNodeInterface $effMenu */
        $effMenu = $enriched['menu_route'] ?? null;
        $resolved = ($this->templateResolver ?? new ViewTemplateResolverService())
            ->resolveViewTemplate($type, $tplOverride ?? $effMenu?->templateId() ?? $curCat?->templateId);
        $twigPath = $this->resolveSafeTwigPath($resolved['twig_template'], $defTwig);
        $locOv = $this->localizationService->buildCategoryLocalizationOverrides($curCat, $visCats, $prefix, $vCtx);
        $styleCfg = CmsThemeModeResolver::enrichStyleConfig($req, $resolved['style_config']);
        $pres = CmsDisplayOptionsResolver::resolve($styleCfg, $curCat, $effMenu, null);
        $curPage = max(1, (int) ($req->getQueryParams()['page'] ?? 1));
        $blogPag = (new \App\Core\Cms\Application\Service\BlogEditorialEnricher())
            ->paginateBlogCollection($articles, $pres, $curPage);
        $html = $this->twig->render($twigPath, array_merge(
            $this->buildCommonContext($req, $visCats), $enriched, $menuOv, $locOv, [
                'base_layout_twig' => 'cms/layout.twig', 'view_template' => $resolved, 'style_config' => $styleCfg,
                'presentation_params' => $pres, 'blog_pagination' => $blogPag,
                'current_locale' => $this->resolveRequestLocale($req, 'en'), 'page_kind' => 'listing',
            ]
        ));

        $rawResp = CmsWebContextHelper::createHtmlResponse($this->responseFactory, $html, 200);

        return $this->localizationService->attachSyncedCookieIfNeeded($req, $rawResp, $syncedLoc);
    }

    /** @param array<string, mixed> $vCtx @param list<Category> $visCats @return list<CmsPage> */
    private function loadCategoryArticles(
        ServerRequestInterface $req, ?Category $cat, string $sort, array $vCtx, array $visCats = []
    ): array {
        $effSort = ($sort === 'use_default' && $cat !== null) ? $cat->defaultSortMode : $sort;
        $ids = $cat !== null ? CmsWebContextHelper::collectCategorySubtreeIds($cat, $visCats) : [];
        $lang = $this->resolveRequestLocale($req, '*');
        $raw = $ids !== []
            ? $this->pageService->getCategoryArticles($ids, $lang, $effSort)
            : $this->pageService->getNavigationPages($lang);

        return $this->localizationService->filterPagesWithCategoryAccess($raw, $vCtx);
    }

    /** @param list<Category>|null $cats @return array<string, mixed> */
    private function buildCommonContext(ServerRequestInterface $req, ?array $cats = null): array
    {
        $vCtx = $this->buildVisitorContext($req);
        $cart = CmsWebContextHelper::resolveActiveCart(
            $req, $this->cartService, $this->sessionManager, $this->session
        );
        $nav = $this->localizationService->filterPagesWithCategoryAccess(
            $this->pageService->getNavigationPages($this->resolveRequestLocale($req, '*')), $vCtx
        );
        $vis = $cats ?? $this->localizationService->resolveVisibleCategories($vCtx);
        $qty = $cart !== null ? $cart->totalQuantity() : 0;

        return array_merge(CmsBaseUrlResolver::buildSeoViewGlobals($req), [
            'nav_pages' => $nav, 'mini_cart' => $cart, 'cart_count' => $qty, 'cart_items_count' => $qty,
            'categories' => $vis, 'shop_theme_mode' => CmsThemeModeResolver::resolveThemeMode($req),
            'customer' => CmsWebContextHelper::resolveCustomer(
                $req, $this->sessionManager, $this->session, $this->customerService
            ),
            'base_path' => $this->resolveShopPrefix($req), 'active_tier' => 'cms',
            'current_path' => $req->getUri()->getPath(),
        ]);
    }

    /** @return array{common: array<string, mixed>, visitor: array<string, mixed>, lang: string, prefix: string} */
    private function buildRenderCtx(ServerRequestInterface $r): array
    {
        return [
            'common' => $this->buildCommonContext($r), 'visitor' => $this->buildVisitorContext($r),
            'lang' => $this->resolveRequestLocale($r, '*'), 'prefix' => $this->resolveShopPrefix($r),
        ];
    }

    /** @return array{is_authenticated: bool, user_id: ?int} */
    private function buildVisitorContext(ServerRequestInterface $r): array {
        return CmsWebContextHelper::buildVisitorContext($r, $this->sessionManager, $this->session);
    }
    private function resolveRequestLocale(ServerRequestInterface $r, string $fb): string {
        $attr = $r->getAttribute('storefront_locale');
        return is_string($attr) && trim($attr) !== '' ? trim($attr) : $fb;
    }
    private function extractMenuRoute(ServerRequestInterface $r): ?MenuRouteNodeInterface {
        $attr = $r->getAttribute('resolved_menu_route');
        return $attr instanceof MenuRouteNodeInterface ? $attr : null;
    }
    private function isCmsFormPage(CmsPage $page, ?int $tplOverride, ?MenuRouteNodeInterface $route): bool
    {
        $hasSchema = $page->formSchemaJson !== null && trim($page->formSchemaJson) !== '';
        if ($route?->targetType() === 'cms_form' || $hasSchema) { return true; }
        $tid = $tplOverride ?? $route?->templateId() ?? $page->templateId;
        return $tid !== null && ($this->templateResolver ?? new ViewTemplateResolverService())
            ->resolveViewTemplate('cms_form', $tid)['template_id'] === $tid;
    }
    private function resolveShopPrefix(ServerRequestInterface $request): string {
        return CmsBaseUrlResolver::resolveShopPathPrefix($request);
    }
    private function resolveSafeTwigPath(string $pref, string $fb): string {
        $l = $this->twig->getLoader();
        if ($l->exists($pref)) { return $pref; }
        return $l->exists($fb) ? $fb : self::DEFAULT_PAGE_TWIG;
    }
}
