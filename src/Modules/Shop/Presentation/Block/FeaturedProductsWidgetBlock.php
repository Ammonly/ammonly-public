<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Catalog\Domain\Model\Product;
use Twig\Environment as TwigEnvironment;

/**
 * Featured Products Storefront Widget Block (`default`|`grid`|`carousel`|`compact`|`card`)
 * honoring `columns` (1..4), reusing active theme product card partial, and unified currency formatting.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class FeaturedProductsWidgetBlock implements BlockInterface
{
    public const array SUPPORTED_VARIANTS = ['default', 'grid', 'carousel', 'compact', 'card'];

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
        $limit = max(1, min(24, (int) ($options['limit'] ?? 4)));
        $columns = max(1, min(4, (int) ($options['columns'] ?? 4)));
        $variant = $this->resolveVariant($options);
        $title = trim((string) ($options['title'] ?? 'Featured Products'));
        $base = ShopBlockSupport::shopBase($options);
        $locale = ShopBlockSupport::locale($options);
        $visitorCtx = ShopBlockSupport::visitorContext($options);

        $products = $this->resolveProducts($visitorCtx, $limit);
        if ($products === []) {
            return '';
        }

        $cardTemplate = $this->resolveCardTemplate($options);
        $twigHtml = ShopBlockSupport::renderTwig($this->twig, 'shop/plugins/featured_products.twig', [
            'title'             => $title,
            'variant'           => $variant,
            'columns'           => $columns,
            'products'          => $products,
            'shop_base'         => $base,
            'card_template'     => $cardTemplate,
            'wrapped_by_chrome' => ShopBlockSupport::isWrappedByChrome($options),
        ]);
        if ($twigHtml !== null) {
            return $twigHtml;
        }

        return $this->renderFallback($products, $title, $variant, $columns, $base, $locale);
    }

    /** @param array<string, mixed> $options */
    private function resolveVariant(array $options): string
    {
        $raw = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'default')));

        return in_array($raw, self::SUPPORTED_VARIANTS, true) ? $raw : 'default';
    }

    /**
     * @param array<string, mixed> $visitorCtx
     * @return list<Product>
     */
    private function resolveProducts(array $visitorCtx, int $limit): array
    {
        if ($this->catalogService === null) {
            return [];
        }
        $allCategories = $this->catalogService->getAllCategories();
        $visible = $this->catalogService->filterProductsByCategoryAccess(
            $this->catalogService->getFeaturedProducts($limit),
            $allCategories,
            $this->viewAccessPolicy,
            $visitorCtx
        );

        return array_slice($visible, 0, $limit);
    }

    /** @param array<string, mixed> $options */
    private function resolveCardTemplate(array $options): string
    {
        if ($this->twig === null) {
            return '';
        }
        $themeKey = preg_replace('/[^a-z0-9_\-]/i', '', (string) ($options['theme_key'] ?? '')) ?: '';
        $defaultCard = 'shop/partials/_product_card.twig';
        $themeCard = $themeKey !== ''
            ? str_replace('shop/', 'shop/themes/' . $themeKey . '/', $defaultCard)
            : '';
        $candidates = $themeCard !== '' ? [$themeCard, $defaultCard] : [$defaultCard];
        foreach ($candidates as $tpl) {
            if ($this->twig->getLoader()->exists($tpl)) {
                return $tpl;
            }
        }

        return '';
    }

    /** @param list<Product> $products */
    private function renderFallback(
        array $products,
        string $title,
        string $variant,
        int $columns,
        string $base,
        string $locale
    ): string {
        $e = ShopBlockSupport::esc(...);
        $heading = $title !== '' ? '<h3 class="shop-widget-title">' . $e($title) . '</h3>' : '';

        if ($variant === 'compact') {
            $items = '';
            foreach ($products as $p) {
                $href = $base . '/p/' . rawurlencode($p->slug);
                $price = ShopBlockSupport::formatPrice($p->salesPriceGross, $p->currency, $locale);
                $items .= '<li class="shop-compact-product-item"><a href="' . $e($href)
                    . '" class="shop-compact-product-link"><strong>' . $e($p->productName)
                    . '</strong> <span class="tabular-nums">' . $e($price) . '</span></a></li>';
            }

            return '<section class="shop-featured-products shop-featured-products--compact">'
                . $heading . '<ul class="shop-compact-product-list">' . $items . '</ul></section>';
        }

        $cards = '';
        foreach ($products as $p) {
            $href = $base . '/p/' . rawurlencode($p->slug);
            $price = ShopBlockSupport::formatPrice($p->salesPriceGross, $p->currency, $locale);
            $cards .= '<div class="product-card-slot"><article class="shop-card shop-mini-product-card">'
                . '<a href="' . $e($href) . '" class="shop-mini-product-card__media"><img src="'
                . $e($p->primaryImageUrl()) . '" alt="' . $e($p->productName)
                . '" width="320" height="320" loading="lazy" class="shop-mini-product-card__img"></a>'
                . '<div class="shop-mini-product-card__body"><h4 class="shop-mini-product-card__title">'
                . '<a href="' . $e($href) . '">' . $e($p->productName) . '</a></h4>'
                . '<span class="shop-mini-product-card__price tabular-nums">' . $e($price)
                . '</span></div></article></div>';
        }

        if ($variant === 'carousel') {
            return '<section class="shop-featured-products shop-featured-products--carousel">'
                . $heading . '<div class="shop-scroller" data-shop-scroller><div class="shop-scroller__track">'
                . $cards . '</div></div></section>';
        }

        return '<section class="shop-featured-products shop-featured-products--' . $e($variant) . '">'
            . $heading . '<div class="shop-featured-grid shop-featured-grid--cols-' . $columns . '">'
            . $cards . '</div></section>';
    }
}
