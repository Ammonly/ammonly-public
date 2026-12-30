<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Content\LatestArticles\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Application\Service\CategoryHierarchyRouter;
use App\Core\Content\Application\Service\CategoryTreeWalker;
use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Commerce\Catalog\Domain\Model\Category;
use App\Core\Content\Pages\Application\Service\CmsPageService;
use App\Core\Content\Pages\Domain\Model\CmsPage;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use Twig\Environment as TwigEnvironment;

/**
 * Latest Articles CMS Page Plugin supporting `cards`/`card` (thumbnail, date, read time)
 * and `compact`/`default` list variants via Twig.
 */
final readonly class LatestArticlesWidgetBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default', 'cards', 'card', 'compact'];

    public function __construct(
        private ?CmsPageService $pageService = null,
        private ?CmsCatalogService $catalogService = null,
        private TierVisibilityAccessPolicy $viewAccessPolicy = new TierVisibilityAccessPolicy(),
        ?TwigEnvironment $twig = null,
        private ?CategoryHierarchyRouter $hierarchyRouter = null,
    ) {
        parent::__construct($twig);
    }

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return self::SUPPORTED_VARIANTS;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $limit = max(1, min(24, (int) ($options['limit'] ?? 5)));
        $lang = (string) ($options['language_code'] ?? '*');
        $title = trim((string) ($options['title'] ?? 'Latest Articles'));
        $variant = $this->resolveVariant($options);
        $base = CmsBlockSupport::shopBase($options);
        $visitorCtx = CmsBlockSupport::visitorContext($options);
        $visibleCategories = $this->catalogService !== null
            ? $this->catalogService->filterAccessibleCategories(
                $this->catalogService->getAllCategories(),
                $this->viewAccessPolicy,
                $visitorCtx,
            )
            : [];
        $rawPages = $this->resolveFilteredPages($options, $lang, $visitorCtx, $visibleCategories);

        $articles = array_map(
            fn(CmsPage $page): array => $this->normalizeArticle(
                $page,
                $visibleCategories,
                $lang,
                $base,
                $visitorCtx,
                $options,
            ),
            array_slice($rawPages, 0, $limit),
        );
        if ($articles === []) {
            return '';
        }

        return $this->renderPluginTemplate(
            'latest_articles',
            [
                'title'             => $title,
                'variant'           => $variant,
                'articles'          => $articles,
                'shop_base'         => $base,
                'wrapped_by_chrome' => CmsBlockSupport::isWrappedByChrome($options),
                'show_cover'        => ($options['show_cover'] ?? true) !== false,
                'show_publish_date' => ($options['show_publish_date'] ?? true) !== false,
                'show_reading_time' => ($options['show_reading_time'] ?? true) !== false,
                'show_excerpt'      => ($options['show_excerpt'] ?? true) !== false,
                'show_icon'         => ($options['show_icon'] ?? true) !== false,
            ],
            'cms/plugins/latest_articles.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $visitorCtx
     * @param list<Category>       $visibleCategories
     * @return list<CmsPage>
     */
    private function resolveFilteredPages(
        array $options,
        string $lang,
        array $visitorCtx,
        array $visibleCategories,
    ): array {
        if ($this->pageService === null) {
            return [];
        }
        $subtreeIds = $this->resolveTargetSubtreeIds($options, $visibleCategories);
        if ($subtreeIds === null) {
            $rawPages = $this->pageService->getNavigationPages($lang);
        } elseif ($subtreeIds !== []) {
            $rawPages = $this->pageService->getCategoryArticles($subtreeIds, $lang, 'publish_desc', 48);
        } else {
            $rawPages = [];
        }
        $accessible = $this->pageService->filterAccessiblePages($rawPages, $this->viewAccessPolicy, $visitorCtx);
        $allowedSchemas = $this->parseSchemaFilter($options['schema_type'] ?? null);
        $includeStatic = !empty($options['include_static_pages']) || in_array('webpage', $allowedSchemas, true);
        $filtered = array_values(array_filter(
            $accessible,
            fn(CmsPage $p): bool => ($subtreeIds !== null || $includeStatic || $this->isArticleCandidate($p))
                && $this->matchesCategoryAndSchema($p, $visibleCategories, $visitorCtx, $allowedSchemas),
        ));

        return $this->sortArticles($filtered, (string) ($options['sort'] ?? 'publish_desc'));
    }

    private function isArticleCandidate(CmsPage $page): bool
    {
        if ($page->categoryId !== null && $page->categoryId > 0) {
            return true;
        }
        $schema = strtolower(trim($page->schemaType));

        return in_array($schema, ['article', 'techarticle', 'blogposting', 'newsarticle'], true);
    }

    /**
     * @param list<CmsPage> $pages
     * @return list<CmsPage>
     */
    private function sortArticles(array $pages, string $sortMode): array
    {
        $norm = strtolower(trim($sortMode));
        usort($pages, static function (CmsPage $a, CmsPage $b) use ($norm): int {
            if ($norm === 'title_asc') {
                return strcasecmp($a->title, $b->title) ?: ($b->id <=> $a->id);
            }
            $tsA = strtotime(trim((string) ($a->publishUp ?? $a->createdAt ?? ''))) ?: 0;
            $tsB = strtotime(trim((string) ($b->publishUp ?? $b->createdAt ?? ''))) ?: 0;

            return ($tsB <=> $tsA) ?: ($b->id <=> $a->id);
        });

        return $pages;
    }

    /**
     * @param array<string, mixed> $options
     * @param list<Category>       $visibleCategories
     * @return list<int>|null
     */
    private function resolveTargetSubtreeIds(array $options, array $visibleCategories): ?array
    {
        $tokens = $this->extractRootCategoryTokens($options);
        if ($tokens === []) {
            return null;
        }
        $collected = [];
        foreach ($tokens as $tok) {
            $catId = $this->parsePositiveCategoryId($tok);
            $slug = $catId === null ? (string) $tok : '';
            $rootCat = CategoryTreeWalker::findBySlugOrId($visibleCategories, $slug, $catId);
            if ($rootCat !== null) {
                $subtree = CategoryTreeWalker::collectSubtreeIds($rootCat, $visibleCategories);
                $collected = array_merge($collected, $subtree);
            }
        }

        return array_values(array_unique($collected));
    }

    private function parsePositiveCategoryId(int|string $token): ?int
    {
        if (is_int($token)) {
            return $token > 0 ? $token : null;
        }

        return ctype_digit($token) && (int) $token > 0 ? (int) $token : null;
    }

    /**
     * @param array<string, mixed> $options
     * @return list<int|string>
     */
    private function extractRootCategoryTokens(array $options): array
    {
        $tokens = [];
        $rawCatId = $options['category_id'] ?? null;
        if (is_numeric($rawCatId) && (int) $rawCatId > 0) {
            $tokens[] = (int) $rawCatId;
        }
        $this->appendRawRootToken($tokens, $options['root_category'] ?? null);
        $this->appendRawRootToken($tokens, $options['root_categories'] ?? null);

        return $tokens;
    }

    /** @param list<int|string> $tokens */
    private function appendRawRootToken(array &$tokens, mixed $raw): void
    {
        if (is_numeric($raw) && (int) $raw > 0) {
            $tokens[] = (int) $raw;
            return;
        }
        $items = [];
        if (is_string($raw)) {
            $items = explode(',', $raw);
        } elseif (is_array($raw)) {
            $items = $raw;
        }
        foreach ($items as $item) {
            if (is_scalar($item) && trim((string) $item) !== '') {
                $tokens[] = trim((string) $item);
            }
        }
    }

    /** @return list<string> */
    private function parseSchemaFilter(mixed $rawSchema): array
    {
        if (is_array($rawSchema)) {
            $items = array_map(static fn(mixed $v): string => strtolower(trim((string) $v)), $rawSchema);

            return array_values(array_filter($items, static fn(string $s): bool => $s !== ''));
        }
        if (!is_string($rawSchema) || trim($rawSchema) === '') {
            return [];
        }
        $parts = array_map(static fn(string $s): string => strtolower(trim($s)), explode(',', $rawSchema));

        return array_values(array_filter($parts, static fn(string $s): bool => $s !== ''));
    }

    /**
     * @param list<Category>       $visibleCategories
     * @param array<string, mixed> $visitorCtx
     * @param list<string>         $allowedSchemas
     */
    private function matchesCategoryAndSchema(
        CmsPage $page,
        array $visibleCategories,
        array $visitorCtx,
        array $allowedSchemas,
    ): bool {
        $catAccessible = $page->categoryId === null
            || ($this->catalogService !== null && $this->catalogService->isCategoryIdAccessible(
                $page->categoryId,
                $visibleCategories,
                $this->viewAccessPolicy,
                $visitorCtx,
            ));
        if (!$catAccessible) {
            return false;
        }

        return $allowedSchemas === [] || in_array(strtolower(trim($page->schemaType)), $allowedSchemas, true);
    }

    /**
     * @param list<Category>       $visibleCategories
     * @param array<string, mixed> $visitorCtx
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function normalizeArticle(
        CmsPage $page,
        array $visibleCategories,
        string $lang,
        string $base,
        array $visitorCtx,
        array $options = [],
    ): array {
        $plain = trim(strip_tags($page->content));
        $words = $plain !== '' ? preg_split('/\s+/u', $plain) : [];
        $readMinutes = max(1, (int) ceil((is_array($words) ? count($words) : 0) / 200));
        $excerpt = '';
        if ($page->shouldShowIntroInList() && ($options['show_excerpt'] ?? true) !== false) {
            $explicitExcerpt = trim((string) ($page->excerpt ?? ''));
            $fallbackSlice = ($options['excerpt_fallback'] ?? 'content_slice') !== 'none';
            $fallbackText = $fallbackSlice ? $plain : '';
            $excerpt = $explicitExcerpt !== '' ? $explicitExcerpt : $fallbackText;
            if (mb_strlen($excerpt) > 160) {
                $excerpt = rtrim(mb_substr($excerpt, 0, 157)) . '…';
            }
        }
        $rawDate = trim((string) ($page->publishUp ?? $page->createdAt ?? ''));
        $ts = $rawDate !== '' ? strtotime($rawDate) : false;
        $url = $this->hierarchyRouter !== null
            ? $this->hierarchyRouter->buildArticleUrl($page, $visibleCategories, $lang, $base, $visitorCtx)
            : '';

        return [
            'slug'         => $page->slug,
            'url'          => $url,
            'compact_href' => $url !== '' ? $url : ($base . '/' . rawurlencode($page->slug)),
            'card_href'    => $url !== '' ? $url : ($base . '/page/' . rawurlencode($page->slug)),
            'title'        => $page->title,
            'excerpt'      => $excerpt,
            'icon_class'   => $page->pageIconClass() ?? '',
            'image_url'    => CmsBlockSupport::sanitizeLocalMediaUrl((string) ($page->imageUrl ?? ''), ''),
            'image_alt'    => trim((string) ($page->imageAlt ?? $page->title)),
            'date'         => $ts !== false ? date('d.m.Y', $ts) : '',
            'read_minutes' => $readMinutes,
        ];
    }
}
