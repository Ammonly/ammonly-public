<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Application\Service\BlogEditorialEnricher;
use App\Core\Content\Application\Service\CategoryHierarchyRouter;
use App\Core\Content\Domain\Contract\CategoryNodeInterface;
use App\Core\Content\Domain\Contract\MenuRouteNodeInterface;
use App\Core\Content\Domain\Contract\PageNodeInterface;
use App\Core\Content\Domain\Model\CmsFormSchemaDefinition;
use App\Core\Content\Domain\Model\MenuPresentationParamsDto;
use App\Core\Http\Application\Service\FileDownloadService;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Seo\Application\Service\KnowledgeGraphSchemaBuilder;
use App\Core\Seo\Application\Service\SiteIdentitySchemaBuilder;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Shared 4-Tier context assembler for extended predefined Menu Views (`landing_page`, `tagged_items`,
 * `archived_articles`, `contact_card`, `smart_search`, and RFC-6350 vCard downloads).
 */
final readonly class CmsExtendedViewsAssembler
{
    private BlogEditorialEnricher $enricher;

    public function __construct(
        private ?CategoryHierarchyRouter $hierarchyRouter = null,
        private ?KnowledgeGraphSchemaBuilder $schemaBuilder = null,
        private ?SiteIdentitySchemaBuilder $identitySchemaBuilder = null,
    ) {
        $this->enricher = new BlogEditorialEnricher();
    }

    /**
     * @param list<PageNodeInterface>     $featured
     * @param list<CategoryNodeInterface> $categories
     * @param array<string, mixed>        $scopeCtx
     * @return array<string, mixed>
     */
    public function buildLandingContext(
        ?PageNodeInterface $heroPage,
        array $featured,
        array $categories,
        ?MenuRouteNodeInterface $route,
        string $fallbackTitle,
        array $scopeCtx = [],
    ): array {
        $pres = MenuPresentationParamsDto::fromMixed($route?->routeParams());
        $heroTitle = $heroPage?->pageTitle() ?: $fallbackTitle;
        $rawHtml = $heroPage?->pageContent() ?? '';
        $lang = (string) ($scopeCtx['lang'] ?? '*');
        $prefix = (string) ($scopeCtx['prefix'] ?? '');
        $catUrls = [];
        if ($this->hierarchyRouter !== null) {
            /** @var array<string, mixed> $vCtx */
            $vCtx = is_array($scopeCtx['visitor_ctx'] ?? null) ? $scopeCtx['visitor_ctx'] : [];
            foreach ($categories as $cat) {
                $catUrls[$cat->categoryId()] = $this->hierarchyRouter->buildCategoryUrl(
                    $cat, $categories, $lang, $prefix, 'blog', $vCtx
                );
            }
        }
        $metaDesc = CmsSeoMetaHelper::coalesceNullable([
            $route?->metaDescription(), $heroPage?->pageMetaDescription(), $heroPage?->pageExcerpt(),
        ]);
        $fallbackCanonical = $prefix !== '' ? $prefix : '/';
        $canonical = $route?->routeUrl() ?: $fallbackCanonical;
        $effIdentity = ($scopeCtx['identity_schema_builder'] ?? null) instanceof SiteIdentitySchemaBuilder
            ? $scopeCtx['identity_schema_builder']
            : $this->identitySchemaBuilder;
        $defaultSearchTpl = rtrim($prefix, '/') . '/cms/search?q={search_term_string}';
        $effLang = ($lang !== '*' && $lang !== '') ? $lang : 'en';
        $schemaJsonLd = $effIdentity !== null ? $effIdentity->buildHomeIdentityGraphJsonLd([
            'site_url'            => $canonical,
            'base_url'            => (string) ($scopeCtx['base_url'] ?? ''),
            'language'            => $effLang,
            'description'         => $metaDesc ?? '',
            'search_url_template' => (string) ($scopeCtx['search_url_template'] ?? $defaultSearchTpl),
            'contact_email'       => (string) ($scopeCtx['contact_email'] ?? ''),
            'contact_phone'       => (string) ($scopeCtx['contact_phone'] ?? ''),
        ]) : '';

        return [
            'page'                => $heroPage,
            'contentHtml'         => $rawHtml !== '' ? HtmlSanitizerService::sanitizeRichText($rawHtml) : '',
            'featured_articles'   => $featured,
            'article_urls'        => $this->buildArticleUrlMapFromScope($featured, $scopeCtx),
            'categories'          => $categories,
            'category_urls'       => $catUrls,
            'menu_route'          => $route,
            'presentation_params' => $pres,
            'page_title'          => $route?->metaTitle() ?: $heroTitle,
            'meta_description'    => $metaDesc,
            'canonical_url'       => $canonical,
            'schema_json_ld'      => $schemaJsonLd,
        ];
    }

    /**
     * @param list<PageNodeInterface> $accessiblePages
     * @param array<string, mixed>    $scopeCtx
     * @return array<string, mixed>
     */
    public function buildTaggedItemsContext(
        ServerRequestInterface $request,
        array $accessiblePages,
        ?string $tagSlug,
        ?MenuRouteNodeInterface $route,
        array $scopeCtx,
    ): array {
        $queryTag = $tagSlug ?? (isset($request->getQueryParams()['tag'])
            ? (string) $request->getQueryParams()['tag'] : null);
        $tagData = $this->enricher->filterAndAggregateTags($accessiblePages, $queryTag);
        $pres = MenuPresentationParamsDto::fromMixed($route?->routeParams());
        $fallbackTitle = $route?->metaTitle() ?: 'Tags';
        $title = $tagData['active_tag'] !== null ? '#' . $tagData['active_tag'] : $fallbackTitle;

        return [
            'active_tag'          => $tagData['active_tag'],
            'tag_cloud'           => $tagData['tag_cloud'],
            'articles'            => $tagData['matched_articles'],
            'article_urls'        => $this->buildArticleUrlMapFromScope($tagData['matched_articles'], $scopeCtx),
            'presentation_params' => $pres,
            'menu_route'          => $route,
            'page_title'          => $title,
        ];
    }

    /**
     * @param list<PageNodeInterface> $accessiblePages
     * @param array<string, mixed>    $scopeCtx
     * @return array<string, mixed>
     */
    public function buildArchiveContext(
        ServerRequestInterface $request,
        array $accessiblePages,
        ?int $year,
        ?int $month,
        ?MenuRouteNodeInterface $route,
        array $scopeCtx,
    ): array {
        $q = $request->getQueryParams();
        $effYear = $year ?? (isset($q['year']) && is_numeric($q['year']) ? (int) $q['year'] : null);
        $effMonth = $month ?? (isset($q['month']) && is_numeric($q['month']) ? (int) $q['month'] : null);
        $archive = $this->enricher->groupArchiveByYearMonth($accessiblePages, $effYear, $effMonth);

        return [
            'archive_periods' => $archive['periods'],
            'archive_groups'  => $archive['groups'],
            'article_urls'    => $this->buildArticleUrlMapFromScope($accessiblePages, $scopeCtx),
            'selected_year'   => $effYear,
            'selected_month'  => $effMonth,
            'menu_route'      => $route,
            'page_title'      => $route?->metaTitle() ?: 'Article Archive',
        ];
    }

    /** @return array<string, mixed> */
    public function buildContactCardContext(
        ?PageNodeInterface $page,
        ?MenuRouteNodeInterface $route,
        string $basePrefix,
    ): array {
        $pres = MenuPresentationParamsDto::fromMixed($route?->routeParams());
        $fallbackTitle = $page?->pageTitle() ?: 'Contact';
        $title = $route?->metaTitle() ?: $fallbackTitle;
        $routeSuffix = $route?->routeUrl() ?: '/contact';
        $canonical = rtrim($basePrefix, '/') . $routeSuffix;
        $jsonLd = $this->schemaBuilder?->buildContactPageJsonLd(
            $title, $page?->pageExcerpt(), $canonical, $pres->toArray()
        ) ?? '';
        $rawHtml = $page?->pageContent() ?? '';

        return [
            'page'                => $page,
            'contentHtml'         => $rawHtml !== '' ? HtmlSanitizerService::sanitizeRichText($rawHtml) : '',
            'presentation_params' => $pres,
            'menu_route'          => $route,
            'page_title'          => $title,
            'canonical_url'       => $canonical,
            'schema_json_ld'      => $jsonLd,
        ];
    }

    /**
     * @param array<string, mixed>|null $powChallenge
     * @return array<string, mixed>
     */
    public function buildCmsFormContext(
        ?PageNodeInterface $page,
        ?MenuRouteNodeInterface $route,
        string $basePrefix,
        string $locale = 'en',
        ?string $privacyHref = null,
        ?array $powChallenge = null,
        bool $isStorefront = true,
    ): array {
        $pres = MenuPresentationParamsDto::fromMixed($route?->routeParams());
        $slug = $page?->pageSlug() ?: 'contact-form';
        $schema = CmsFormSchemaDefinition::fromPageNode($page, $slug);
        $effLang = ($locale !== '*' && $locale !== '') ? strtolower(substr($locale, 0, 2)) : 'en';
        $title = $route?->metaTitle() ?: ($page?->pageTitle() ?: 'Form');
        $prefix = rtrim($basePrefix, '/');
        $routeSuffix = $route?->routeUrl() ?: ('/' . rawurlencode($slug));
        $canonical = str_starts_with($routeSuffix, $prefix . '/') ? $routeSuffix : ($prefix . $routeSuffix);
        $submitUrl = $isStorefront
            ? ($prefix . '/forms/' . rawurlencode($slug) . '/submit')
            : ($prefix . '/cms/forms/' . rawurlencode($slug) . '/submit');
        $rawHtml = $page?->pageContent() ?? '';

        return [
            'page'                => $page,
            'contentHtml'         => $rawHtml !== '' ? HtmlSanitizerService::sanitizeRichText($rawHtml) : '',
            'cms_form_schema'     => $schema,
            'cms_form_public'     => $schema->toPublicRenderArray($effLang),
            'form_submit_url'     => $submitUrl,
            'privacy_href'        => $privacyHref ?? ($prefix . '/privacy-policy'),
            'pow_challenge'       => $powChallenge,
            'current_locale'      => $effLang,
            'presentation_params' => $pres,
            'menu_route'          => $route,
            'page_title'          => $title,
            'meta_description'    => CmsSeoMetaHelper::coalesceNullable([
                $route?->metaDescription(), $page?->pageMetaDescription(), $page?->pageExcerpt(),
            ]),
            'canonical_url'       => $canonical,
            'schema_json_ld'      => $this->schemaBuilder?->buildContactPageJsonLd(
                $title, $page?->pageExcerpt(), $canonical, $pres->toArray()
            ) ?? '',
        ];
    }

    /**
     * @param list<PageNodeInterface> $accessiblePages
     * @param array<string, mixed>    $scopeCtx
     * @return array<string, mixed>
     */
    public function buildSmartSearchContext(
        ServerRequestInterface $request,
        array $accessiblePages,
        ?MenuRouteNodeInterface $route,
        array $scopeCtx,
    ): array {
        $pres = MenuPresentationParamsDto::fromMixed($route?->routeParams());
        $query = trim((string) ($request->getQueryParams()['q'] ?? ''));
        $needle = mb_strtolower($query, 'UTF-8');
        $hits = $needle === '' ? [] : array_values(array_filter(
            $accessiblePages,
            static fn(PageNodeInterface $p): bool => str_contains(mb_strtolower($p->pageTitle(), 'UTF-8'), $needle)
                || str_contains(mb_strtolower(strip_tags($p->pageContent()), 'UTF-8'), $needle)
        ));
        $baseTitle = $route?->metaTitle() ?: 'Search';

        return [
            'search_query'        => $query,
            'search_scope'        => $pres->searchScope,
            'articles'            => $hits,
            'article_urls'        => $this->buildArticleUrlMapFromScope($hits, $scopeCtx),
            'presentation_params' => $pres,
            'menu_route'          => $route,
            'page_title'          => $query !== '' ? 'Search: ' . $query : $baseTitle,
        ];
    }

    public function createVcardResponse(
        ResponseFactoryInterface $factory,
        ?MenuRouteNodeInterface $route,
        int $menuItemId,
    ): ?ResponseInterface {
        if ($route === null || $route->targetType() !== 'contact_card') {
            return null;
        }
        $pres = MenuPresentationParamsDto::fromMixed($route->routeParams());
        if (!$pres->enableVcard) {
            return null;
        }
        $vcf = $this->enricher->buildVcardPayload($route->metaTitle() ?: 'Contact', $pres);
        $fileName = 'contact-' . $menuItemId . '.vcf';

        return (new FileDownloadService(responseFactory: $factory))
            ->sendContent($vcf, $fileName, false, 'text/vcard; charset=UTF-8');
    }

    /**
     * @param list<PageNodeInterface>     $pages
     * @param list<CategoryNodeInterface> $allCats
     * @param array<string, mixed>        $visitorCtx
     * @return array<int, string>
     */
    public function buildArticleUrlMap(
        array $pages,
        array $allCats,
        string $lang,
        string $basePrefix,
        array $visitorCtx,
    ): array {
        $urls = [];
        $prefix = rtrim($basePrefix, '/');
        foreach ($pages as $p) {
            $urls[$p->pageId()] = $this->hierarchyRouter !== null
                ? $this->hierarchyRouter->buildArticleUrl($p, $allCats, $lang, $prefix, $visitorCtx)
                : $prefix . '/page/' . rawurlencode($p->pageSlug());
        }

        return $urls;
    }

    /**
     * @param list<PageNodeInterface> $pages
     * @param array<string, mixed>    $scopeCtx
     * @return array<int, string>
     */
    private function buildArticleUrlMapFromScope(array $pages, array $scopeCtx): array
    {
        /** @var list<CategoryNodeInterface> $allCats */
        $allCats = is_array($scopeCtx['all_cats'] ?? null) ? $scopeCtx['all_cats'] : [];
        /** @var array<string, mixed> $visitorCtx */
        $visitorCtx = is_array($scopeCtx['visitor_ctx'] ?? null) ? $scopeCtx['visitor_ctx'] : [];

        return $this->buildArticleUrlMap(
            $pages,
            $allCats,
            (string) ($scopeCtx['lang'] ?? '*'),
            (string) ($scopeCtx['prefix'] ?? ''),
            $visitorCtx
        );
    }
}
