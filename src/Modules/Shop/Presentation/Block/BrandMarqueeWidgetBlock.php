<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Catalog\Domain\Model\ShopSupplier;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Brand & Manufacturer Logo Marquee / Strip Widget Block (`brand_marquee`)
 * backed by `ShopCatalogService::getSuppliers()`.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class BrandMarqueeWidgetBlock implements BlockInterface
{
    public const array SUPPORTED_VARIANTS = ['default', 'grid', 'compact'];

    public function __construct(
        private ?ShopCatalogService $catalogService = null,
        private ?TwigEnvironment $twig = null,
        private ?TranslatorInterface $translator = null
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $limit = max(1, min(24, (int) ($options['limit'] ?? 12)));
        $allBrands = $this->resolveBrands($options);
        if ($allBrands === []) {
            return '';
        }

        $brands = array_slice($allBrands, 0, $limit);
        $variant = $this->resolveVariant($options);
        $locale = ShopBlockSupport::locale($options);
        $base = ShopBlockSupport::shopBase($options);
        $eyebrow = trim((string) ($options['eyebrow'] ?? ShopBlockSupport::t(
            $this->translator,
            'brand_marquee_eyebrow',
            'Trusted partners',
            [],
            $locale
        )));
        $title = trim((string) ($options['title'] ?? ShopBlockSupport::t(
            $this->translator,
            'brand_marquee_title',
            'Authorized brands & manufacturers',
            [],
            $locale
        )));

        $twigHtml = ShopBlockSupport::renderTwig($this->twig, 'shop/plugins/brand_marquee.twig', [
            'variant'     => $variant,
            'eyebrow'     => $eyebrow,
            'title'       => $title,
            'brands'      => $brands,
            'total_count' => count($allBrands),
            'shop_base'   => $base,
        ]);
        if ($twigHtml !== null) {
            return $twigHtml;
        }

        return $this->renderFallback($variant, $title, $brands, $base);
    }

    /** @param array<string, mixed> $options */
    private function resolveVariant(array $options): string
    {
        $raw = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'default')));

        return in_array($raw, self::SUPPORTED_VARIANTS, true) ? $raw : 'default';
    }

    /**
     * @param array<string, mixed> $options
     * @return list<array{name: string, slug: string, logo_url: string}>
     */
    private function resolveBrands(array $options): array
    {
        $fallbackBrands = $this->catalogService !== null ? $this->catalogService->getSuppliers() : [];
        $source = isset($options['suppliers']) && is_array($options['suppliers']) && $options['suppliers'] !== []
            ? $options['suppliers']
            : $fallbackBrands;

        $out = [];
        foreach ($source as $entry) {
            if ($entry instanceof ShopSupplier) {
                $out[] = [
                    'name'     => $entry->name,
                    'slug'     => $entry->slug,
                    'logo_url' => ShopBlockSupport::sanitizeLocalMediaUrl((string) ($entry->logoUrl ?? ''), ''),
                ];
                continue;
            }
            if (!is_array($entry)) {
                continue;
            }
            $name = trim((string) ($entry['name'] ?? ''));
            $slug = trim((string) ($entry['slug'] ?? ''));
            if ($name !== '' && $slug !== '') {
                $out[] = [
                    'name'     => $name,
                    'slug'     => $slug,
                    'logo_url' => ShopBlockSupport::sanitizeLocalMediaUrl((string) ($entry['logo_url'] ?? ''), ''),
                ];
            }
        }

        return $out;
    }

    /**
     * @param list<array{name: string, slug: string, logo_url: string}> $brands
     */
    private function renderFallback(string $variant, string $title, array $brands, string $base): string
    {
        $e = ShopBlockSupport::esc(...);
        $tiles = '';
        foreach ($brands as $b) {
            $href = $base . '/supplier/' . rawurlencode($b['slug']);
            $inner = $b['logo_url'] !== ''
                ? '<img src="' . $e($b['logo_url']) . '" alt="' . $e($b['name'])
                    . '" width="140" height="48" loading="lazy" class="shop-brand-tile__logo">'
                : '<span class="shop-brand-tile__name">' . $e($b['name']) . '</span>';
            $tiles .= '<a href="' . $e($href) . '" class="shop-card shop-brand-tile">' . $inner . '</a>';
        }
        $wrapCls = $variant === 'grid' ? 'shop-brand-marquee__grid' : 'shop-brand-marquee__scroller';

        return '<section class="shop-brand-marquee shop-brand-marquee--' . $e($variant) . '">'
            . ($title !== '' ? '<h3 class="shop-widget-title">' . $e($title) . '</h3>' : '')
            . '<div class="' . $wrapCls . '">' . $tiles . '</div></section>';
    }
}
