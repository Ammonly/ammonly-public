<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cms\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\Service\BlogEditorialEnricher;
use App\Core\Cms\Application\Service\CategoryHierarchyRouter;
use App\Core\Cms\Application\Service\CategoryTreeMenuBuilder;
use App\Core\Cms\Application\Service\CategoryTreeWalker;
use App\Core\Cms\Application\Service\CmsRichMediaParser;
use App\Core\Cms\Application\Service\HeadingAnchorInjector;
use App\Core\Cms\Domain\Contract\CategoryNodeInterface;
use App\Core\Cms\Domain\Contract\CmsContentCatalogProviderInterface;
use App\Core\Cms\Domain\Contract\MenuRouteNodeInterface;
use App\Core\Cms\Domain\Contract\PageNodeInterface;
use App\Core\Cms\Domain\Model\MenuPresentationParamsDto;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Seo\Application\Service\KnowledgeGraphSchemaBuilder;
use App\Shared\Http\Psr7HostHeaderNormalizer;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Closure;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Tier-agnostic CMS & Knowledge Base View Context Assembler.
 */
final readonly class CmsViewContextAssembler
{
    /** @param ?Closure(string, array<string, mixed>): string $shortcodeExpander */
    public function __construct(
        private ?CmsContentCatalogProviderInterface $catalogProvider = null,
        private ?Closure $shortcodeExpander = null, private ?CmsRichMediaParser $richMediaParser = null,
        private ?KnowledgeGraphSchemaBuilder $schemaBuilder = null,
        private ?CategoryHierarchyRouter $hierarchyRouter = null, private string $publisherName = 'Ammonly',
    ) {
    }

    /**
     * @param array<string, mixed> $visitorCtx
     * @return array{
     *     view_params: array<string, mixed>, frame_origins: list<string>, menu_route: ?MenuRouteNodeInterface
     * }
     */
    public function buildArticleEnrichment(
        ServerRequestInterface $request, PageNodeInterface $page, ?MenuRouteNodeInterface $explicitMenuRoute,
        string $lang, string $basePrefix, string $homeLabel, array $visitorCtx
    ): array {
        $allCats = $this->catalogProvider?->getAllCategories() ?? [];
        $menuRoute = $explicitMenuRoute
            ?? $this->hierarchyRouter?->resolveMenuRouteForArticle($page, $allCats, $lang, $visitorCtx);
        $rawContent = $page->pageContent();
        [$processedPage, $headings] = $this->processArticleContentAndToc($page, $lang, $menuRoute, $visitorCtx);
        $catId = $page->pageCategoryId();
        $category = $catId !== null ? CategoryTreeWalker::findById($allCats, $catId) : null;
        $canonicalUrl = $this->resolveArticleCanonicalUrl($processedPage, $allCats, $lang, $basePrefix, $visitorCtx);
        $breadcrumbs = $this->resolveBreadcrumbs($request, $category, $processedPage, [
            'all_cats' => $allCats, 'lang' => $lang, 'prefix' => $basePrefix,
            'home_label' => $homeLabel, 'visitor_ctx' => $visitorCtx,
        ]);
        $videos = $this->richMediaParser?->extractEmbeddedVideos(
            $rawContent, $processedPage->pageTitle(), $processedPage->pagePublishUp() ?? $processedPage->pageCreatedAt()
        ) ?? [];
        $frameOrigins = $this->richMediaParser?->collectAllowedFrameOrigins($rawContent) ?? [];
        $schemaJsonLd = $this->schemaBuilder?->buildArticleGraphJsonLd(
            $processedPage, $canonicalUrl, $breadcrumbs, $videos, $category?->categoryTitle(),
            $this->publisherName, $this->resolveRequestBaseUrl($request)
        ) ?? '';
        $sidebarPos = ($menuRoute !== null && $menuRoute->sidebarPosition() !== 'default')
            ? $menuRoute->sidebarPosition() : $processedPage->effectiveSidebarPosition('left');
        $editorial = $this->resolveArticleEditorialLinks($processedPage, $allCats, $lang, $basePrefix, $visitorCtx);
        $docsTree = $this->buildDocsSidebarTree($request, $processedPage, $menuRoute, $lang, $basePrefix, $visitorCtx);
        $descCandidates = [
            $menuRoute?->metaDescription(), $processedPage->pageMetaDescription(), $processedPage->pageExcerpt(),
        ];

        return [
            'menu_route' => $menuRoute, 'frame_origins' => $frameOrigins,
            'view_params' => array_merge([
                'page' => $processedPage, 'category' => $category, 'contentHtml' => $processedPage->pageContent(),
                'article_headings' => $headings, 'breadcrumbs' => $breadcrumbs, 'menu_route' => $menuRoute,
                'docs_sidebar_tree' => $docsTree, 'sidebar_position' => $sidebarPos,
                'presentation_params' => MenuPresentationParamsDto::fromMixed($menuRoute?->routeParams()),
                'page_title' => $this->coalesceText([
                    $menuRoute?->metaTitle(), $processedPage->pageMetaTitle(), $processedPage->pageTitle(),
                ]),
                'meta_description' => $this->coalesceNullable($descCandidates),
                'meta_robots' => $menuRoute?->metaRobots() ?: $processedPage->pageMetaRobots(),
                'canonical_url' => $canonicalUrl, 'schema_json_ld' => $schemaJsonLd,
            ], $editorial),
        ];
    }

    /** @param list<PageNodeInterface> $articles @param array<string, mixed> $ctx @return array<string, mixed> */
    public function buildCategoryEnrichment(
        ServerRequestInterface $request, ?CategoryNodeInterface $cat, array $articles,
        ?MenuRouteNodeInterface $explicitMenuRoute, string $targetType, array $ctx
    ): array {
        /** @var list<CategoryNodeInterface> $allCats */
        $allCats = $ctx['all_cats'] ?? [];
        /** @var array<string, mixed> $visitorCtx */
        $visitorCtx = $ctx['visitor_ctx'] ?? [];
        $lang = (string) ($ctx['lang'] ?? '*');
        $basePrefix = (string) ($ctx['prefix'] ?? '');

        $menuRoute = $this->resolveEffectiveCategoryMenuRoute($cat, $explicitMenuRoute, $allCats, $lang, $visitorCtx);
        $sidebarPos = $this->resolveCategorySidebarPosition($cat, $menuRoute, $targetType);
        $catName = $cat !== null ? $cat->categoryTitle() : (string) ($ctx['fallback_title'] ?? 'Knowledge & Blog');
        $canonicalUrl = $this->resolveCategoryCanonicalUrl($cat, $allCats, $lang, $basePrefix, $visitorCtx);
        $breadcrumbs = $this->resolveBreadcrumbs($request, $cat, null, $ctx);
        [$artUrls, $subUrls] = $this->buildCategoryLinkMaps($cat, $articles, $allCats, $lang, $basePrefix, $visitorCtx);
        $treeNodes = $this->buildHubTreeNodes($cat, $targetType, $lang, $basePrefix, $visitorCtx);
        $pageTitle = $this->coalesceText([$menuRoute?->metaTitle(), $cat?->categoryMetaTitle(), $catName]);
        $metaDesc = $this->coalesceNullable([
            $menuRoute?->metaDescription(), $cat?->categoryMetaDescription(), $cat?->categoryDescription(),
        ]);
        $baseUrl = $this->resolveContextBaseUrl($request, $ctx);
        $schemaJsonLd = $this->buildCategorySchemaJsonLd(
            $targetType, $pageTitle, $metaDesc, $articles, $canonicalUrl, $breadcrumbs, $baseUrl
        );
        $catRobots = $cat !== null ? $cat->categoryMetaRobots() : 'index, follow';
        $presParams = MenuPresentationParamsDto::fromMixed(
            $menuRoute?->routeParams(), [], $cat?->categoryLeadItemsCount(), $cat?->categoryColumnsCount()
        );
        $curPage = max(1, (int) ($request->getQueryParams()['page'] ?? 1));
        $enricher = new BlogEditorialEnricher();
        $blogPaginated = $enricher->paginateBlogCollection($articles, $presParams, $curPage);
        $faqMarkup = $this->buildFaqMarkupMap($targetType, $articles);

        return [
            'category' => $cat, 'articles' => $articles, 'faq_answers_markup' => $faqMarkup,
            'subcategories' => ($cat !== null && $cat->showsSubcategories() && $presParams->showSubcategories)
                ? CategoryTreeWalker::findDirectChildren($cat, $allCats) : [],
            'blog_pagination' => $blogPaginated, 'presentation_params' => $presParams,
            'directory_cards' => $targetType === 'directory_cards'
                ? $enricher->mapPagesToDirectoryCards($articles, $artUrls) : [],
            'article_urls' => $artUrls, 'subcategory_urls' => $subUrls, 'category_tree_nodes' => $treeNodes,
            'breadcrumbs' => $breadcrumbs, 'menu_route' => $menuRoute, 'sidebar_position' => $sidebarPos,
            'page_title' => $pageTitle, 'meta_description' => $metaDesc,
            'meta_robots' => $menuRoute?->metaRobots() ?: $catRobots,
            'canonical_url' => $canonicalUrl, 'schema_json_ld' => $schemaJsonLd,
        ];
    }

    /** @param list<PageNodeInterface> $articles @param list<array{label: string, url: string}> $breadcrumbs */
    private function buildCategorySchemaJsonLd(
        string $targetType, string $title, ?string $desc, array $articles, ?string $canonical,
        array $breadcrumbs, string $baseUrl
    ): string {
        if ($canonical === null || $this->schemaBuilder === null) {
            return '';
        }
        return $targetType === 'category_faq'
            ? $this->schemaBuilder->buildFaqPageJsonLd($title, $articles, $canonical, $breadcrumbs, $baseUrl)
            : $this->schemaBuilder->buildCollectionPageJsonLd($title, $desc, $canonical, $breadcrumbs, $baseUrl);
    }

    /** @param list<PageNodeInterface> $articles @return array<int, \Twig\Markup> */
    private function buildFaqMarkupMap(string $targetType, array $articles): array
    {
        if ($targetType !== 'category_faq') {
            return [];
        }
        $out = [];
        foreach ($articles as $faqItem) {
            $out[$faqItem->pageId()] = new \Twig\Markup(
                HtmlSanitizerService::sanitizeRichText($faqItem->pageContent()), 'UTF-8'
            );
        }
        return $out;
    }

    /**
     * @param list<CategoryNodeInterface> $allCats
     * @param array<string, mixed> $visitorCtx
     * @return array<string, mixed>
     */
    private function resolveArticleEditorialLinks(
        PageNodeInterface $page, array $allCats, string $lang, string $prefix, array $visitorCtx
    ): array {
        $preloaded = $visitorCtx['preloaded_pages'] ?? null;
        if (is_array($preloaded)) {
            /** @var list<PageNodeInterface> $pool */
            $pool = array_values(array_filter(
                $preloaded, static fn(mixed $p): bool => $p instanceof PageNodeInterface
            ));
        } else {
            $pool = $this->catalogProvider !== null ? $this->catalogProvider->filterAccessiblePages(
                $this->catalogProvider->getNavigationPages($lang), $visitorCtx
            ) : [];
        }
        $adj = (new BlogEditorialEnricher())->resolveAdjacentAndRelated($page, $pool, 3);
        $urlFor = fn(?PageNodeInterface $n): ?string => $n !== null
            ? $this->resolveArticleCanonicalUrl($n, $allCats, $lang, $prefix, $visitorCtx) : null;
        $relUrls = [];
        foreach ($adj['related_articles'] as $rel) {
            $relUrls[$rel->pageId()] = (string) $urlFor($rel);
        }
        return array_merge($adj, [
            'prev_article_url' => $urlFor($adj['prev_article']), 'next_article_url' => $urlFor($adj['next_article']),
            'related_article_urls' => $relUrls,
        ]);
    }

    /** @param list<CategoryNodeInterface> $allCats @param array<string, mixed> $visitorCtx */
    private function resolveArticleCanonicalUrl(
        PageNodeInterface $page, array $allCats, string $lang, string $basePrefix, array $visitorCtx
    ): string {
        $custom = $page->pageCanonicalUrl();
        if ($custom !== null && trim($custom) !== '') {
            return trim($custom);
        }
        return $this->hierarchyRouter !== null
            ? $this->hierarchyRouter->buildArticleUrl($page, $allCats, $lang, $basePrefix, $visitorCtx)
            : rtrim($basePrefix, '/') . '/' . ltrim($page->pageSlug(), '/');
    }

    /** @param list<CategoryNodeInterface> $allCats @param array<string, mixed> $visitorCtx */
    private function resolveEffectiveCategoryMenuRoute(
        ?CategoryNodeInterface $cat, ?MenuRouteNodeInterface $explicit, array $allCats, string $lang, array $visitorCtx
    ): ?MenuRouteNodeInterface {
        if ($explicit !== null || $cat === null || $this->hierarchyRouter === null) {
            return $explicit;
        }
        return $this->hierarchyRouter->resolveMenuAnchorForCategory($cat, $allCats, $lang, $visitorCtx)['route']
            ?? null;
    }

    private function resolveCategorySidebarPosition(
        ?CategoryNodeInterface $cat, ?MenuRouteNodeInterface $menuRoute, string $targetType
    ): string {
        if ($menuRoute !== null && $menuRoute->sidebarPosition() !== 'default') {
            return $menuRoute->sidebarPosition();
        }
        $defaultSide = $targetType === 'category_tree_hub' ? 'left' : 'none';
        return $cat !== null ? $cat->effectiveSidebarPosition($defaultSide) : $defaultSide;
    }

    /** @param list<CategoryNodeInterface> $allCats @param array<string, mixed> $visitorCtx */
    private function resolveCategoryCanonicalUrl(
        ?CategoryNodeInterface $cat, array $allCats, string $lang, string $basePrefix, array $visitorCtx
    ): ?string {
        if ($cat === null) {
            return null;
        }
        $custom = $cat->categoryCanonicalUrl();
        return ($custom !== null && trim($custom) !== '') ? trim($custom)
            : $this->hierarchyRouter?->buildCategoryUrl($cat, $allCats, $lang, $basePrefix, 'blog', $visitorCtx);
    }

    /** @param array<string, mixed> $visitorCtx @return list<array<string, mixed>> */
    private function buildDocsSidebarTree(
        ServerRequestInterface $req, PageNodeInterface $page, ?MenuRouteNodeInterface $route,
        string $lang, string $basePrefix, array $visitorCtx
    ): array {
        $catId = $page->pageCategoryId();
        if (
            $catId === null || $catId <= 0
            || $this->catalogProvider === null || $route?->targetType() === 'category_blog'
        ) {
            return [];
        }
        $anchorId = ($route !== null && in_array($route->targetType(), ['category_tree_hub', 'category_list'], true))
            ? (int) ($route->targetEntityId() ?? 0) : 0;
        return (new CategoryTreeMenuBuilder($this->catalogProvider, $this->hierarchyRouter))->buildTree([
            'mode' => 'knowledge_base', 'show_articles_in_tree' => true,
            'root_category' => $anchorId > 0 ? 'active_menu' : 'all',
            'active_menu_category_id' => $anchorId > 0 ? $anchorId : $catId,
            'active_category_id' => $catId, 'current_slug' => $page->pageSlug(),
            'current_path' => $req->getUri()->getPath(), 'language_code' => $lang,
            'visitor_context' => $visitorCtx, 'base_prefix' => $basePrefix,
        ]);
    }

    /** @param array<string, mixed> $visitorCtx @return list<array<string, mixed>> */
    private function buildHubTreeNodes(
        ?CategoryNodeInterface $cat, string $targetType, string $lang, string $basePrefix, array $visitorCtx
    ): array {
        return ($targetType !== 'category_tree_hub' || $cat === null || $this->catalogProvider === null)
            ? []
            : (new CategoryTreeMenuBuilder($this->catalogProvider, $this->hierarchyRouter))->buildTree([
                'mode' => 'knowledge_base', 'root_category_id' => $cat->categoryId(), 'show_articles_in_tree' => true,
                'language_code' => $lang, 'visitor_context' => $visitorCtx, 'base_prefix' => $basePrefix,
            ]);
    }

    /** @param array<string, mixed> $ctx */
    private function resolveContextBaseUrl(ServerRequestInterface $request, array $ctx = []): string
    {
        $explicit = isset($ctx['base_url']) && is_string($ctx['base_url']) ? rtrim($ctx['base_url'], '/') : '';
        return $explicit !== '' ? $explicit : $this->resolveRequestBaseUrl($request);
    }

    private function resolveRequestBaseUrl(ServerRequestInterface $request): string
    {
        $attr = $request->getAttribute('app_base_url');
        if (is_string($attr) && $attr !== '') {
            return rtrim($attr, '/');
        }
        $norm = Psr7HostHeaderNormalizer::normalize($request);
        $host = Psr7HostHeaderNormalizer::extractSingleConsistentHost($norm);
        return ($host !== '' && (new TrustedDomainService())->isHostTrusted($host))
            ? ClientIpResolver::resolveScheme($norm) . '://' . strtolower(trim(explode(':', $host)[0])) : '';
    }

    /**
     * @param array<string, mixed> $visitorCtx
     * @return array{0: PageNodeInterface, 1: list<array{id: string, text: string, level: int}>}
     */
    private function processArticleContentAndToc(
        PageNodeInterface $page, string $requestLang, ?MenuRouteNodeInterface $menuRoute, array $visitorCtx
    ): array {
        $contentHtml = HtmlSanitizerService::sanitizeRichText($page->pageContent());
        if ($this->shortcodeExpander !== null && (
            str_contains($contentHtml, '{{')
            || str_contains($contentHtml, '{loadposition')
            || str_contains($contentHtml, '{loadmodule')
        )) {
            $fallbackLang = $requestLang !== '*' ? $requestLang : 'en';
            $effLang = $page->pageLanguageCode() !== '*' ? $page->pageLanguageCode() : $fallbackLang;
            $contentHtml = ($this->shortcodeExpander)($contentHtml, [
                'language_code' => $effLang, 'active_menu_id' => $menuRoute?->menuItemId(),
                'visitor_context' => $visitorCtx,
            ]);
        }
        $tocData = HeadingAnchorInjector::inject($contentHtml);
        return [$tocData['html'] !== $page->pageContent() ? $page->withProcessedContent($tocData['html']) : $page,
            $tocData['headings']];
    }

    /**
     * @param list<PageNodeInterface> $articles @param list<CategoryNodeInterface> $allCats
     * @param array<string, mixed> $visitorCtx @return array{0: array<int, string>, 1: array<int, string>}
     */
    private function buildCategoryLinkMaps(
        ?CategoryNodeInterface $cat, array $articles, array $allCats, string $lang, string $prefix, array $visitorCtx
    ): array {
        if ($this->hierarchyRouter === null) {
            return [[], []];
        }
        $artUrls = [];
        foreach ($articles as $a) {
            $artUrls[$a->pageId()] = $this->hierarchyRouter->buildArticleUrl($a, $allCats, $lang, $prefix, $visitorCtx);
        }
        $subUrls = [];
        foreach ($cat !== null ? CategoryTreeWalker::findDirectChildren($cat, $allCats) : [] as $sub) {
            $subUrls[$sub->categoryId()] = $this->hierarchyRouter->buildCategoryUrl(
                $sub, $allCats, $lang, $prefix, 'blog', $visitorCtx
            );
        }
        return [$artUrls, $subUrls];
    }

    /** @param array<string, mixed> $ctx @return list<array{label: string, url: string}> */
    private function resolveBreadcrumbs(
        ServerRequestInterface $req, ?CategoryNodeInterface $cat, ?PageNodeInterface $page, array $ctx
    ): array {
        $pre = $req->getAttribute('resolved_breadcrumbs');
        if (is_array($pre) && $pre !== []) {
            /** @var list<array{label: string, url: string}> $pre */
            return $pre;
        }
        if ($this->hierarchyRouter === null || ($cat === null && $page === null)) {
            return [];
        }
        /** @var list<CategoryNodeInterface> $allCats */
        $allCats = $ctx['all_cats'] ?? [];
        /** @var array<string, mixed> $vCtx */
        $vCtx = $ctx['visitor_ctx'] ?? [];
        return $this->hierarchyRouter->buildBreadcrumbs(
            $cat, $page, $allCats, (string) ($ctx['lang'] ?? '*'), (string) ($ctx['prefix'] ?? ''),
            (string) ($ctx['home_label'] ?? 'Home'), $vCtx
        );
    }

    /** @param list<?string> $candidates */
    private function coalesceText(array $candidates): string
    {
        return $this->coalesceNullable($candidates) ?? '';
    }

    /** @param list<?string> $candidates */
    private function coalesceNullable(array $candidates): ?string
    {
        foreach ($candidates as $val) {
            if ($val !== null && trim($val) !== '') {
                return $val;
            }
        }

        return null;
    }
}
