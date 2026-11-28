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
use Yiisoft\Translator\TranslatorInterface;

/**
 * Modular Home Merchandising Tabs Widget Block (`home_merchandising_tabs`)
 * rendering Featured / New Arrivals / Bestsellers / Promotions tabs for widgetized `home-main` layouts.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class HomeMerchandisingTabsWidgetBlock implements BlockInterface
{
    public const array SUPPORTED_VARIANTS = ['default', 'carousel', 'grid'];

    public function __construct(
        private ?ShopCatalogService $catalogService = null,
        private StorefrontViewAccessPolicy $viewAccessPolicy = new StorefrontViewAccessPolicy(),
        private ?TwigEnvironment $twig = null,
        private ?TranslatorInterface $translator = null
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $limit = max(1, min(16, (int) ($options['limit'] ?? 8)));
        $locale = ShopBlockSupport::locale($options);
        $base = ShopBlockSupport::shopBase($options);
        $tabs = $this->resolveTabs($options, $limit, $locale);
        if ($tabs === []) {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $widgetId = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) ($options['widget_id'] ?? 'homeMerchWidget'))
            ?: 'homeMerchWidget';
        $eyebrow = trim((string) ($options['eyebrow'] ?? ShopBlockSupport::t(
            $this->translator,
            'home_merch_eyebrow',
            'Curated assortment',
            [],
            $locale
        )));
        $title = trim((string) ($options['title'] ?? ShopBlockSupport::t(
            $this->translator,
            'home_merch_title',
            'Featured products',
            [],
            $locale
        )));
        $cardTemplate = $this->twig !== null && $this->twig->getLoader()->exists('shop/partials/_product_card.twig')
            ? 'shop/partials/_product_card.twig'
            : '';

        $twigHtml = ShopBlockSupport::renderTwig($this->twig, 'shop/plugins/home_merchandising_tabs.twig', [
            'variant'       => $variant,
            'widget_id'     => $widgetId,
            'eyebrow'       => $eyebrow,
            'title'         => $title,
            'tabs'          => $tabs,
            'shop_base'     => $base,
            'card_template' => $cardTemplate,
        ]);
        if ($twigHtml !== null) {
            return $twigHtml;
        }

        return $this->renderFallback($variant, $widgetId, $title, $tabs, $base, $locale);
    }

    /** @param array<string, mixed> $options */
    private function resolveVariant(array $options): string
    {
        $raw = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'default')));

        return in_array($raw, self::SUPPORTED_VARIANTS, true) ? $raw : 'default';
    }

    /**
     * @param array<string, mixed> $options
     * @return list<array{key: string, label: string, products: list<Product>}>
     */
    private function resolveTabs(array $options, int $limit, string $locale): array
    {
        $visitorCtx = ShopBlockSupport::visitorContext($options);
        $definitions = [
            'featured'    => [
                'opt'   => 'featured_products',
                'label' => ShopBlockSupport::t($this->translator, 'home_merch_featured', 'Featured', [], $locale),
                'sort'  => null,
            ],
            'newest'      => [
                'opt'   => 'newest_products',
                'label' => ShopBlockSupport::t($this->translator, 'home_merch_new', 'New arrivals', [], $locale),
                'sort'  => 'newest',
            ],
            'bestsellers' => [
                'opt'   => 'bestseller_products',
                'label' => ShopBlockSupport::t($this->translator, 'home_merch_bestsellers', 'Bestsellers', [], $locale),
                'sort'  => 'bestsellers',
            ],
            'promotions'  => [
                'opt'   => 'promo_products',
                'label' => ShopBlockSupport::t($this->translator, 'home_merch_promotions', 'Promotions', [], $locale),
                'sort'  => 'price_asc',
            ],
        ];

        $allCats = $this->catalogService !== null ? $this->catalogService->getAllCategories() : [];
        $tabs = [];
        foreach ($definitions as $key => $def) {
            $items = $this->extractProductList($options[$def['opt']] ?? null);
            if ($items === [] && $this->catalogService !== null) {
                $items = $key === 'featured'
                    ? $this->catalogService->getFeaturedProducts($limit)
                    : $this->catalogService->getActiveProducts(sortBy: (string) $def['sort'], limit: $limit);
            }
            if ($items !== [] && $this->catalogService !== null) {
                $items = $this->catalogService->filterProductsByCategoryAccess(
                    $items,
                    $allCats,
                    $this->viewAccessPolicy,
                    $visitorCtx
                );
            }
            $sliced = array_slice($items, 0, $limit);
            if ($sliced !== []) {
                $tabs[] = ['key' => $key, 'label' => $def['label'], 'products' => $sliced];
            }
        }

        return $tabs;
    }

    /** @return list<Product> */
    private function extractProductList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $entry) {
            if ($entry instanceof Product) {
                $out[] = $entry;
            }
        }

        return $out;
    }

    /**
     * @param list<array{key: string, label: string, products: list<Product>}> $tabs
     */
    private function renderFallback(
        string $variant,
        string $widgetId,
        string $title,
        array $tabs,
        string $base,
        string $locale
    ): string {
        $e = ShopBlockSupport::esc(...);
        $navHtml = '';
        $panesHtml = '';
        foreach ($tabs as $idx => $tab) {
            $active = $idx === 0;
            $tabId = $widgetId . '-tab-' . $tab['key'];
            $paneId = $widgetId . '-pane-' . $tab['key'];
            $btnCls = $active
                ? 'shop-btn shop-btn--sm shop-btn--primary active'
                : 'shop-btn shop-btn--sm shop-btn--ghost';
            $navHtml .= '<li class="nav-item" role="presentation"><button class="' . $btnCls . '" id="' . $e($tabId)
                . '" data-bs-toggle="tab" data-bs-target="#' . $e($paneId) . '" type="button" role="tab" '
                . 'aria-selected="' . ($active ? 'true' : 'false') . '">' . $e($tab['label']) . '</button></li>';
            $cards = '';
            foreach ($tab['products'] as $p) {
                $href = $base . '/p/' . rawurlencode($p->slug);
                $price = ShopBlockSupport::formatPrice($p->salesPriceGross, $p->currency, $locale);
                $cards .= '<div class="product-card-slot"><article class="shop-card shop-mini-product-card">'
                    . '<a href="' . $e($href) . '" class="shop-mini-product-card__link">' . $e($p->productName)
                    . '</a> <span class="tabular-nums">' . $e($price) . '</span></article></div>';
            }
            $wrapCls = $variant === 'carousel' ? 'shop-scroller__track' : 'shop-merch-grid';
            $panesHtml .= '<div class="tab-pane fade' . ($active ? ' show active' : '') . '" id="' . $e($paneId)
                . '" role="tabpanel"><div class="' . $wrapCls . '">' . $cards . '</div></div>';
        }

        return '<section class="shop-home-section shop-merch-widget shop-merch-widget--' . $e($variant) . '">'
            . ($title !== '' ? '<h2 class="shop-section-head__title">' . $e($title) . '</h2>' : '')
            . '<ul class="nav shop-merch-tabs" id="' . $e($widgetId) . '-tabs" data-merch-tabs role="tablist">'
            . $navHtml . '</ul><div class="tab-content">' . $panesHtml . '</div></section>';
    }
}
