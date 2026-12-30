<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Content\HeroBanner\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Commerce\Catalog\Domain\Model\Product;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlFilter;
use DateTimeImmutable;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Storefront Hero Stage & Accessible Slider Page Plugin driven by `params_json`,
 * active template `hero_variant` (`clean_commerce`|`editorial_lookbook`|`bento_mosaic`|`wcag_clean`|`orbital_3d`),
 * scheduled `slides[]`, optional local video/mobile artwork, countdown, and live catalog entities.
 */
final readonly class HeroBannerWidgetBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = [
        'default',
        'clean_commerce',
        'orbital_3d',
        'editorial_lookbook',
        'bento_mosaic',
        'wcag_clean',
        'slider',
    ];

    private HeroBannerVariantRenderer $variantRenderer;

    public function __construct(
        private ?CmsCatalogService $catalogService = null,
        private TierVisibilityAccessPolicy $viewAccessPolicy = new TierVisibilityAccessPolicy(),
        ?HeroBannerVariantRenderer $variantRenderer = null,
        ?TwigEnvironment $twig = null,
        ?TranslatorInterface $translator = null,
    ) {
        parent::__construct($twig, $translator);
        $this->variantRenderer = $variantRenderer ?? new HeroBannerVariantRenderer($this->twig);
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
        $now = isset($options['now']) && $options['now'] instanceof DateTimeImmutable
            ? $options['now']
            : new DateTimeImmutable();

        $slides = $this->resolveScheduledSlides($options, $now);
        if ($slides === []) {
            return '';
        }

        $variant = $this->resolveHeroVariant($options);
        $shopBase = CmsBlockSupport::shopBase($options);
        $visitorCtx = CmsBlockSupport::visitorContext($options);

        $categories = ($variant === 'bento_mosaic' && $this->catalogService !== null)
            ? $this->catalogService->filterAccessibleCategories(
                $this->catalogService->getAllCategories(),
                $this->viewAccessPolicy,
                $visitorCtx,
            )
            : [];

        $autoplayMs = array_key_exists('autoplay_ms', $options)
            ? max(0, (int) $options['autoplay_ms'])
            : 6000;

        return $this->variantRenderer->renderStage(
            $variant,
            $slides,
            [
                'variant_attr' => $variant === 'orbital_3d' ? 'clean_commerce' : $variant,
                'autoplay_ms'  => $autoplayMs,
                'slider_id'    => (string) ($options['slider_id'] ?? 'ammonlyHero'),
                'shop_base'    => $shopBase,
            ],
            $categories,
        );
    }

    /** @param array<string, mixed> $options */
    private function resolveHeroVariant(array $options): string
    {
        $visitorCtx = CmsBlockSupport::visitorContext($options);
        $raw = strtolower(trim((string) (
            $options['hero_variant']
            ?? $options['display_variant']
            ?? $options['variant']
            ?? $visitorCtx['hero_variant']
            ?? ''
        )));
        if (in_array($raw, self::SUPPORTED_VARIANTS, true)) {
            return match ($raw) {
                'default', 'orbital_3d', 'slider' => 'clean_commerce',
                default => $raw,
            };
        }
        $preset = strtolower(trim((string) ($options['preset'] ?? ($visitorCtx['preset'] ?? ''))));

        return match ($preset) {
            'atelier-editorial' => 'editorial_lookbook',
            'pulse-bento'       => 'bento_mosaic',
            'wcag-aaa'          => 'wcag_clean',
            default             => 'clean_commerce',
        };
    }

    /**
     * @param array<string, mixed> $options
     * @return list<array<string, mixed>>
     */
    private function resolveScheduledSlides(array $options, DateTimeImmutable $now): array
    {
        $rawSlides = isset($options['slides']) && is_array($options['slides']) && $options['slides'] !== []
            ? $options['slides']
            : [$options];

        $normalized = [];
        foreach ($rawSlides as $rawSlide) {
            if (!is_array($rawSlide)) {
                continue;
            }
            $slide = $this->resolveEligibleSlide($options, $rawSlide, $now);
            if ($slide !== null) {
                $normalized[] = $slide;
            }
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $rawSlide
     * @return array<string, mixed>|null
     */
    private function resolveEligibleSlide(array $options, array $rawSlide, DateTimeImmutable $now): ?array
    {
        $merged = $rawSlide === $options ? $options : array_merge($options, $rawSlide);
        $publishUp = isset($merged['publish_up']) ? (string) $merged['publish_up'] : null;
        $publishDown = isset($merged['publish_down']) ? (string) $merged['publish_down'] : null;
        if (!CmsBlockSupport::isWithinSchedule($publishUp, $publishDown, $now)) {
            return null;
        }
        $titleLead = trim((string) ($merged['title_lead'] ?? ''));
        $titleAccent = trim((string) ($merged['title_accent'] ?? ''));
        if ($titleLead === '' && $titleAccent === '') {
            return null;
        }

        return $this->buildNormalizedSlide($merged, $titleLead, $titleAccent);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function buildNormalizedSlide(array $options, string $titleLead, string $titleAccent): array
    {
        $locale = CmsBlockSupport::locale($options);
        $base = CmsBlockSupport::shopBase($options);
        $product = $this->resolveShowcaseProduct($options);

        $rawPrimaryUrl = trim((string) ($options['primary_cta_url'] ?? '#categories'));
        $rawSecondaryUrl = trim((string) ($options['secondary_cta_url'] ?? ($base . '/services')));
        $rawShowcaseUrl = trim((string) ($options['showcase_url'] ?? ($base . '/products')));
        $rawImg = trim((string) ($options['showcase_image'] ?? ''));
        $fallbackImg = $rawImg !== '' ? CmsBlockSupport::sanitizeLocalMediaUrl($rawImg, '') : '';
        $prodImg = $product !== null ? $product->primaryImageUrl() : $fallbackImg;
        $mobileImg = CmsBlockSupport::sanitizeLocalMediaUrl((string) ($options['mobile_image'] ?? ''), '');
        $videoUrl = CmsBlockSupport::sanitizeLocalMediaUrl((string) ($options['video_url'] ?? ''), '');

        $netStr = $product !== null
            ? CmsBlockSupport::formatPrice($product->salesPriceNet, $product->currency, $locale)
            : trim((string) ($options['showcase_price_net'] ?? ''));
        $grossStr = $product !== null
            ? CmsBlockSupport::formatPrice($product->salesPriceGross, $product->currency, $locale)
            : trim((string) ($options['showcase_price_gross'] ?? ''));

        $defaultPrimary = CmsBlockSupport::t($this->translator, 'hero_browse_catalog', 'Browse catalog', [], $locale);
        $defaultSecondary = CmsBlockSupport::t($this->translator, 'hero_services_cta', 'Services', [], $locale);

        return [
            'title_lead'        => $titleLead,
            'title_accent'      => $titleAccent,
            'badge_lead'        => trim((string) ($options['badge_lead'] ?? '')),
            'badge_tag'         => trim((string) ($options['badge_tag'] ?? '')),
            'subtitle'          => trim((string) ($options['subtitle'] ?? '')),
            'primary_label'     => trim((string) ($options['primary_cta_label'] ?? $defaultPrimary)),
            'primary_url'       => SafeCmsUrlFilter::sanitize($rawPrimaryUrl, '#'),
            'secondary_label'   => trim((string) ($options['secondary_cta_label'] ?? $defaultSecondary)),
            'secondary_url'     => SafeCmsUrlFilter::sanitize($rawSecondaryUrl, '#'),
            'card_tag'          => trim((string) ($options['showcase_badge'] ?? CmsBlockSupport::t(
                $this->translator,
                'hero_featured_tag',
                'Featured offer',
                [],
                $locale,
            ))),
            'stock_label'       => trim((string) ($options['showcase_stock_label'] ?? CmsBlockSupport::t(
                $this->translator,
                'hero_in_stock',
                'In stock',
                [],
                $locale,
            ))),
            'tax_label'         => trim((string) ($options['showcase_tax_label'] ?? CmsBlockSupport::t(
                $this->translator,
                'hero_net_price_label',
                'net price · VAT invoice',
                [],
                $locale,
            ))),
            'gross_tax_label'   => CmsBlockSupport::t(
                $this->translator,
                'hero_gross_price_label',
                'gross price (incl. VAT)',
                [],
                $locale,
            ),
            'net_label'         => trim((string) ($options['net_label'] ?? CmsBlockSupport::t(
                $this->translator,
                'hero_net_short',
                'Net',
                [],
                $locale,
            ))),
            'gross_label'       => trim((string) ($options['gross_label'] ?? CmsBlockSupport::t(
                $this->translator,
                'hero_gross_short',
                'Gross',
                [],
                $locale,
            ))),
            'partner_title'     => trim((string) ($options['floating_bottom_title'] ?? CmsBlockSupport::t(
                $this->translator,
                'hero_authorized_partners',
                'Authorized distribution',
                [],
                $locale,
            ))),
            'suppliers_summary' => $this->resolveSuppliersSummary(
                (string) ($options['floating_bottom_subtitle'] ?? ''),
            ),
            'prod_name'         => $product !== null
                ? $product->productName
                : trim((string) ($options['showcase_title'] ?? '')),
            'prod_sku'          => $product !== null && $product->sku !== null
                ? $product->sku
                : trim((string) ($options['showcase_sku'] ?? '')),
            'prod_url'          => $product !== null
                ? $base . '/p/' . rawurlencode($product->slug)
                : SafeCmsUrlFilter::sanitize($rawShowcaseUrl, '#'),
            'prod_img'          => $prodImg,
            'mobile_image'      => $mobileImg,
            'video_url'         => $videoUrl,
            'countdown_until'   => CmsBlockSupport::sanitizeCountdownDate(
                (string) ($options['countdown_until'] ?? ''),
            ),
            'net_str'           => $netStr,
            'gross_str'         => $grossStr,
            'price_net'         => $product?->salesPriceNet,
            'price_gross'       => $product?->salesPriceGross,
            'metrics'           => $this->normalizeMetrics($options['metrics'] ?? []),
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function normalizeMetrics(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $clean = [];
        foreach ($raw as $m) {
            if (!is_array($m)) {
                continue;
            }
            $val = trim((string) ($m['value'] ?? ''));
            $lbl = trim((string) ($m['label'] ?? ''));
            if ($val !== '' && $lbl !== '') {
                $clean[] = ['value' => $val, 'label' => $lbl];
            }
        }

        return $clean;
    }

    /** @param array<string, mixed> $options */
    private function resolveShowcaseProduct(array $options): ?Product
    {
        if ($this->catalogService === null) {
            return null;
        }
        $featured = $this->catalogService->filterProductsByCategoryAccess(
            $this->catalogService->getFeaturedProducts(8),
            $this->catalogService->getAllCategories(),
            $this->viewAccessPolicy,
            CmsBlockSupport::visitorContext($options),
        );
        $targetSku = trim((string) ($options['showcase_sku'] ?? ''));
        if ($targetSku !== '') {
            foreach ($featured as $item) {
                if ($item->sku === $targetSku) {
                    return $item;
                }
            }
        }

        return $featured[0] ?? null;
    }

    private function resolveSuppliersSummary(string $fallback): string
    {
        if ($this->catalogService !== null) {
            $suppliers = $this->catalogService->getSuppliers();
            if ($suppliers !== []) {
                $names = array_slice(array_map(static fn($s): string => $s->name, $suppliers), 0, 4);

                return implode(' • ', $names);
            }
        }

        return trim($fallback);
    }
}
