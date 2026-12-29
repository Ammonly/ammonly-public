<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Pages\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\Service\BlogEditorialEnricher;
use App\Core\Cms\Application\Service\CategoryHierarchyRouter;
use App\Core\Cms\Application\Service\CmsFormSubmissionIntakeService;
use App\Core\Cms\Domain\Contract\MenuRouteNodeInterface;
use App\Core\Cms\Domain\Model\DirectoryCardItemDto;
use App\Core\Cms\Domain\Model\MenuPresentationParamsDto;
use App\Core\Cms\Presentation\Service\CmsExtendedViewsAssembler;
use App\Core\Security\Tier\Policy\CmsViewAccessPolicy;
use App\Core\Seo\Application\Service\KnowledgeGraphSchemaBuilder;
use App\Core\Seo\Application\Service\SiteIdentitySchemaBuilder;
use App\Core\Template\Application\Service\ViewTemplateResolverService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogListingEnricher;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogQueryFilterService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsOmnibusPriceService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsProductComparisonService;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\SmartSearchFinderService;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\CmsSupplier;
use App\Modules\Cms\Start\Pages\Application\Service\CmsPageService;
use App\Modules\Cms\Start\Pages\Domain\Model\CmsPage;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsThemeModeResolver;
use App\Modules\Cms\Start\Settings\Presentation\Service\CmsWebContextHelper;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Renders extended predefined CMS menu views (`landing_page`, `featured_articles`,
 * `tagged_items`, `archived_articles`, `contact_card`, `directory_cards`, and vCard) inside the Storefront shell.
 */
