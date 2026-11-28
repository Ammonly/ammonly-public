<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Interactive Accessible Lookbook Hotspots ("Shop the Look") Widget Block (`lookbook_hotspots`).
 * Snaps pin coordinates to 5% CSS step classes (`shop-hs-x-*` / `shop-hs-y-*`) for strict zero inline `style=`.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class LookbookHotspotsWidgetBlock implements BlockInterface
{
    public const array SUPPORTED_VARIANTS = ['default', 'card'];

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
        $imageUrl = ShopBlockSupport::sanitizeLocalMediaUrl((string) ($options['image_url'] ?? ''), '');
        $base = ShopBlockSupport::shopBase($options);
        $locale = ShopBlockSupport::locale($options);
        $hotspots = $imageUrl !== '' ? $this->normalizeHotspots($options, $base, $locale) : [];
        if ($imageUrl === '' || $hotspots === []) {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $widgetId = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) ($options['widget_id'] ?? 'shop-lookbook'))
            ?: 'shop-lookbook';
        $eyebrow = trim((string) ($options['eyebrow'] ?? ShopBlockSupport::t(
            $this->translator,
            'lookbook_eyebrow',
            'Shop the look',
            [],
            $locale
        )));
        $title = trim((string) ($options['title'] ?? ShopBlockSupport::t(
            $this->translator,
            'lookbook_title',
            'Featured setup',
            [],
            $locale
        )));
        $imageAlt = trim((string) ($options['image_alt'] ?? $title));

        $twigHtml = ShopBlockSupport::renderTwig($this->twig, 'shop/plugins/lookbook_hotspots.twig', [
            'variant'   => $variant,
            'widget_id' => $widgetId,
            'eyebrow'   => $eyebrow,
            'title'     => $title,
            'image_url' => $imageUrl,
            'image_alt' => $imageAlt,
            'hotspots'  => $hotspots,
        ]);

        return $twigHtml ?? $this->renderFallback($variant, $widgetId, $title, $imageUrl, $imageAlt, $hotspots);
    }

    /** @param array<string, mixed> $options */
    private function resolveVariant(array $options): string
    {
        $raw = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'default')));

        return in_array($raw, self::SUPPORTED_VARIANTS, true) ? $raw : 'default';
    }

    /**
     * @param array<string, mixed> $options
     * @return list<array{id: string, x_step: int, y_step: int, title: string, price: string, url: string}>
     */
    private function normalizeHotspots(array $options, string $base, string $locale): array
    {
        $raw = isset($options['hotspots']) && is_array($options['hotspots']) ? $options['hotspots'] : [];
        $visitorCtx = ShopBlockSupport::visitorContext($options);
        $allCats = $this->catalogService !== null ? $this->catalogService->getAllCategories() : [];
        $out = [];

        foreach (array_slice($raw, 0, 10) as $idx => $spot) {
            if (!is_array($spot)) {
                continue;
            }
            $normalized = $this->normalizeSingleHotspot($spot, $idx, $allCats, $visitorCtx, $base, $locale);
            if ($normalized !== null) {
                $out[] = $normalized;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed>                             $spot
     * @param list<\App\Modules\Shop\Catalog\Domain\Model\Category> $allCats
     * @param array<string, mixed>                             $visitorCtx
     * @return array{id: string, x_step: int, y_step: int, title: string, price: string, url: string}|null
     */
    private function normalizeSingleHotspot(
        array $spot,
        int $idx,
        array $allCats,
        array $visitorCtx,
        string $base,
        string $locale
    ): ?array {
        $title = trim((string) ($spot['title'] ?? $spot['label'] ?? ''));
        $price = trim((string) ($spot['price'] ?? ''));
        $url = SafeStorefrontUrlFilter::sanitize(trim((string) ($spot['url'] ?? '')), '#');
        $enriched = $this->resolveCatalogHotspot($spot, $allCats, $visitorCtx, $base, $locale);
        if ($enriched === false) {
            return null;
        }
        if ($enriched !== null) {
            $title = $title !== '' ? $title : $enriched['title'];
            $price = $price !== '' ? $price : $enriched['price'];
            $url = $enriched['url'];
        }
        if ($title === '') {
            return null;
        }

        return [
            'id'     => 'hs-' . $idx,
            'x_step' => $this->snapCoord((float) ($spot['x'] ?? 50)),
            'y_step' => $this->snapCoord((float) ($spot['y'] ?? 50)),
            'title'  => $title,
            'price'  => $price,
            'url'    => $url,
        ];
    }

    /**
     * @param array<string, mixed>                             $spot
     * @param list<\App\Modules\Shop\Catalog\Domain\Model\Category> $allCats
     * @param array<string, mixed>                             $visitorCtx
     * @return array{title: string, price: string, url: string}|false|null
     */
    private function resolveCatalogHotspot(
        array $spot,
        array $allCats,
        array $visitorCtx,
        string $base,
        string $locale
    ): array|false|null {
        $prodId = isset($spot['product_id']) ? (int) $spot['product_id'] : 0;
        $prodSlug = trim((string) ($spot['product_slug'] ?? ''));
        $lookupKey = $prodId > 0 ? $prodId : $prodSlug;
        $found = ($this->catalogService !== null && ($prodId > 0 || $prodSlug !== ''))
            ? $this->catalogService->getProduct($lookupKey)
            : null;
        if ($found === null || $this->catalogService === null) {
            return null;
        }
        $allowed = $this->catalogService->filterProductsByCategoryAccess(
            [$found],
            $allCats,
            $this->viewAccessPolicy,
            $visitorCtx
        );

        return $allowed === [] ? false : [
            'title' => $found->productName,
            'price' => ShopBlockSupport::formatPrice($found->salesPriceGross, $found->currency, $locale),
            'url'   => $base . '/p/' . rawurlencode($found->slug),
        ];
    }

    private function snapCoord(float $percent): int
    {
        $clamped = max(0.0, min(100.0, $percent));

        return (int) (round($clamped / 5.0) * 5);
    }

    /**
     * @param list<array{id: string, x_step: int, y_step: int, title: string, price: string, url: string}> $hotspots
     */
    private function renderFallback(
        string $variant,
        string $widgetId,
        string $title,
        string $imageUrl,
        string $imageAlt,
        array $hotspots
    ): string {
        $e = ShopBlockSupport::esc(...);
        $pins = '';
        foreach ($hotspots as $idx => $s) {
            $popId = $widgetId . '-spot-' . $idx;
            $pins .= '<div class="shop-lookbook-pin shop-hs-x-' . $s['x_step'] . ' shop-hs-y-' . $s['y_step']
                . '" data-lookbook-pin><button type="button" class="shop-lookbook-pin__btn" data-hotspot-btn '
                . 'aria-expanded="false" aria-controls="' . $e($popId) . '" aria-label="' . $e($s['title'])
                . '" title="' . $e($s['title']) . '"><i class="bi bi-plus-lg" aria-hidden="true"></i></button>'
                . '<div id="' . $e($popId) . '" class="shop-card shop-lookbook-popover" data-hotspot-popover hidden>'
                . '<strong class="shop-lookbook-popover__title">' . $e($s['title']) . '</strong>'
                . ($s['price'] !== '' ? '<span class="shop-lookbook-popover__price tabular-nums">'
                    . $e($s['price']) . '</span>' : '')
                . '<a href="' . $e($s['url']) . '" class="shop-btn shop-btn--primary shop-btn--sm">View item</a>'
                . '</div></div>';
        }

        return '<section class="shop-lookbook shop-lookbook--' . $e($variant) . '" data-lookbook-widget>'
            . ($title !== '' ? '<h3 class="shop-widget-title">' . $e($title) . '</h3>' : '')
            . '<div class="shop-lookbook__stage"><img src="' . $e($imageUrl) . '" alt="' . $e($imageAlt)
            . '" width="1200" height="720" loading="lazy" class="shop-lookbook__img">' . $pins
            . '</div></section>';
    }
}
