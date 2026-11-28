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
 * Recently Viewed Products horizontal scroll-snap carousel Widget Block (`recently_viewed`).
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class RecentlyViewedWidgetBlock implements BlockInterface
{
    public const array SUPPORTED_VARIANTS = ['default', 'carousel', 'compact'];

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
        $products = $this->resolveProducts($options, $limit);
        if ($products === []) {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $locale = ShopBlockSupport::locale($options);
        $base = ShopBlockSupport::shopBase($options);
        $eyebrow = trim((string) ($options['eyebrow'] ?? ShopBlockSupport::t(
            $this->translator,
            'recently_viewed_eyebrow',
            'Continue browsing',
            [],
            $locale
        )));
        $title = trim((string) ($options['title'] ?? ShopBlockSupport::t(
            $this->translator,
            'recently_viewed_title',
            'Recently viewed',
            [],
            $locale
        )));

        $cardTemplate = $this->twig !== null && $this->twig->getLoader()->exists('shop/partials/_product_card.twig')
            ? 'shop/partials/_product_card.twig'
            : '';

        $twigHtml = ShopBlockSupport::renderTwig($this->twig, 'shop/plugins/recently_viewed.twig', [
            'variant'       => $variant,
            'eyebrow'       => $eyebrow,
            'title'         => $title,
            'products'      => $products,
            'shop_base'     => $base,
            'card_template' => $cardTemplate,
        ]);
        if ($twigHtml !== null) {
            return $twigHtml;
        }

        return $this->renderFallback($variant, $title, $products, $base, $locale);
    }

    /** @param array<string, mixed> $options */
    private function resolveVariant(array $options): string
    {
        $raw = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'carousel')));

        return in_array($raw, self::SUPPORTED_VARIANTS, true) ? $raw : 'carousel';
    }

    /**
     * @param array<string, mixed> $options
     * @return list<Product>
     */
    private function resolveProducts(array $options, int $limit): array
    {
        $candidates = $this->collectCandidateProducts($options, $limit);
        if ($candidates === []) {
            return [];
        }
        if ($this->catalogService !== null) {
            $candidates = $this->catalogService->filterProductsByCategoryAccess(
                $candidates,
                $this->catalogService->getAllCategories(),
                $this->viewAccessPolicy,
                ShopBlockSupport::visitorContext($options)
            );
        }

        return array_slice($candidates, 0, $limit);
    }

    /**
     * @param array<string, mixed> $options
     * @return list<Product>
     */
    private function collectCandidateProducts(array $options, int $limit): array
    {
        if (isset($options['products']) && is_array($options['products'])) {
            return array_values(array_filter($options['products'], static fn(mixed $p): bool => $p instanceof Product));
        }
        if (!isset($options['product_ids']) || !is_array($options['product_ids']) || $this->catalogService === null) {
            return [];
        }
        $foundList = [];
        foreach (array_slice($options['product_ids'], 0, $limit) as $rawId) {
            $id = (int) $rawId;
            $found = $id > 0 ? $this->catalogService->getProduct($id) : null;
            if ($found !== null) {
                $foundList[] = $found;
            }
        }

        return $foundList;
    }

    /** @param list<Product> $products */
    private function renderFallback(
        string $variant,
        string $title,
        array $products,
        string $base,
        string $locale
    ): string {
        $e = ShopBlockSupport::esc(...);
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

        return '<section class="shop-recently-viewed shop-recently-viewed--' . $e($variant) . '">'
            . ($title !== '' ? '<h3 class="shop-widget-title">' . $e($title) . '</h3>' : '')
            . '<div class="shop-scroller" data-shop-scroller><div class="shop-scroller__track">'
            . $cards . '</div></div></section>';
    }
}
