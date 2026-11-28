<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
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
        private ?TwigEnvironment $twig = null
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

        $rawPages = $this->pageService !== null
            ? $this->pageService->filterAccessiblePages(
                $this->pageService->getNavigationPages($lang),
                $this->viewAccessPolicy,
                $visitorCtx
            )
            : [];
        if ($rawPages !== []) {
            $allCategories = $this->catalogService?->getAllCategories() ?? [];
            $rawPages = array_values(array_filter(
                $rawPages,
                fn(ShopPage $p): bool => $p->categoryId === null
                    || ($this->catalogService !== null && $this->catalogService->isCategoryIdAccessible(
                        $p->categoryId,
                        $allCategories,
                        $this->viewAccessPolicy,
                        $visitorCtx
                    ))
            ));
        }

        $articles = array_map(
            $this->normalizeArticle(...),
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
        ]);
        if ($twigHtml !== null) {
            return $twigHtml;
        }

        return $this->renderFallback($articles, $title, $variant, $base, $wrapped);
    }

    /** @param array<string, mixed> $options */
    private function resolveVariant(array $options): string
    {
        $raw = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'default')));

        return in_array($raw, self::SUPPORTED_VARIANTS, true) ? $raw : 'default';
    }

    /**
     * @return array{
     *     slug: string,
     *     title: string,
     *     excerpt: string,
     *     image_url: string,
     *     image_alt: string,
     *     date: string,
     *     read_minutes: int
     * }
     */
    private function normalizeArticle(ShopPage $page): array
    {
        $plain = trim(strip_tags($page->content));
        $words = $plain !== '' ? preg_split('/\s+/u', $plain) : [];
        $wordCount = is_array($words) ? count($words) : 0;
        $readMinutes = max(1, (int) ceil($wordCount / 200));
        $excerpt = trim(strip_tags((string) ($page->excerpt ?? $plain)));
        if (mb_strlen($excerpt) > 160) {
            $excerpt = rtrim(mb_substr($excerpt, 0, 157)) . '…';
        }
        $rawDate = trim((string) ($page->publishUp ?? $page->createdAt ?? ''));
        $ts = $rawDate !== '' ? strtotime($rawDate) : false;

        return [
            'slug'         => $page->slug,
            'title'        => $page->title,
            'excerpt'      => $excerpt,
            'image_url'    => ShopBlockSupport::sanitizeLocalMediaUrl((string) ($page->imageUrl ?? ''), ''),
            'image_alt'    => trim((string) ($page->imageAlt ?? $page->title)),
            'date'         => $ts !== false ? date('d.m.Y', $ts) : '',
            'read_minutes' => $readMinutes,
        ];
    }

    /**
     * @param list<array{
     *     slug: string,
     *     title: string,
     *     excerpt: string,
     *     image_url: string,
     *     image_alt: string,
     *     date: string,
     *     read_minutes: int
     * }> $articles
     */
    private function renderFallback(
        array $articles,
        string $title,
        string $variant,
        string $base,
        bool $wrapped
    ): string {
        $e = ShopBlockSupport::esc(...);
        if (in_array($variant, ['cards', 'card'], true)) {
            $cards = '';
            foreach ($articles as $art) {
                $href = $base . '/page/' . rawurlencode($art['slug']);
                $img = $art['image_url'] !== ''
                    ? '<a href="' . $e($href) . '" class="shop-article-v2-card__media"><img src="'
                        . $e($art['image_url']) . '" alt="' . $e($art['image_alt'])
                        . '" width="480" height="270" loading="lazy" class="shop-article-v2-card__img"></a>'
                    : '';
                $meta = trim(($art['date'] !== '' ? $art['date'] . ' · ' : '') . $art['read_minutes'] . ' min');
                $cards .= '<article class="shop-card shop-article-v2-card">' . $img
                    . '<div class="shop-article-v2-card__body"><div class="shop-article-v2-card__meta tabular-nums">'
                    . $e($meta) . '</div><h4 class="shop-article-v2-card__title"><a href="' . $e($href) . '">'
                    . $e($art['title']) . '</a></h4><p class="shop-article-v2-card__excerpt">'
                    . $e($art['excerpt']) . '</p></div></article>';
            }
            $head = (!$wrapped && $title !== '') ? '<h3 class="shop-widget-title">' . $e($title) . '</h3>' : '';

            return '<section class="shop-articles-widget shop-articles-widget--cards">' . $head
                . '<div class="shop-articles-cards-grid">' . $cards . '</div></section>';
        }

        $items = '';
        foreach ($articles as $art) {
            $href = $base . '/' . rawurlencode($art['slug']);
            $items .= '<li class="shop-articles-compact-item"><a href="' . $e($href)
                . '" class="shop-articles-compact-link"><span>' . $e($art['title'])
                . '</span><i class="bi bi-chevron-right" aria-hidden="true"></i></a></li>';
        }
        $list = '<ul class="shop-articles-compact-list">' . $items . '</ul>';
        if ($wrapped) {
            return $list;
        }

        return '<section class="shop-card shop-articles-widget shop-articles-widget--compact">'
            . ($title !== '' ? '<h3 class="shop-widget-title">' . $e($title) . '</h3>' : '')
            . $list . '</section>';
    }
}
