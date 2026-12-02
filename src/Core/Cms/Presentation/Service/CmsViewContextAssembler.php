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
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Seo\Application\Service\KnowledgeGraphSchemaBuilder;
use Closure;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Tier-agnostic CMS & Knowledge Base View Context Assembler.
 *
 * Enriches article and category hub/blog/list views with inherited menu routes, canonical URLs,
 * hierarchical breadcrumbs, TOC headings, embedded video CSP `frame-src` origins, category tree nodes,
 * and Schema.org `@graph` JSON-LD on any tier.
 */
final readonly class CmsViewContextAssembler
{
    /**
     * @param ?Closure(string, array<string, mixed>): string $shortcodeExpander
     */
    public function __construct(
        private ?CmsContentCatalogProviderInterface $catalogProvider = null,
        private ?Closure $shortcodeExpander = null,
        private ?CmsRichMediaParser $richMediaParser = null,
        private ?KnowledgeGraphSchemaBuilder $schemaBuilder = null,
        private ?CategoryHierarchyRouter $hierarchyRouter = null,
        private string $publisherName = 'Ammonly',
    ) {
    }

    /**
     * @param array<string, mixed> $visitorCtx
     * @return array{
     *     view_params: array<string, mixed>,
     *     frame_origins: list<string>,
     *     menu_route: ?MenuRouteNodeInterface
     * }
     */
    public function buildArticleEnrichment(
        ServerRequestInterface $request,
        PageNodeInterface $page,
        ?MenuRouteNodeInterface $explicitMenuRoute,
        string $lang,
        string $basePrefix,
        string $homeLabel,
        array $visitorCtx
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
        $schemaJsonLd = $this->schemaBuilder !== null
            ? $this->schemaBuilder->buildArticleGraphJsonLd(
                $processedPage, $canonicalUrl, $breadcrumbs, $videos, $category?->categoryTitle(), $this->publisherName
            ) : '';
        $sidebarPos = ($menuRoute !== null && $menuRoute->sidebarPosition() !== 'default')
            ? $menuRoute->sidebarPosition()
            : $processedPage->effectiveSidebarPosition('left');
        $presParams = MenuPresentationParamsDto::fromMixed($menuRoute?->routeParams());
        $editorial = $this->resolveArticleEditorialLinks($processedPage, $allCats, $lang, $basePrefix, $visitorCtx);

        return [
            'menu_route' => $menuRoute, 'frame_origins' => $frameOrigins,
            'view_params' => array_merge([
                'page' => $processedPage, 'category' => $category, 'contentHtml' => $processedPage->pageContent(),
                'article_headings' => $headings, 'breadcrumbs' => $breadcrumbs, 'menu_route' => $menuRoute,
                'presentation_params' => $presParams, 'sidebar_position' => $sidebarPos,
                'page_title' => $this->coalesceText([
                    $menuRoute?->metaTitle(), $processedPage->pageMetaTitle(), $processedPage->pageTitle(),
                ]),
                'meta_description' => $this->coalesceNullable([
                    $menuRoute?->metaDescription(),
                    $processedPage->pageMetaDescription(),
                    $processedPage->pageExcerpt(),
                ]),
                'meta_robots' => $menuRoute?->metaRobots() ?: $processedPage->pageMetaRobots(),
                'canonical_url' => $canonicalUrl, 'schema_json_ld' => $schemaJsonLd,
            ], $editorial),
        ];
    }

    /**
     * @param list<PageNodeInterface> $articles
     * @param array<string, mixed>    $ctx
     * @return array<string, mixed>
     */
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
        $schemaJsonLd = '';
        if ($canonicalUrl !== null && $this->schemaBuilder !== null) {
            $schemaJsonLd = $targetType === 'category_faq'
                ? $this->schemaBuilder->buildFaqPageJsonLd($pageTitle, $articles, $canonicalUrl, $breadcrumbs)
                : $this->schemaBuilder->buildCollectionPageJsonLd($pageTitle, $metaDesc, $canonicalUrl, $breadcrumbs);
        }
        $catRobots = $cat !== null ? $cat->categoryMetaRobots() : 'index, follow';
        $presParams = MenuPresentationParamsDto::fromMixed(
            $menuRoute?->routeParams(), [], $cat?->categoryLeadItemsCount(), $cat?->categoryColumnsCount()
        );
        $curPage = max(1, (int) ($request->getQueryParams()['page'] ?? 1));
        $enricher = new BlogEditorialEnricher();
        $blogPaginated = $enricher->paginateBlogCollection($articles, $presParams, $curPage);
        $faqMarkup = [];
        if ($targetType === 'category_faq') {
            foreach ($articles as $faqItem) {
                $faqMarkup[$faqItem->pageId()] = new \Twig\Markup(
                    HtmlSanitizerService::sanitizeRichText($faqItem->pageContent()), 'UTF-8'
                );
            }
        }

        return [
            'category' => $cat, 'articles' => $articles, 'faq_answers_markup' => $faqMarkup,
            'subcategories' => ($cat !== null && $cat->showsSubcategories() && $presParams->showSubcategories)
                ? $cat->childCategories() : [],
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

    /**
     * @param list<CategoryNodeInterface> $allCats
     * @param array<string, mixed>        $visitorCtx
     * @return array<string, mixed>
     */
    private function resolveArticleEditorialLinks(
        PageNodeInterface $page, array $allCats, string $lang, string $prefix, array $visitorCtx
    ): array {
        $preloaded = $visitorCtx['preloaded_pages'] ?? null;
        if (is_array($preloaded)) {
            /** @var list<PageNodeInterface> $pool */
            $pool = array_values(array_filter(
                $preloaded,
                static fn(mixed $p): bool => $p instanceof PageNodeInterface
            ));
        } else {
            $pool = $this->catalogProvider !== null
                ? $this->catalogProvider->filterAccessiblePages(
                    $this->catalogProvider->getNavigationPages($lang), $visitorCtx
                ) : [];
        }
        $adj = (new BlogEditorialEnricher())->resolveAdjacentAndRelated($page, $pool, 3);
        $urlFor = fn(?PageNodeInterface $n): ?string => $n !== null
            ? $this->resolveArticleCanonicalUrl($n, $allCats, $lang, $prefix, $visitorCtx)
            : null;
        $relUrls = [];
        foreach ($adj['related_articles'] as $rel) {
            $relUrls[$rel->pageId()] = (string) $urlFor($rel);
        }

        return array_merge($adj, [
            'prev_article_url'     => $urlFor($adj['prev_article']),
            'next_article_url'     => $urlFor($adj['next_article']),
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
        if ($this->hierarchyRouter !== null) {
            return $this->hierarchyRouter->buildArticleUrl($page, $allCats, $lang, $basePrefix, $visitorCtx);
        }

        return rtrim($basePrefix, '/') . '/' . ltrim($page->pageSlug(), '/');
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
        if ($custom !== null && trim($custom) !== '') {
            return trim($custom);
        }

        return $this->hierarchyRouter?->buildCategoryUrl($cat, $allCats, $lang, $basePrefix, 'blog', $visitorCtx);
    }

    /** @param array<string, mixed> $visitorCtx @return list<array<string, mixed>> */
    private function buildHubTreeNodes(
        ?CategoryNodeInterface $cat, string $targetType, string $lang, string $basePrefix, array $visitorCtx
    ): array {
        if ($targetType !== 'category_tree_hub' || $cat === null || $this->catalogProvider === null) {
            return [];
        }

        return (new CategoryTreeMenuBuilder($this->catalogProvider, $this->hierarchyRouter))->buildTree([
            'mode'                  => 'knowledge_base',
            'root_category_id'      => $cat->categoryId(),
            'show_articles_in_tree' => true,
            'language_code'         => $lang,
            'visitor_context'       => $visitorCtx,
            'base_prefix'           => $basePrefix,
        ]);
    }

    /**
     * @param array<string, mixed> $visitorCtx
     * @return array{0: PageNodeInterface, 1: list<array{id: string, text: string, level: int}>}
     */
    private function processArticleContentAndToc(
        PageNodeInterface $page, string $requestLang, ?MenuRouteNodeInterface $menuRoute, array $visitorCtx
    ): array {
        $contentHtml = HtmlSanitizerService::sanitizeRichText($page->pageContent());
        $hasShortcodes = str_contains($contentHtml, '{{')
            || str_contains($contentHtml, '{loadposition')
            || str_contains($contentHtml, '{loadmodule');
        if ($this->shortcodeExpander !== null && $hasShortcodes) {
            $fallbackLang = $requestLang !== '*' ? $requestLang : 'en';
            $effLang = $page->pageLanguageCode() !== '*' ? $page->pageLanguageCode() : $fallbackLang;
            $contentHtml = ($this->shortcodeExpander)($contentHtml, [
                'language_code' => $effLang, 'active_menu_id' => $menuRoute?->menuItemId(),
                'visitor_context' => $visitorCtx,
            ]);
        }
        $tocData = HeadingAnchorInjector::inject($contentHtml);

        return [
            $tocData['html'] !== $page->pageContent() ? $page->withProcessedContent($tocData['html']) : $page,
            $tocData['headings'],
        ];
    }

    /**
     * @param list<PageNodeInterface>     $articles
     * @param list<CategoryNodeInterface> $allCats
     * @param array<string, mixed>        $visitorCtx
     * @return array{0: array<int, string>, 1: array<int, string>}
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
        foreach ($cat !== null ? $cat->childCategories() : [] as $sub) {
            $subUrls[$sub->categoryId()] = $this->hierarchyRouter->buildCategoryUrl(
                $sub, $allCats, $lang, $prefix, 'blog', $visitorCtx
            );
        }

        return [$artUrls, $subUrls];
    }

    /**
     * @param array<string, mixed> $ctx
     * @return list<array{label: string, url: string}>
     */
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
