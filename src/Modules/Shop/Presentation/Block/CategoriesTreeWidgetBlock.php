<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Catalog\Domain\Model\Category;
use Twig\Environment as TwigEnvironment;

/**
 * Categories Hierarchy Tree Widget Block supporting `tiles` (image tiles) and `compact`/`default`
 * collapsible tree variants via Twig with safe HTML fallback.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class CategoriesTreeWidgetBlock implements BlockInterface
{
    public const array SUPPORTED_VARIANTS = ['default', 'tiles', 'compact'];

    public function __construct(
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
        $title = trim((string) ($options['title'] ?? 'Categories'));
        $mode = (string) ($options['mode'] ?? 'shop');
        $variant = $this->resolveVariant($options);
        $base = ShopBlockSupport::shopBase($options);
        $basePrefix = $mode === 'blog' ? $base . '/blog/' : $base . '/category/';
        $visitorCtx = ShopBlockSupport::visitorContext($options);

        $allCategories = $this->catalogService !== null
            ? $this->catalogService->getAllCategories()
            : [];
        $categories = $this->catalogService !== null
            ? array_values(array_filter(
                $this->catalogService->filterAccessibleCategories($allCategories, $this->viewAccessPolicy, $visitorCtx),
                fn(Category $c): bool => $this->catalogService->isCategoryIdAccessible(
                    $c->id,
                    $allCategories,
                    $this->viewAccessPolicy,
                    $visitorCtx
                )
            ))
            : [];

        if ($categories === []) {
            return '';
        }

        $tree = $this->normalizeCategories($categories);
        $wrapped = ShopBlockSupport::isWrappedByChrome($options);

        $twigHtml = ShopBlockSupport::renderTwig($this->twig, 'shop/plugins/categories_tree.twig', [
            'title'             => $title,
            'variant'           => $variant,
            'base_prefix'       => $basePrefix,
            'categories'        => $tree,
            'wrapped_by_chrome' => $wrapped,
        ]);
        if ($twigHtml !== null) {
            return $twigHtml;
        }

        return $this->renderFallback($tree, $title, $variant, $basePrefix, $wrapped);
    }

    /** @param array<string, mixed> $options */
    private function resolveVariant(array $options): string
    {
        $raw = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'default')));

        return in_array($raw, self::SUPPORTED_VARIANTS, true) ? $raw : 'default';
    }

    /**
     * @param list<Category> $categories
     * @return list<array{
     *     slug: string,
     *     name: string,
     *     count: int,
     *     image_url: string,
     *     children: list<array{slug: string, name: string, count: int}>
     * }>
     */
    private function normalizeCategories(array $categories): array
    {
        $out = [];
        foreach ($categories as $cat) {
            $children = [];
            foreach ($cat->children as $child) {
                $children[] = [
                    'slug'  => $child->slug,
                    'name'  => $child->categoryName,
                    'count' => $child->totalItemsCount(),
                ];
            }
            $out[] = [
                'slug'      => $cat->slug,
                'name'      => $cat->categoryName,
                'count'     => $cat->totalItemsCount(),
                'image_url' => ShopBlockSupport::sanitizeLocalMediaUrl(
                    (string) ($cat->imageUrl ?? ''),
                    '/assets/images/shop/category-fallback.webp'
                ),
                'children'  => $children,
            ];
        }

        return $out;
    }

    /**
     * @param list<array{
     *     slug: string,
     *     name: string,
     *     count: int,
     *     image_url: string,
     *     children: list<array{slug: string, name: string, count: int}>
     * }> $tree
     */
    private function renderFallback(
        array $tree,
        string $title,
        string $variant,
        string $basePrefix,
        bool $wrapped
    ): string {
        $e = ShopBlockSupport::esc(...);
        if ($variant === 'tiles') {
            $cards = '';
            foreach ($tree as $cat) {
                $href = $basePrefix . rawurlencode($cat['slug']);
                $cards .= '<a href="' . $e($href) . '" class="shop-card shop-cat-tile">'
                    . '<div class="shop-cat-tile__media"><img src="' . $e($cat['image_url'])
                    . '" alt="' . $e($cat['name']) . '" width="320" height="200" loading="lazy" '
                    . 'class="shop-cat-tile__img"></div><div class="shop-cat-tile__body">'
                    . '<strong class="shop-cat-tile__name">' . $e($cat['name']) . '</strong>'
                    . '<span class="shop-badge shop-badge--neutral tabular-nums">' . $cat['count']
                    . '</span></div></a>';
            }
            $head = (!$wrapped && $title !== '') ? '<h3 class="shop-widget-title">' . $e($title) . '</h3>' : '';

            return '<section class="shop-cat-tiles">' . $head
                . '<div class="shop-cat-tiles__grid">' . $cards . '</div></section>';
        }

        $items = '';
        foreach ($tree as $cat) {
            $href = $basePrefix . rawurlencode($cat['slug']);
            $link = '<a href="' . $e($href) . '" class="shop-cat-tree__link"><span>' . $e($cat['name'])
                . '</span><span class="shop-badge shop-badge--neutral tabular-nums">' . $cat['count'] . '</span></a>';
            if ($cat['children'] !== []) {
                $childHtml = '';
                foreach ($cat['children'] as $ch) {
                    $cHref = $basePrefix . rawurlencode($ch['slug']);
                    $childHtml .= '<li><a href="' . $e($cHref)
                        . '" class="shop-cat-tree__link shop-cat-tree__link--child"><span>' . $e($ch['name'])
                        . '</span><span class="shop-badge shop-badge--neutral tabular-nums">' . $ch['count']
                        . '</span></a></li>';
                }
                $items .= '<li class="shop-cat-tree__item"><details class="shop-cat-tree__details">'
                    . '<summary class="shop-cat-tree__summary">' . $link . '</summary>'
                    . '<ul class="shop-cat-tree__children">' . $childHtml . '</ul></details></li>';
            } else {
                $items .= '<li class="shop-cat-tree__item">' . $link . '</li>';
            }
        }
        $list = '<ul class="shop-cat-tree shop-cat-tree--' . $e($variant) . '">' . $items . '</ul>';
        if ($wrapped) {
            return $list;
        }

        return '<section class="shop-card shop-cat-tree-card">'
            . ($title !== '' ? '<h3 class="shop-widget-title">' . $e($title) . '</h3>' : '')
            . $list . '</section>';
    }
}