final readonly class CmsExtendedRenderer
{
    private const string DEFAULT_SHOP_PREFIX = '/cms';
    private CmsExtendedViewsAssembler $assembler;

    public function __construct(
        private CmsPageService $pageService,
        private ?CmsCatalogService $catalogService,
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private CmsViewAccessPolicy $accessPolicy,
        private ?ViewTemplateResolverService $templateResolver = null,
        ?CategoryHierarchyRouter $hierarchyRouter = null,
        ?KnowledgeGraphSchemaBuilder $schemaBuilder = null,
        private ?SiteIdentitySchemaBuilder $identitySchemaBuilder = null,
        private ?CmsFormSubmissionIntakeService $formIntakeService = null,
    ) {
        $this->assembler = new CmsExtendedViewsAssembler($hierarchyRouter, $schemaBuilder, $identitySchemaBuilder);
    }

    /** @param array<string, mixed> $commonCtx @param array<string, mixed> $visitorCtx */
    public function renderLanding(
        ServerRequestInterface $req, ?MenuRouteNodeInterface $route, ?int $tplId,
        array $commonCtx, array $visitorCtx, string $lang
    ): ResponseInterface {
        $eid = $route?->targetEntityId();
        $rawHero = ($eid !== null && $eid > 0) ? $this->pageService->getPageById($eid) : null;
        $hero = ($rawHero !== null && $this->pageService->isPageAccessible(
            $rawHero, $this->accessPolicy, $visitorCtx, $this->catalogService
        )) ? $rawHero : null;
        $featured = $this->pageService->filterAccessiblePages(
            $this->pageService->getFeaturedArticles($lang, 6), $this->accessPolicy, $visitorCtx, $this->catalogService
        );
        $cats = $this->catalogService?->filterAccessibleCategories(
            $this->catalogService->getAllCategories(), $this->accessPolicy, $visitorCtx
        ) ?? [];
        $prefix = array_key_exists('base_path', $commonCtx)
            ? (string) $commonCtx['base_path']
            : self::DEFAULT_SHOP_PREFIX;
        $globals = $this->twig->getGlobals();
        $sfCfg = is_array($globals['storefront_config'] ?? null) ? $globals['storefront_config'] : [];
        $effIdentity = $this->identitySchemaBuilder ?? SiteIdentitySchemaBuilder::fromIdentityConfigMap(
            $sfCfg + ['app_name' => $sfCfg['app_name'] ?? ($globals['app_name'] ?? 'Ammonly Store')],
            '',
            $lang,
            'Ammonly Store'
        );
        $ctx = $this->assembler->buildLandingContext($hero, $featured, $cats, $route, 'Storefront', [
            'all_cats'                => $cats,
            'lang'                    => $lang,
            'prefix'                  => $prefix,
            'visitor_ctx'             => $visitorCtx,
            'base_url'                => trim((string) ($globals['app_base_url'] ?? '')),
            'search_url_template'     => rtrim($prefix, '/') . '/search?q={search_term_string}',
            'contact_email'           => trim((string) ($sfCfg['contact_email'] ?? '')),
            'contact_phone'           => trim((string) ($sfCfg['contact_phone'] ?? '')),
            'identity_schema_builder' => $effIdentity,
        ]);

        return $this->renderShopCms(
            $req, 'landing_page', 'cms/landing_page.twig', $tplId ?? $route?->templateId(), $commonCtx, $ctx
        );
    }

    /**
     * @param list<CmsPage>       $articles
     * @param array<string, mixed> $renderCtx
     */
    public function renderFeatured(
        ServerRequestInterface $req,
        array $articles,
        ?MenuRouteNodeInterface $route,
        ?int $tplId,
        array $renderCtx,
    ): ResponseInterface {
        /** @var array<string, mixed> $commonCtx */
        $commonCtx = is_array($renderCtx['common'] ?? null) ? $renderCtx['common'] : [];
        /** @var array<string, mixed> $visitorCtx */
        $visitorCtx = is_array($renderCtx['visitor'] ?? null) ? $renderCtx['visitor'] : [];
        $lang = (string) ($renderCtx['lang'] ?? '*');
        $prefix = (string) ($renderCtx['prefix'] ?? self::DEFAULT_SHOP_PREFIX);
        $cats = $this->catalogService?->getAllCategories() ?? [];
        $pres = MenuPresentationParamsDto::fromMixed($route?->routeParams());
        $curPage = max(1, (int) ($req->getQueryParams()['page'] ?? 1));
        $fbTitle = CmsWebContextHelper::translateLabel(
            $this->twig, 'featured_articles_title', 'Featured Articles'
        );
        $ctx = [
            'articles'            => $articles,
            'article_urls'        => $this->assembler->buildArticleUrlMap(
                $articles, $cats, $lang, $prefix, $visitorCtx
            ),
            'blog_pagination'     => (new BlogEditorialEnricher())->paginateBlogCollection($articles, $pres, $curPage),
            'presentation_params' => $pres,
            'menu_route'          => $route,
            'page_title'          => $route?->metaTitle() ?: $fbTitle,
        ];

        return $this->renderShopCms(
            $req, 'featured_articles', 'cms/featured_articles.twig',
            $tplId ?? $route?->templateId(), $commonCtx, $ctx
        );
    }

    /** @param array<string, mixed> $renderCtx */
    public function renderTagged(
        ServerRequestInterface $req,
        ?string $tagSlug,
        ?MenuRouteNodeInterface $route,
        ?int $tplId,
        array $renderCtx,
    ): ResponseInterface {
        /** @var array<string, mixed> $commonCtx */
        $commonCtx = is_array($renderCtx['common'] ?? null) ? $renderCtx['common'] : [];
        /** @var array<string, mixed> $visitorCtx */
        $visitorCtx = is_array($renderCtx['visitor'] ?? null) ? $renderCtx['visitor'] : [];
        $lang = (string) ($renderCtx['lang'] ?? '*');
        $pool = $this->pageService->filterAccessiblePages(
            $this->pageService->getNavigationPages($lang), $this->accessPolicy, $visitorCtx, $this->catalogService
        );
        $ctx = $this->assembler->buildTaggedItemsContext($req, $pool, $tagSlug, $route, [
            'all_cats'    => $this->catalogService?->getAllCategories() ?? [],
            'lang'        => $lang,
            'prefix'      => (string) ($renderCtx['prefix'] ?? self::DEFAULT_SHOP_PREFIX),
            'visitor_ctx' => $visitorCtx,
        ]);

        return $this->renderShopCms(
            $req, 'tagged_items', 'cms/tagged_items.twig', $tplId ?? $route?->templateId(), $commonCtx, $ctx
        );
    }

    /** @param array<string, mixed> $renderCtx */
    public function renderArchive(
        ServerRequestInterface $req,
        ?int $year,
        ?int $month,
        ?MenuRouteNodeInterface $route,
        ?int $tplId,
        array $renderCtx,
    ): ResponseInterface {
        /** @var array<string, mixed> $commonCtx */
        $commonCtx = is_array($renderCtx['common'] ?? null) ? $renderCtx['common'] : [];
        /** @var array<string, mixed> $visitorCtx */
        $visitorCtx = is_array($renderCtx['visitor'] ?? null) ? $renderCtx['visitor'] : [];
        $lang = (string) ($renderCtx['lang'] ?? '*');
        $pool = $this->pageService->filterAccessiblePages(
            $this->pageService->getNavigationPages($lang), $this->accessPolicy, $visitorCtx, $this->catalogService
        );
        $ctx = $this->assembler->buildArchiveContext($req, $pool, $year, $month, $route, [
            'all_cats'    => $this->catalogService?->getAllCategories() ?? [],
            'lang'        => $lang,
            'prefix'      => (string) ($renderCtx['prefix'] ?? self::DEFAULT_SHOP_PREFIX),
            'visitor_ctx' => $visitorCtx,
        ]);

        return $this->renderShopCms(
            $req, 'archived_articles', 'cms/archived_articles.twig', $tplId ?? $route?->templateId(), $commonCtx, $ctx
        );
    }

    /** @param array<string, mixed> $commonCtx @param array<string, mixed> $visitorCtx */
    public function renderContactCard(
        ServerRequestInterface $req, ?MenuRouteNodeInterface $route, ?int $tplId, array $commonCtx, string $prefix,
        array $visitorCtx = []
    ): ResponseInterface {
        $eid = $route?->targetEntityId();
        $rawPage = ($eid !== null && $eid > 0) ? $this->pageService->getPageById($eid) : null;
        $effVisitor = $visitorCtx !== []
            ? $visitorCtx
            : ['is_authenticated' => !empty($commonCtx['customer']), 'identity_space' => 'customer'];
        $page = ($rawPage !== null && $this->pageService->isPageAccessible(
            $rawPage, $this->accessPolicy, $effVisitor, $this->catalogService
        )) ? $rawPage : null;
        $ctx = $this->assembler->buildContactCardContext($page, $route, $prefix);

        return $this->renderShopCms(
            $req, 'contact_card', 'cms/contact_card.twig', $tplId ?? $route?->templateId(), $commonCtx, $ctx
        );
    }

    /** @param array<string, mixed> $renderCtx */
    public function renderCmsForm(
        ServerRequestInterface $req,
        ?MenuRouteNodeInterface $route,
        ?int $tplId,
        array $renderCtx,
        ?CmsPage $explicitPage = null,
    ): ResponseInterface {
        /** @var array<string, mixed> $commonCtx */
        $commonCtx = is_array($renderCtx['common'] ?? null) ? $renderCtx['common'] : [];
        /** @var array<string, mixed> $visitorCtx */
        $visitorCtx = is_array($renderCtx['visitor'] ?? null) ? $renderCtx['visitor'] : [];
        $lang = (string) ($renderCtx['lang'] ?? 'en');
        $prefix = (string) ($renderCtx['prefix'] ?? self::DEFAULT_SHOP_PREFIX);
        $eid = $route?->targetEntityId();
        $rawPage = $explicitPage ?? (($eid !== null && $eid > 0) ? $this->pageService->getPageById($eid) : null);
        $effVisitor = $visitorCtx !== []
            ? $visitorCtx
            : ['is_authenticated' => !empty($commonCtx['customer']), 'identity_space' => 'customer'];
        if ($rawPage === null || !$this->pageService->isPageAccessible(
            $rawPage, $this->accessPolicy, $effVisitor, $this->catalogService
        )) {
            return $this->renderNotFound($commonCtx);
        }
        $this->pageService->recordPageView($rawPage->id);
        $ctx = $this->assembler->buildCmsFormContext($rawPage, $route, $prefix, $lang, null, null, true);
        $schema = $ctx['cms_form_schema'];
        if ($schema instanceof \App\Core\Cms\Domain\Model\CmsFormSchemaDefinition) {
            $this->formIntakeService?->recordFormView($schema->formKey, $rawPage->id);
        }

        return $this->renderShopCms(
            $req, 'cms_form', 'cms/cms_form.twig',
            $tplId ?? $route?->templateId() ?? $rawPage->templateId, $commonCtx, $ctx
        );
    }

    public function renderVcard(?MenuRouteNodeInterface $route, int $menuItemId): ?ResponseInterface
    {
        return $this->assembler->createVcardResponse($this->responseFactory, $route, $menuItemId);
    }

    /** @param array<string, mixed> $commonCtx */
    public function renderSupplierDirectory(
        ServerRequestInterface $req, ?MenuRouteNodeInterface $route, ?int $tplId, array $commonCtx, string $prefix
    ): ?ResponseInterface {
        $mod = strtolower((string) ($route?->moduleName() ?? ''));
        if (!in_array($mod, ['suppliers', 'cms_suppliers'], true) || $this->catalogService === null) {
            return null;
        }
        $cards = array_map(
            static fn(CmsSupplier $s): DirectoryCardItemDto => new DirectoryCardItemDto(
                id: $s->id, title: $s->name, description: $s->description, imageUrl: $s->logoUrl,
                websiteUrl: $s->website, detailUrl: rtrim($prefix, '/') . '/supplier/' . rawurlencode($s->slug)
            ),
            $this->catalogService->getSuppliers()
        );
        $ctx = [
            'directory_cards'     => $cards,
            'presentation_params' => MenuPresentationParamsDto::fromMixed($route?->routeParams()),
            'menu_route'          => $route,
            'page_title'          => $route?->metaTitle() ?: 'Partners & Brands',
        ];

        return $this->renderShopCms(
            $req, 'directory_cards', 'cms/directory_cards.twig', $tplId ?? $route?->templateId(), $commonCtx, $ctx
        );
    }

    /**
     * @param array<string, mixed>                         $commonCtx
     * @param array{is_authenticated: bool, user_id: ?int} $visitorCtx
     * @param array<string, mixed>                         $searchDeps
     */
    public function renderStorefrontSearch(
        ServerRequestInterface $req,
        array $commonCtx,
        array $visitorCtx,
        string $lang,
        array $searchDeps,
    ): ResponseInterface {
        $qParams = $req->getQueryParams();
        $query = trim((string) ($qParams['q'] ?? $qParams['search'] ?? ''));
        /** @var ?SmartSearchFinderService $finder */
        $finder = $searchDeps['finder'] ?? null;
        /** @var ?CmsCatalogQueryFilterService $filterSvc */
        $filterSvc = $searchDeps['filter_service'] ?? null;
        /** @var ?CmsOmnibusPriceService $omnibus */
        $omnibus = $searchDeps['omnibus'] ?? null;
        /** @var ?CmsCatalogListingEnricher $enricher */
        $enricher = $searchDeps['enricher'] ?? null;

        $searchResults = $finder !== null
            ? $finder->search($query, $lang, $visitorCtx['is_authenticated'], $visitorCtx['user_id'])
            : ['query' => $query, 'total_count' => 0, 'items' => []];
        $catalogState = CmsCatalogListingEnricher::buildSearchCatalogState(
            $this->catalogService, $filterSvc, $this->accessPolicy,
            $qParams, $visitorCtx, $lang, CmsWebContextHelper::resolveCatalogPerPage($this->twig)
        );
        $compareIds = CmsProductComparisonService::parseIds(
            (string) ($req->getCookieParams()['shop_compare_ids'] ?? '')
        );
        $baseTitle = CmsWebContextHelper::translateLabel($this->twig, 'search_results_title', 'Search');
        $params = array_merge($commonCtx, $catalogState, [
            'search_results' => $searchResults, 'compare_ids' => $compareIds,
            'page_title' => $query !== '' ? $baseTitle . ': ' . $query : $baseTitle,
        ]);
        if ($enricher !== null) {
            $params = $enricher->enrichViewParams($params, $omnibus, $this->catalogService);
        } elseif ($omnibus !== null && !empty($params['products'])) {
            $params['omnibus_map'] = $omnibus->resolveBatchForProductLists((array) $params['products']);
        }
        return $this->renderShopCms($req, 'smart_search', 'cms/search.twig', null, $commonCtx, $params);
    }

    public function renderSearchSuggest(
        ServerRequestInterface $req,
        ?SmartSearchFinderService $finder,
        string $lang,
        ?int $customerId,
    ): ResponseInterface {
        $query = trim((string) ($req->getQueryParams()['q'] ?? ''));
        if (mb_strlen($query) < 2 || $finder === null
            || !$this->twig->getLoader()->exists('cms/partials/search_suggestions.twig')
        ) {
            return CmsWebContextHelper::createHtmlResponse($this->responseFactory, '', 200);
        }
        $html = $this->twig->render('cms/partials/search_suggestions.twig', [
            'search_results' => $finder->search(
                $query, $lang, $customerId !== null, $customerId, 4, recordTelemetry: false
            ),
        ]);

        return CmsWebContextHelper::createHtmlResponse($this->responseFactory, $html, 200);
    }

    /** @param array<string, mixed> $commonCtx */
    public function renderNotFound(array $commonCtx): ResponseInterface
    {
        $title = CmsWebContextHelper::translateLabel($this->twig, 'page_not_found_title', 'Page Not Found');
        $html = $this->twig->render('cms/404.twig', array_merge($commonCtx, ['page_title' => $title]));

        return CmsWebContextHelper::createHtmlResponse($this->responseFactory, $html, 404);
    }

    /** @param array<string, mixed> $commonCtx @param array<string, mixed> $viewCtx */
    private function renderShopCms(
        ServerRequestInterface $req, string $type, string $fallbackTwig, ?int $tplId,
        array $commonCtx, array $viewCtx
    ): ResponseInterface {
        $resolved = ($this->templateResolver ?? new ViewTemplateResolverService())->resolveViewTemplate($type, $tplId);
        $loader = $this->twig->getLoader();
        $fallbackOrPage = $loader->exists($fallbackTwig) ? $fallbackTwig : 'cms/page.twig';
        $twigPath = $loader->exists($resolved['twig_template']) ? $resolved['twig_template'] : $fallbackOrPage;
        $html = $this->twig->render($twigPath, array_merge($commonCtx, [
            'base_layout_twig' => 'cms/layout.twig',
            'view_template'    => $resolved,
            'style_config'     => CmsThemeModeResolver::enrichStyleConfig($req, $resolved['style_config']),
        ], $viewCtx));
        $res = $this->responseFactory->createResponse(200)->withHeader('Content-Type', 'text/html; charset=UTF-8');
        $res->getBody()->write($html);

        return $res;
    }
}
