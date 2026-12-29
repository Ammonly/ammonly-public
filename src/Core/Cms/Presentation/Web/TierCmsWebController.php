<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cms\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\Service\BlogEditorialEnricher;
use App\Core\Cms\Application\Service\CategoryHierarchyRouter;
use App\Core\Cms\Application\Service\CategoryTreeWalker;
use App\Core\Cms\Application\Service\CmsDisplayOptionsResolver;
use App\Core\Cms\Application\Service\CmsFormSubmissionIntakeService;
use App\Core\Cms\Application\Service\CmsRichMediaParser;
use App\Core\Cms\Domain\Contract\CategoryNodeInterface;
use App\Core\Cms\Domain\Contract\MenuRouteNodeInterface;
use App\Core\Cms\Domain\Contract\PageNodeInterface;
use App\Core\Cms\Domain\Contract\TierCmsDataProviderInterface;
use App\Core\Cms\Domain\Model\MenuPresentationParamsDto;
use App\Core\Cms\Presentation\Contract\ExtendedCmsRouteActionHandlerInterface;
use App\Core\Cms\Presentation\Service\CmsExtendedViewsAssembler;
use App\Core\Cms\Presentation\Service\CmsViewContextAssembler;
use App\Core\Security\Middleware\SecurityHeadersMiddleware;
use App\Core\Seo\Application\Service\KnowledgeGraphSchemaBuilder;
use App\Core\Seo\Application\Service\SiteIdentitySchemaBuilder;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Core\Tier\Domain\Model\AppTier;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Universal 4-Tier Web Controller rendering predefined Menu Item Views inside the active tier shell.
 */
