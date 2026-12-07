<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Application\Service\CategoryHierarchyRouter;
use App\Core\Cms\Application\Service\CategoryTreeWalker;
use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Catalog\Domain\Model\Category;
use App\Modules\Shop\Pages\Application\Service\ShopPageService;
use App\Modules\Shop\Pages\Domain\Model\ShopPage;
use Twig\Environment as TwigEnvironment;

/**
 * Latest Articles CMS Widget Block supporting `cards`/`card` (thumbnail, date, read time)
 * and `compact`/`default` list variants via Twig with safe HTML fallback.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class LatestArticlesWidgetBlock implements BlockInterface
{
    public const array SUPPORTED_VARIANTS = ['default', 'cards', 'card', 'compact'];

    public function __construct(
        private ?ShopPageService $pageService = null,
        private ?ShopCatalogService $catalogService = null,
        private StorefrontViewAccessPolicy $viewAccessPolicy = new StorefrontViewAccessPolicy(),
        private ?TwigEnvironment $twig = null,
        private ?CategoryHierarchyRouter $hierarchyRouter = null
    ) {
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
        $base = ShopBlockSupport::shopBase($options);
        $visitorCtx = ShopBlockSupport::visitorContext($options);
        $visibleCategories = $this->catalogService !== null
            ? $this->catalogService->filterAccessibleCategories(
                $this->catalogService->getAllCategories(),
                $this->viewAccessPolicy,
                $visitorCtx
            )
            : [];
        $rawPages = $this->resolveFilteredPages($options, $lang, $visitorCtx, $visibleCategories);

        $articles = array_map(
            fn(ShopPage $page): array => $this->normalizeArticle(
                $page,
                $visibleCategories,
                $lang,
                $base,
                $visitorCtx,
                $options
            ),
            array_slice($rawPages, 0, $limit)
        );
        if ($articles === []) {
            return '';
        }

        $wrapped = ShopBlockSupport::isWrappedByChrome($options);
        $twigHtml = ShopBlockSupport::renderTwig($this->twig, 'shop/plugins/latest_articles.twig', [
            'title'             => $title,
            'variant'           => $variant,
            'articles'          => $articles,
            'shop_base'         => $base,
            'wrapped_by_chrome' => $wrapped,
            'show_cover'        => ($options['show_cover'] ?? true) !== false,
            'show_publish_date' => ($options['show_publish_date'] ?? true) !== false,
            'show_reading_time' => ($options['show_reading_time'] ?? true) !== false,
            'show_excerpt'      => ($options['show_excerpt'] ?? true) !== false,
            'show_icon'         => ($options['show_icon'] ?? true) !== false,
        ]);
        if ($twigHtml !== null) {
            return $twigHtml;
        }

        return $this->renderFallback($articles, $title, $variant, $base, $wrapped);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $visitorCtx
     * @param list<Category>       $visibleCategories
     * @return list<ShopPage>
     */
    private function resolveFilteredPages(
        array $options,
        string $lang,
        array $visitorCtx,
        array $visibleCategories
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
            fn(ShopPage $p): bool => ($subtreeIds !== null || $includeStatic || $this->isArticleCandidate($p))
                && $this->matchesCategoryAndSchema($p, $visibleCategories, $visitorCtx, $allowedSchemas)
        ));

        return $this->sortArticles($filtered, (string) ($options['sort'] ?? 'publish_desc'));
    }

    private function isArticleCandidate(ShopPage $page): bool
    {
        if ($page->categoryId !== null && $page->categoryId > 0) {
            return true;
        }
        $schema = strtolower(trim($page->schemaType));

        return in_array($schema, ['article', 'techarticle', 'blogposting', 'newsarticle'], true);
    }

    /**
     * @param list<ShopPage> $pages
     * @return list<ShopPage>
     */
    private function sortArticles(array $pages, string $sortMode): array
    {
        $norm = strtolower(trim($sortMode));
        usort($pages, static function (ShopPage $a, ShopPage $b) use ($norm): int {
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
        ShopPage $page,
        array $visibleCategories,
        array $visitorCtx,
        array $allowedSchemas
    ): bool {
        $catAccessible = $page->categoryId === null
            || ($this->catalogService !== null && $this->catalogService->isCategoryIdAccessible(
                $page->categoryId,
                $visibleCategories,
                $this->viewAccessPolicy,
                $visitorCtx
            ));
        if (!$catAccessible) {
            return false;
        }

        return $allowedSchemas === [] || in_array(strtolower(trim($page->schemaType)), $allowedSchemas, true);
    }

    /** @param array<string, mixed> $options */
    private function resolveVariant(array $options): string
    {
        $raw = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'default')));

        return in_array($raw, self::SUPPORTED_VARIANTS, true) ? $raw : 'default';
    }

    /**
     * @param list<Category>       $visibleCategories
     * @param array<string, mixed> $visitorCtx
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function normalizeArticle(
        ShopPage $page,
        array $visibleCategories,
        string $lang,
        string $base,
        array $visitorCtx,
        array $options = []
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
            'title'        => $page->title,
            'excerpt'      => $excerpt,
            'icon_class'   => $page->pageIconClass() ?? '',
            'image_url'    => ShopBlockSupport::sanitizeLocalMediaUrl((string) ($page->imageUrl ?? ''), ''),
            'image_alt'    => trim((string) ($page->imageAlt ?? $page->title)),
            'date'         => $ts !== false ? date('d.m.Y', $ts) : '',
            'read_minutes' => $readMinutes,
        ];
    }

    /** @param list<array<string, mixed>> $articles */
    private function renderFallback(
        array $articles,
        string $title,
        string $variant,
        string $base,
        bool $wrapped
    ): string {
        if (in_array($variant, ['cards', 'card'], true)) {
            return $this->renderCardsFallback($articles, $title, $base, $wrapped);
        }
        $e = ShopBlockSupport::esc(...);
        $items = '';
        foreach ($articles as $art) {
            $href = (string) ($art['url'] !== '' ? $art['url'] : ($base . '/' . rawurlencode((string) $art['slug'])));
            $items .= '<li class="shop-articles-compact-item"><a href="' . $e($href)
                . '" class="shop-articles-compact-link"><span>' . $e((string) $art['title'])
                . '</span><i class="bi bi-chevron-right" aria-hidden="true"></i></a></li>';
        }
        $list = '<ul class="shop-articles-compact-list">' . $items . '</ul>';
        if ($wrapped) {
            return $list;
        }
        $head = $title !== '' ? '<h3 class="shop-widget-title">' . $e($title) . '</h3>' : '';

        return '<section class="shop-card shop-articles-widget shop-articles-widget--compact">'
            . $head . $list . '</section>';
    }

    /** @param list<array<string, mixed>> $articles */
    private function renderCardsFallback(array $articles, string $title, string $base, bool $wrapped): string
    {
        $e = ShopBlockSupport::esc(...);
        $cards = '';
        foreach ($articles as $art) {
            $defaultHref = $base . '/page/' . rawurlencode((string) $art['slug']);
            $href = (string) ($art['url'] !== '' ? $art['url'] : $defaultHref);
            $img = (string) $art['image_url'] !== ''
                ? '<a href="' . $e($href) . '" class="shop-article-v2-card__media"><img src="'
                    . $e((string) $art['image_url']) . '" alt="' . $e((string) $art['image_alt'])
                    . '" width="480" height="270" loading="lazy" class="shop-article-v2-card__img"></a>'
                : '';
            $meta = trim(((string) $art['date'] !== '' ? $art['date'] . ' · ' : '') . $art['read_minutes'] . ' min');
            $excHtml = (string) $art['excerpt'] !== ''
                ? '<p class="shop-article-v2-card__excerpt">' . $e((string) $art['excerpt']) . '</p>'
                : '';
            $cards .= '<article class="shop-card shop-article-v2-card">' . $img
                . '<div class="shop-article-v2-card__body"><div class="shop-article-v2-card__meta tabular-nums">'
                . $e($meta) . '</div><h4 class="shop-article-v2-card__title"><a href="' . $e($href) . '">'
                . $e((string) $art['title']) . '</a></h4>' . $excHtml . '</div></article>';
        }
        $head = (!$wrapped && $title !== '') ? '<h3 class="shop-widget-title">' . $e($title) . '</h3>' : '';

        return '<section class="shop-articles-widget shop-articles-widget--cards">' . $head
            . '<div class="shop-articles-cards-grid">' . $cards . '</div></section>';
    }
}
