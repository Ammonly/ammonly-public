<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Banners\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Category;
use Twig\Environment as TwigEnvironment;
use App\Modules\Cms\Start\Settings\Presentation\Block\CmsBlockSupport;

/**
 * Renders Storefront Hero stages (`clean_commerce`, `editorial_lookbook`, `bento_mosaic`, `wcag_clean`)
 * and accessible multi-slide carousels via Twig templates (`shop/plugins/hero/*.twig`) with safe HTML fallback.
 *
 * @package App\Modules\Cms\Presentation\Block
 */
final readonly class HeroBannerVariantRenderer
{
    private const string ANCHOR_OPEN = '<a href="';
    private const string SPAN_OPEN = '<span>';
    private const string SPAN_CLOSE = '</span>';
    private const string SPAN_ANCHOR_CLOSE = '</span></a>';
    private const string DIV_CLOSE = '</div>';
    private const string SECTION_CLOSE = '</section>';
    private const string BTN_PRIMARY_LG = 'shop-btn shop-btn--primary shop-btn--lg';

    public function __construct(
        private ?TwigEnvironment $twig = null
    ) {
    }

    /**
     * Renders single-slide or multi-slide Hero stage using Twig when available, falling back to safe HTML.
     *
     * @param list<array<string, mixed>> $slides
     * @param array<string, mixed>       $sliderOptions
     * @param list<Category>             $categories
     */
    public function renderStage(
        string $variant,
        array $slides,
        array $sliderOptions = [],
        array $categories = []
    ): string {
        if ($slides === []) {
            return '';
        }

        $canonical = $this->normalizeVariant($variant);
        $variantAttr = trim((string) ($sliderOptions['variant_attr'] ?? $canonical));
        $shopBase = (string) ($sliderOptions['shop_base'] ?? '/cms');
        $autoplayMs = max(0, (int) ($sliderOptions['autoplay_ms'] ?? 6000));
        $sliderId = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) ($sliderOptions['slider_id'] ?? 'ammonlyHero'))
            ?: 'ammonlyHero';

        $twigHtml = CmsBlockSupport::renderTwig($this->twig, 'cms/plugins/hero/slider.twig', [
            'variant' => $canonical, 'variant_attr' => $variantAttr, 'slides' => $slides,
            'categories' => $categories, 'autoplay_ms' => $autoplayMs, 'slider_id' => $sliderId,
            'shop_base' => $shopBase,
        ]);

        return $twigHtml ?? (count($slides) === 1
            ? $this->renderSingleSlideFallback($canonical, $slides[0], $categories, $shopBase)
            : $this->renderMultiSlideFallback($canonical, $slides, $categories, $sliderId, $autoplayMs, $shopBase));
    }

    /** @param array<string, mixed> $data */
    public function renderCleanCommerce(array $data): string
    {
        return CmsBlockSupport::renderTwig($this->twig, 'cms/plugins/hero/clean_commerce.twig', [
            'slide' => $data, 'slide_index' => 0, 'is_in_slider' => false,
            'hero_id' => 'ammonlyHero', 'variant_attr' => 'clean_commerce',
        ]) ?? $this->renderCleanCommerceFallback($data);
    }

    /** @param array<string, mixed> $data */
    public function renderEditorialLookbook(array $data): string
    {
        return CmsBlockSupport::renderTwig($this->twig, 'cms/plugins/hero/editorial_lookbook.twig', [
            'slide' => $data, 'slide_index' => 0, 'is_in_slider' => false, 'hero_id' => 'ammonlyHero',
        ]) ?? $this->renderEditorialFallback($data);
    }

    /**
     * @param array<string, mixed> $data
     * @param list<Category>       $categories
     */
    public function renderBentoMosaic(array $data, array $categories = [], string $shopBase = '/cms'): string
    {
        return CmsBlockSupport::renderTwig($this->twig, 'cms/plugins/hero/bento_mosaic.twig', [
            'slide' => $data, 'slide_index' => 0, 'is_in_slider' => false,
            'hero_id' => 'ammonlyHero', 'categories' => $categories, 'shop_base' => $shopBase,
        ]) ?? $this->renderBentoFallback($data, $categories, $shopBase);
    }

    /** @param array<string, mixed> $data */
    public function renderWcagClean(array $data): string
    {
        return CmsBlockSupport::renderTwig($this->twig, 'cms/plugins/hero/wcag_clean.twig', [
            'slide' => $data, 'slide_index' => 0, 'is_in_slider' => false, 'hero_id' => 'ammonlyHero',
        ]) ?? $this->renderWcagFallback($data);
    }

    private function normalizeVariant(string $variant): string
    {
        return match (strtolower(trim($variant))) {
            'editorial_lookbook' => 'editorial_lookbook',
            'bento_mosaic'       => 'bento_mosaic',
            'wcag_clean'         => 'wcag_clean',
            default              => 'clean_commerce',
        };
    }

    /**
     * @param array<string, mixed> $slide
     * @param list<Category>       $categories
     */
    private function renderSingleSlideFallback(
        string $canonical,
        array $slide,
        array $categories,
        string $shopBase
    ): string {
        return match ($canonical) {
            'editorial_lookbook' => $this->renderEditorialFallback($slide),
            'bento_mosaic'       => $this->renderBentoFallback($slide, $categories, $shopBase),
            'wcag_clean'         => $this->renderWcagFallback($slide),
            default              => $this->renderCleanCommerceFallback($slide),
        };
    }

    /**
     * @param list<array<string, mixed>> $slides
     * @param list<Category>             $categories
     */
    private function renderMultiSlideFallback(
        string $canonical,
        array $slides,
        array $categories,
        string $sliderId,
        int $autoplayMs,
        string $shopBase
    ): string {
        $slidesHtml = '';
        $dotsHtml = '';
        foreach ($slides as $idx => $slide) {
            $activeCls = $idx === 0 ? ' is-active' : '';
            $hiddenAttr = $idx === 0 ? '' : ' hidden aria-hidden="true"';
            $slidesHtml .= '<div class="shop-hero-slide' . $activeCls . '" role="group" '
                . 'aria-roledescription="slide" data-hero-slide="' . $idx . '"' . $hiddenAttr . '>'
                . $this->renderSingleSlideFallback($canonical, $slide, $categories, $shopBase) . self::DIV_CLOSE;
            $curAttr = $idx === 0 ? ' aria-current="true"' : '';
            $dotsHtml .= '<button type="button" class="shop-hero-dot' . $activeCls . '" data-hero-dot="' . $idx
                . '" aria-label="Slide ' . ($idx + 1) . '" title="Slide ' . ($idx + 1) . '"' . $curAttr . '></button>';
        }

        return '<section class="shop-hero-slider" id="' . $this->esc($sliderId)
            . '" role="region" aria-roledescription="carousel" data-hero-slider="1" '
            . 'data-hero-variant="' . $this->esc($canonical) . '" data-autoplay-ms="' . $autoplayMs . '">'
            . '<div class="shop-hero-slides" data-hero-track>' . $slidesHtml . self::DIV_CLOSE
            . '<div class="shop-hero-controls"><div class="container-xl shop-hero-controls__inner">'
            . '<div class="shop-hero-controls__nav">'
            . '<button type="button" class="shop-btn shop-btn--icon shop-btn--secondary" data-hero-prev '
            . 'aria-label="Previous slide" title="Previous slide"><i class="bi bi-chevron-left"></i></button>'
            . '<button type="button" class="shop-btn shop-btn--icon shop-btn--secondary" data-hero-next '
            . 'aria-label="Next slide" title="Next slide"><i class="bi bi-chevron-right"></i></button>'
            . '<button type="button" class="shop-btn shop-btn--icon shop-btn--secondary shop-hero-pause" '
            . 'data-hero-pause aria-pressed="false" aria-label="Pause slideshow" title="Pause slideshow">'
            . '<i class="bi bi-pause-fill"></i></button></div>'
            . '<div class="shop-hero-dots" role="group">' . $dotsHtml . '</div></div></div></section>';
    }

    /** @param array<string, mixed> $d */
    private function renderCleanCommerceFallback(array $d): string
    {
        $video = $this->str($d, 'video_url') !== ''
            ? '<div class="shop-hero-video-wrap" aria-hidden="true"><video class="shop-hero-video" autoplay muted '
                . 'playsinline loop data-hero-video><source src="'
                . $this->esc($this->str($d, 'video_url')) . '"></video></div>'
            : '';
        $cd = $this->str($d, 'countdown_until') !== ''
            ? '<div class="shop-hero-countdown" data-countdown-until="'
                . $this->esc($this->str($d, 'countdown_until')) . '">'
                . '<span class="shop-hero-countdown__timer tabular-nums" data-countdown-display>--:--:--</span></div>'
            : '';
        $actions = $this->renderActionsHtml(
            $d,
            self::BTN_PRIMARY_LG,
            'shop-btn shop-btn--secondary shop-btn--lg'
        );

        return '<section class="ammonly-hero shop-hero-clean" id="ammonlyHero" data-hero-variant="clean_commerce">'
            . $video . '<div class="hero-container"><div class="hero-content">'
            . $this->renderBadgeHtml($d) . $cd
            . '<h1 class="hero-title">' . $this->esc($this->str($d, 'title_lead'))
            . ' <span class="shop-hero-accent">' . $this->esc($this->str($d, 'title_accent')) . '</span></h1>'
            . '<p class="hero-subtitle">' . $this->esc($this->str($d, 'subtitle')) . '</p>'
            . $actions . $this->renderMetricsHtml($d['metrics'] ?? []) . self::DIV_CLOSE
            . $this->renderShowcaseFallback($d) . self::DIV_CLOSE . self::SECTION_CLOSE;
    }

    /** @param array<string, mixed> $d */
    private function renderShowcaseFallback(array $d): string
    {
        $prodName = $this->str($d, 'prod_name');
        $prodImg = $this->str($d, 'prod_img');
        $partnerHtml = $this->str($d, 'suppliers_summary') !== ''
            ? '<div class="showcase-partner-strip"><span>'
                . $this->esc($this->str($d, 'partner_title') . ': ' . $this->str($d, 'suppliers_summary'))
                . '</span></div>'
            : '';
        if ($prodName === '' && $prodImg === '') {
            return $partnerHtml;
        }
        $netVal = $this->str($d, 'net_str');
        $grossVal = $this->str($d, 'gross_str');
        $displayPrice = $grossVal !== '' ? $grossVal : $netVal;
        $displayTaxLbl = $this->str($d, 'gross_tax_label') !== ''
            ? $this->str($d, 'gross_tax_label')
            : $this->str($d, 'tax_label');
        $priceHtml = $displayPrice !== ''
            ? '<div class="showcase-footer"><div class="price-block"><span class="price-value tabular-nums" '
                . 'id="showcasePrice" data-net="' . $this->esc($netVal)
                . '" data-gross="' . $this->esc($grossVal) . '">'
                . $this->esc($displayPrice) . self::SPAN_CLOSE
                . '<span class="price-label" id="showcaseTaxLabel">' . $this->esc($displayTaxLbl)
                . '</span></div></div>'
            : '';

        return '<div class="hero-visual-stage" id="heroStage"><article class="shop-hero-showcase-card">'
            . ($prodImg !== '' ? '<div class="showcase-image-wrapper"><img src="' . $this->esc($prodImg)
                . '" alt="' . $this->esc($prodName) . '" width="800" height="600" class="showcase-img"></div>' : '')
            . '<div class="showcase-body"><h3 class="showcase-title">' . $this->esc($prodName) . '</h3>'
            . $priceHtml . $partnerHtml . '</div></article></div>';
    }

    /** @param array<string, mixed> $d */
    private function renderEditorialFallback(array $d): string
    {
        $eyebrow = $this->str($d, 'badge_lead') !== '' ? $this->str($d, 'badge_lead') : 'Atelier Curated Edition';
        $tag = $this->str($d, 'badge_tag') !== '' ? ' — ' . $this->str($d, 'badge_tag') : '';
        $prov = $this->str($d, 'suppliers_summary') !== ''
            ? '<div class="shop-editorial-provenance"><span class="shop-editorial-rule"></span>'
                . self::SPAN_OPEN
                . $this->esc($this->str($d, 'partner_title') . ' · ' . $this->str($d, 'suppliers_summary'))
                . self::SPAN_CLOSE . self::DIV_CLOSE
            : '';
        $actions = $this->renderActionsHtml(
            $d,
            self::BTN_PRIMARY_LG,
            'shop-btn shop-btn--ghost shop-btn--lg'
        );

        return '<section class="ammonly-hero shop-hero-editorial" id="ammonlyHero" '
            . 'data-hero-variant="editorial_lookbook"><div class="container-xl"><div class="shop-editorial-hero-grid">'
            . '<div class="shop-editorial-hero-copy"><div class="shop-editorial-eyebrow">' . self::SPAN_OPEN
            . $this->esc($eyebrow . $tag) . '</span></div><h1 class="hero-title shop-editorial-headline">'
            . $this->esc($this->str($d, 'title_lead')) . ' <em class="shop-editorial-accent">'
            . $this->esc($this->str($d, 'title_accent')) . '</em></h1><p class="hero-subtitle shop-editorial-lead">'
            . $this->esc($this->str($d, 'subtitle')) . '</p>' . $actions . $prov . self::DIV_CLOSE
            . '<div class="shop-editorial-hero-portrait">' . self::ANCHOR_OPEN . $this->esc($this->str($d, 'prod_url'))
            . '" class="shop-editorial-frame"><div class="shop-editorial-img-box"><img src="'
            . $this->esc($this->str($d, 'prod_img')) . '" alt="' . $this->esc($this->str($d, 'prod_name'))
            . '" width="640" height="820" class="shop-editorial-img"></div><div class="shop-editorial-placard">'
            . '<strong class="shop-editorial-prod-title">' . $this->esc($this->str($d, 'prod_name'))
            . '</strong></div></a></div></div></div></section>';
    }

    /**
     * @param array<string, mixed> $d
     * @param list<Category>       $categories
     */
    private function renderBentoFallback(array $d, array $categories, string $shopBase): string
    {
        $pills = [];
        foreach (array_slice($categories, 0, 4) as $cat) {
            $href = rtrim($shopBase, '/') . '/category/' . rawurlencode($cat->slug);
            $pills[] = self::ANCHOR_OPEN . $this->esc($href) . '" class="shop-bento-cat-chip">'
                . self::SPAN_OPEN . $this->esc($cat->categoryName) . self::SPAN_ANCHOR_CLOSE;
        }
        $catRow = $pills !== [] ? '<div class="shop-bento-cat-row">' . implode('', $pills) . self::DIV_CLOSE : '';

        return '<section class="ammonly-hero shop-hero-bento" id="ammonlyHero" data-hero-variant="bento_mosaic">'
            . '<div class="container-xl"><div class="shop-bento-hero-grid">'
            . '<div class="shop-bento-tile shop-bento-tile--main"><h1 class="hero-title shop-bento-headline">'
            . $this->esc($this->str($d, 'title_lead')) . ' <span class="shop-hero-accent">'
            . $this->esc($this->str($d, 'title_accent')) . '</span></h1><p class="hero-subtitle shop-bento-subtitle">'
            . $this->esc($this->str($d, 'subtitle')) . '</p>'
            . $this->renderActionsHtml($d, 'shop-btn shop-btn--primary', 'shop-btn shop-btn--ghost')
            . $catRow . '</div><div class="shop-bento-tile shop-bento-tile--spotlight">'
            . '<h2 class="shop-bento-spotlight-title">' . $this->esc($this->str($d, 'prod_name'))
            . '</h2></div></div></div></section>';
    }

    /** @param array<string, mixed> $d */
    private function renderWcagFallback(array $d): string
    {
        $eyebrow = $this->str($d, 'badge_lead') !== ''
            ? $this->str($d, 'badge_lead')
            : 'Accessible B2B & B2C Storefront';
        $actions = $this->renderActionsHtml(
            $d,
            self::BTN_PRIMARY_LG,
            'shop-btn shop-btn--secondary shop-btn--lg'
        );

        return '<section class="ammonly-hero shop-hero-wcag" id="ammonlyHero" data-hero-variant="wcag_clean">'
            . '<div class="container-xl"><div class="shop-wcag-hero-frame"><p class="shop-wcag-hero-eyebrow">'
            . $this->esc($eyebrow) . '</p><h1 class="hero-title shop-wcag-hero-title">'
            . $this->esc($this->str($d, 'title_lead')) . ' ' . $this->esc($this->str($d, 'title_accent')) . '</h1>'
            . '<p class="shop-wcag-hero-lead">' . $this->esc($this->str($d, 'subtitle')) . '</p>' . $actions
            . '<a href="' . $this->esc($this->str($d, 'prod_url')) . '" class="shop-wcag-hero-card">'
            . '<h2 class="shop-wcag-hero-card-title">' . $this->esc($this->str($d, 'prod_name'))
            . '</h2></a></div></div></section>';
    }

    /** @param array<string, mixed> $d */
    private function renderBadgeHtml(array $d): string
    {
        $lead = $this->str($d, 'badge_lead');
        $tag = $this->str($d, 'badge_tag');
        if ($lead === '' && $tag === '') {
            return '';
        }

        return '<div class="hero-badge"><span class="status-dot"></span><span class="badge-text">'
            . $this->esc($lead) . self::SPAN_CLOSE
            . ($tag !== '' ? '<span class="badge-tag">' . $this->esc($tag) . self::SPAN_CLOSE : '') . self::DIV_CLOSE;
    }

    /** @param array<string, mixed> $d */
    private function renderActionsHtml(array $d, string $primaryCls, string $secondaryCls): string
    {
        $out = '<div class="hero-actions">';
        if ($this->str($d, 'primary_label') !== '') {
            $out .= self::ANCHOR_OPEN . $this->esc($this->str($d, 'primary_url')) . '" class="' . $primaryCls . '">'
                . self::SPAN_OPEN . $this->esc($this->str($d, 'primary_label')) . self::SPAN_ANCHOR_CLOSE;
        }
        if ($this->str($d, 'secondary_label') !== '') {
            $out .= self::ANCHOR_OPEN . $this->esc($this->str($d, 'secondary_url')) . '" class="' . $secondaryCls
                . '">' . self::SPAN_OPEN . $this->esc($this->str($d, 'secondary_label')) . self::SPAN_ANCHOR_CLOSE;
        }

        return $out . self::DIV_CLOSE;
    }

    private function renderMetricsHtml(mixed $metrics): string
    {
        if (!is_array($metrics) || $metrics === []) {
            return '';
        }
        $parts = [];
        foreach ($metrics as $m) {
            if (!is_array($m)) {
                continue;
            }
            $val = trim((string) ($m['value'] ?? ''));
            $lbl = trim((string) ($m['label'] ?? ''));
            if ($val !== '' && $lbl !== '') {
                $parts[] = '<div class="metric-item"><strong class="tabular-nums">' . $this->esc($val)
                    . '</strong><span>' . $this->esc($lbl) . '</span></div>';
            }
        }

        return $parts !== []
            ? '<div class="hero-metrics">' . implode('<div class="metric-divider"></div>', $parts) . self::DIV_CLOSE
            : '';
    }

    /** @param array<string, mixed> $data */
    private function str(array $data, string $key): string
    {
        return isset($data[$key]) && is_scalar($data[$key]) ? trim((string) $data[$key]) : '';
    }

    private function esc(string $value): string
    {
        return CmsBlockSupport::esc($value);
    }
}