final readonly class TierCmsWebController implements ExtendedCmsRouteActionHandlerInterface
{
    private const string HTML_TYPE = 'text/html; charset=UTF-8';
    private CmsViewContextAssembler $assembler;
    private CmsExtendedViewsAssembler $extendedAssembler;

    public function __construct(
        private TierCmsDataProviderInterface $dataProvider,
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private AppTier $tier,
        private ?ViewTemplateResolverService $templateResolver = null,
        ?CategoryHierarchyRouter $hierarchyRouter = null,
        ?KnowledgeGraphSchemaBuilder $schemaBuilder = null,
        private string $baseLayoutTwig = 'layouts/admin_main.twig',
        ?SiteIdentitySchemaBuilder $identitySchemaBuilder = null,
        private ?CmsFormSubmissionIntakeService $formIntakeService = null,
    ) {
        $hier = $hierarchyRouter ?? new CategoryHierarchyRouter(
            $dataProvider, $dataProvider, '/' . $tier->folderName()
        );
        $effSchema = $schemaBuilder ?? new KnowledgeGraphSchemaBuilder(
            defaultPublisherName: 'Ammonly ' . ucfirst($tier->value)
        );
        $publisherName = $schemaBuilder !== null
            ? $schemaBuilder->defaultPublisherName()
            : 'Ammonly ' . ucfirst($tier->value);
        $this->assembler = new CmsViewContextAssembler(
            $dataProvider, null, new CmsRichMediaParser(), $effSchema, $hier, $publisherName
        );
        $this->extendedAssembler = new CmsExtendedViewsAssembler($hier, $effSchema, $identitySchemaBuilder);
    }

    public function show(ServerRequestInterface $req, string $slug, ?int $tplId = null): ResponseInterface {
        $page = $this->dataProvider->findPageBySlug($slug, $this->resolveLocale($req));
        return $page !== null ? $this->renderArticle($req, $page, $tplId) : $this->notFound($req);
    }
    public function showById(ServerRequestInterface $req, int $pageId, ?int $tplId = null): ResponseInterface {
        $page = $this->dataProvider->findPageById($pageId);
        return $page !== null ? $this->renderArticle($req, $page, $tplId) : $this->notFound($req);
    }

    public function landingPage(
        ServerRequestInterface $request, ?MenuRouteNodeInterface $route = null, ?int $tplId = null
    ): ResponseInterface {
        $effRoute = $route ?? $this->extractMenuRoute($request);
        $eid = $effRoute?->targetEntityId();
        $heroPage = ($eid !== null && $eid > 0) ? $this->dataProvider->findPageById($eid) : null;
        $vCtx = $this->buildVisitorContext($request);
        $featured = $this->dataProvider->filterAccessiblePages(
            $this->dataProvider->getFeaturedArticles($this->resolveLocale($request), 6), $vCtx
        );
        $cats = $this->dataProvider->filterAccessibleCategories($this->dataProvider->getAllCategories(), $vCtx);
        $ctx = $this->extendedAssembler->buildLandingContext(
            $heroPage, $featured, $cats, $effRoute, ucfirst($this->tier->value), [
                'all_cats' => $cats, 'lang' => $this->resolveLocale($request),
                'prefix' => $this->resolveBasePrefix($request), 'visitor_ctx' => $vCtx,
            ]
        );

        return $this->renderView(
            $request, 'landing_page', 'cms/landing_page.twig', $tplId ?? $effRoute?->templateId(), $ctx
        );
    }

    public function categoryBlog(
        ServerRequestInterface $req, string $slug, ?int $tplId = null, string $sort = 'publish_desc', ?int $catId = null
    ): ResponseInterface {
        return $this->renderCategoryView($req, $slug, 'category_blog', 'cms/category_blog.twig', $tplId, $sort, $catId);
    }
    public function categoryList(
        ServerRequestInterface $req, string $slug, ?int $tplId = null, string $sort = 'title_asc', ?int $catId = null
    ): ResponseInterface {
        return $this->renderCategoryView($req, $slug, 'category_list', 'cms/category_list.twig', $tplId, $sort, $catId);
    }
    public function categoryTreeHub(
        ServerRequestInterface $req, string $slug, ?int $tplId = null, string $sort = 'publish_desc', ?int $catId = null
    ): ResponseInterface {
        return $this->renderCategoryView(
            $req, $slug, 'category_tree_hub', 'cms/category_tree_hub.twig', $tplId, $sort, $catId
        );
    }
    public function categoryFaq(
        ServerRequestInterface $req, string $slug, ?int $tplId = null, string $sort = 'manual_order', ?int $catId = null
    ): ResponseInterface {
        return $this->renderCategoryView($req, $slug, 'category_faq', 'cms/category_faq.twig', $tplId, $sort, $catId);
    }

    public function featuredArticles(ServerRequestInterface $request, ?int $tplId = null): ResponseInterface
    {
        $vCtx = $this->buildVisitorContext($request);
        $route = $this->extractMenuRoute($request);
        $lang = $this->resolveLocale($request);
        $articles = $this->dataProvider->filterAccessiblePages(
            $this->dataProvider->getFeaturedArticles($lang, 12), $vCtx
        );
        $pres = MenuPresentationParamsDto::fromMixed($route?->routeParams());
        $curPage = max(1, (int) ($request->getQueryParams()['page'] ?? 1));

        return $this->renderView($request, 'featured_articles', 'cms/featured_articles.twig', $tplId, [
            'articles' => $articles, 'presentation_params' => $pres, 'menu_route' => $route,
            'article_urls' => $this->extendedAssembler->buildArticleUrlMap(
                $articles, $this->dataProvider->getAllCategories(), $lang, $this->resolveBasePrefix($request), $vCtx
            ),
            'blog_pagination' => (new BlogEditorialEnricher())->paginateBlogCollection($articles, $pres, $curPage),
            'page_title' => $route?->metaTitle() ?: 'Featured Articles',
        ]);
    }

    public function taggedItems(
        ServerRequestInterface $req, ?string $tagSlug = null, ?int $tplId = null
    ): ResponseInterface {
        [$pool, $scope, $rt] = $this->loadScopedPoolAndContext($req);
        $ctx = $this->extendedAssembler->buildTaggedItemsContext($req, $pool, $tagSlug, $rt, $scope);
        return $this->renderView($req, 'tagged_items', 'cms/tagged_items.twig', $tplId ?? $rt?->templateId(), $ctx);
    }
    public function archivedArticles(
        ServerRequestInterface $req, ?int $year = null, ?int $month = null, ?int $tplId = null
    ): ResponseInterface {
        [$pool, $scope, $rt] = $this->loadScopedPoolAndContext($req);
        $ctx = $this->extendedAssembler->buildArchiveContext($req, $pool, $year, $month, $rt, $scope);
        return $this->renderView(
            $req, 'archived_articles', 'cms/archived_articles.twig', $tplId ?? $rt?->templateId(), $ctx
        );
    }

    public function contactCard(
        ServerRequestInterface $request, ?MenuRouteNodeInterface $route = null, ?int $tplId = null
    ): ResponseInterface {
        $effRoute = $route ?? $this->extractMenuRoute($request);
        $eid = $effRoute?->targetEntityId();
        $page = ($eid !== null && $eid > 0) ? $this->dataProvider->findPageById($eid) : null;
        $ctx = $this->extendedAssembler->buildContactCardContext($page, $effRoute, $this->resolveBasePrefix($request));

        return $this->renderView(
            $request, 'contact_card', 'cms/contact_card.twig', $tplId ?? $effRoute?->templateId(), $ctx
        );
    }

    public function cmsForm(
        ServerRequestInterface $req, ?MenuRouteNodeInterface $route = null, ?int $tplId = null
    ): ResponseInterface {
        $effRoute = $route ?? $this->extractMenuRoute($req);
        $eid = $effRoute?->targetEntityId();
        $page = ($eid !== null && $eid > 0) ? $this->dataProvider->findPageById($eid) : null;
        $vCtx = $this->buildVisitorContext($req);
        if ($page === null || !$this->dataProvider->canAccessRecord(
            $page->pageViewAccess(), $vCtx, $page->toAccessRow()
        )) {
            return $this->notFound($req);
        }
        $this->dataProvider->recordPageView($page->pageId());
        $ctx = $this->extendedAssembler->buildCmsFormContext(
            $page, $effRoute, $this->resolveBasePrefix($req), $this->resolveLocale($req),
            null, null, $this->tier->hasCapability('cms')
        );
        $schema = $ctx['cms_form_schema'];
        if ($schema instanceof \App\Core\Cms\Domain\Model\CmsFormSchemaDefinition) {
            $this->formIntakeService?->recordFormView($schema->formKey, $page->pageId());
        }

        return $this->renderView(
            $req, 'cms_form', 'cms/cms_form.twig',
            $tplId ?? $effRoute?->templateId() ?? $page->pageTemplateId(), $ctx
        );
    }

    public function downloadContactVcard(ServerRequestInterface $req, int $menuItemId): ResponseInterface {
        $route = $this->dataProvider->findMenuRouteById($menuItemId, $this->buildVisitorContext($req));
        return $this->extendedAssembler->createVcardResponse($this->responseFactory, $route, $menuItemId)
            ?? $this->notFound($req);
    }

    public function directoryCards(
        ServerRequestInterface $request, string $slug = '', ?int $tplId = null,
        string $sort = 'manual_order', ?int $catId = null
    ): ResponseInterface {
        $route = $this->extractMenuRoute($request);
        $modName = $route?->moduleName();
        if ($modName !== null && $modName !== '' && !in_array($modName, ['cms_pages', 'pages'], true)) {
            $vCtx = $this->buildVisitorContext($request);
            $cid = isset($vCtx['company_id']) && is_int($vCtx['company_id']) ? $vCtx['company_id'] : null;

            return $this->renderView(
                $request, 'directory_cards', 'cms/directory_cards.twig', $tplId ?? $route?->templateId(), [
                    'directory_cards'     => $this->dataProvider->loadModuleDirectoryCards($modName, $vCtx, $cid),
                    'presentation_params' => MenuPresentationParamsDto::fromMixed($route?->routeParams()),
                    'menu_route'          => $route,
                    'page_title'          => $route?->metaTitle() ?: 'Directory',
                ]
            );
        }

        return $this->renderCategoryView(
            $request, $slug, 'directory_cards', 'cms/directory_cards.twig', $tplId, $sort, $catId
        );
    }

    public function smartSearch(
        ServerRequestInterface $request, ?MenuRouteNodeInterface $route = null, ?int $tplId = null
    ): ResponseInterface {
        [$pool, $scope, $extracted] = $this->loadScopedPoolAndContext($request);
        $effRoute = $route ?? $extracted;
        $ctx = $this->extendedAssembler->buildSmartSearchContext($request, $pool, $effRoute, $scope);

        return $this->renderView(
            $request, 'smart_search', 'cms/smart_search.twig', $tplId ?? $effRoute?->templateId(), $ctx
        );
    }

    /** @return array{0: list<PageNodeInterface>, 1: array<string, mixed>, 2: ?MenuRouteNodeInterface} */
    private function loadScopedPoolAndContext(ServerRequestInterface $req): array
    {
        $vCtx = $this->buildVisitorContext($req);
        $lang = $this->resolveLocale($req);
        $pool = $this->dataProvider->filterAccessiblePages($this->dataProvider->getNavigationPages($lang), $vCtx);
        $scope = [
            'all_cats' => $this->dataProvider->getAllCategories(), 'lang' => $lang,
            'prefix' => $this->resolveBasePrefix($req), 'visitor_ctx' => $vCtx,
        ];

        return [$pool, $scope, $this->extractMenuRoute($req)];
    }

    private function renderArticle(
        ServerRequestInterface $req, PageNodeInterface $page, ?int $tplOverride
    ): ResponseInterface {
        $vCtx = $this->buildVisitorContext($req);
        $allCats = $this->dataProvider->getAllCategories();
        if (!$this->dataProvider->canAccessRecord($page->pageViewAccess(), $vCtx, $page->toAccessRow())
            || !$this->dataProvider->isCategoryIdAccessible($page->pageCategoryId(), $allCats, $vCtx)
        ) {
            return $this->notFound($req);
        }
        $this->dataProvider->recordPageView($page->pageId());
        $enriched = $this->assembler->buildArticleEnrichment(
            $req, $page, $this->extractMenuRoute($req),
            $this->resolveLocale($req), $this->resolveBasePrefix($req), ucfirst($this->tier->value), $vCtx
        );
        $effTplId = $tplOverride ?? $enriched['menu_route']?->templateId() ?? $page->pageTemplateId();
        $defaultTwig = $page->pageSchemaType() === 'BlogPosting'
            || $enriched['menu_route']?->targetType() === 'category_blog'
            ? 'cms/blog_post.twig' : 'cms/single_article.twig';
        $resp = $this->renderView($req, 'single_article', $defaultTwig, $effTplId, $enriched['view_params']);

        return $enriched['frame_origins'] !== []
            ? $resp->withHeader(
                SecurityHeadersMiddleware::INTERNAL_FRAME_SRC_HEADER, implode(' ', $enriched['frame_origins'])
            ) : $resp;
    }

    private function renderCategoryView(
        ServerRequestInterface $req, string $slug, string $targetType, string $defaultTwig,
        ?int $tplOverride, string $sort, ?int $catId
    ): ResponseInterface {
        $vCtx = $this->buildVisitorContext($req);
        $allCats = $this->dataProvider->getAllCategories();
        $visCats = $this->dataProvider->filterAccessibleCategories($allCats, $vCtx);
        $cat = $this->findCategory($visCats, $slug, $catId);
        if (($slug !== '' || ($catId ?? 0) > 0) && $cat === null) {
            return $this->notFound($req);
        }
        $effSort = ($sort === 'use_default' && $cat !== null) ? $cat->categorySortMode() : $sort;
        $catIds = $cat !== null ? CategoryTreeWalker::collectSubtreeIds($cat, $visCats) : [];
        $articles = $this->dataProvider->filterAccessiblePages(
            $this->dataProvider->getCategoryArticles($catIds, $this->resolveLocale($req), $effSort), $vCtx
        );
        $enriched = $this->assembler->buildCategoryEnrichment(
            $req, $cat, $articles, $this->extractMenuRoute($req), $targetType, [
                'fallback_title' => 'Knowledge & Articles', 'home_label' => ucfirst($this->tier->value),
                'lang' => $this->resolveLocale($req), 'prefix' => $this->resolveBasePrefix($req),
                'all_cats' => $visCats, 'visitor_ctx' => $vCtx,
            ]
        );
        /** @var ?MenuRouteNodeInterface $effMenu */
        $effMenu = $enriched['menu_route'] ?? null;

        return $this->renderView(
            $req, $targetType, $defaultTwig, $tplOverride ?? $effMenu?->templateId() ?? $cat?->categoryTemplateId(),
            $enriched
        );
    }

    /** @param array<string, mixed> $params */
    private function renderView(
        ServerRequestInterface $req, string $targetType, string $fallbackTwig, ?int $tplId, array $params
    ): ResponseInterface {
        $resolvedTpl = ($this->templateResolver ?? new ViewTemplateResolverService())
            ->resolveViewTemplate($targetType, $tplId);
        if (($params['presentation_params'] ?? null) instanceof MenuPresentationParamsDto) {
            $catNode = ($params['category'] ?? null) instanceof CategoryNodeInterface ? $params['category'] : null;
            $rtNode = ($params['menu_route'] ?? null) instanceof MenuRouteNodeInterface ? $params['menu_route'] : null;
            $pgNode = ($params['page'] ?? null) instanceof PageNodeInterface ? $params['page'] : null;
            $params['presentation_params'] = CmsDisplayOptionsResolver::resolve(
                $resolvedTpl['style_config'], $catNode, $rtNode, $pgNode
            );
        }
        $cand = (!$this->tier->hasCapability('cms') && str_starts_with($resolvedTpl['twig_template'], 'cms/'))
            ? $fallbackTwig : $resolvedTpl['twig_template'];
        $loader = $this->twig->getLoader();
        $fallbackOrSingle = $loader->exists($fallbackTwig) ? $fallbackTwig : 'cms/single_article.twig';
        $twigPath = $loader->exists($cand) ? $cand : $fallbackOrSingle;
        $html = $this->twig->render($twigPath, array_merge([
            'base_layout_twig' => $this->baseLayoutTwig, 'base_path' => $this->resolveBasePrefix($req),
            'active_tier' => $this->tier->value, 'current_path' => $req->getUri()->getPath(),
            'view_template' => $resolvedTpl, 'style_config' => $resolvedTpl['style_config'],
            'pageTitle' => (string) ($params['page_title'] ?? ''),
        ], $params));
        $res = $this->responseFactory->createResponse(200)->withHeader('Content-Type', self::HTML_TYPE);
        $res->getBody()->write($html);

        return $res;
    }

    private function notFound(ServerRequestInterface $req): ResponseInterface
    {
        $errTwig = $this->tier->hasCapability('cms') ? 'cms/404.twig' : 'layouts/error.twig';
        if (!$this->twig->getLoader()->exists($errTwig)) {
            return $this->responseFactory->createResponse(404);
        }
        $html = $this->twig->render($errTwig, [
            'status_code' => 404, 'page_title' => 'Not Found', 'base_path' => $this->resolveBasePrefix($req),
        ]);
        $res = $this->responseFactory->createResponse(404)->withHeader('Content-Type', self::HTML_TYPE);
        $res->getBody()->write($html);

        return $res;
    }

    /** @param list<CategoryNodeInterface> $cats */
    private function findCategory(array $cats, string $slug, ?int $id): ?CategoryNodeInterface {
        return CategoryTreeWalker::findBySlugOrId($cats, $slug, $id);
    }
    /** @return array<string, mixed> */
    private function buildVisitorContext(ServerRequestInterface $req): array {
        $raw = $req->getAttribute('visitor_context');
        $ctx = is_array($raw)
            ? $raw
            : ['is_authenticated' => !$this->tier->hasCapability('cms'), 'user_id' => null];
        $perm = $req->getAttribute('permission_context');
        if ($perm instanceof \App\Core\Engine\Domain\Model\PermissionContext && !isset($ctx['permission_context'])) {
            $ctx['permission_context'] = $perm;
        }
        return $ctx;
    }
    private function extractMenuRoute(ServerRequestInterface $req): ?MenuRouteNodeInterface {
        $attr = $req->getAttribute('resolved_menu_route');
        return $attr instanceof MenuRouteNodeInterface ? $attr : null;
    }
    private function resolveLocale(ServerRequestInterface $req): string {
        $attr = $req->getAttribute('active_locale') ?? $req->getAttribute('storefront_locale');
        return is_string($attr) && trim($attr) !== '' ? trim($attr) : '*';
    }
    private function resolveBasePrefix(ServerRequestInterface $req): string {
        $base = $req->getAttribute('base_path');
        return is_string($base) && $base !== '' ? rtrim($base, '/') : '/' . $this->tier->folderName();
    }
}
