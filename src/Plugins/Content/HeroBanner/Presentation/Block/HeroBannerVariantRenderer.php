<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Content\HeroBanner\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Commerce\Catalog\Domain\Model\Category;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use Exception;
use Twig\Environment as TwigEnvironment;
use Twig\Loader\FilesystemLoader;

/**
 * Renders Storefront Hero stages (`clean_commerce`, `editorial_lookbook`, `bento_mosaic`, `wcag_clean`)
 * and accessible multi-slide carousels via theme Twig templates (`cms/plugins/hero/*.twig`) or
 * the plugin's bundled Twig views (`Resources/views/*.twig`).
 */
final readonly class HeroBannerVariantRenderer
{
    public function __construct(
        private ?TwigEnvironment $twig = null,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $slides
     * @param array<string, mixed>       $sliderOptions
     * @param list<Category>             $categories
     */
    public function renderStage(
        string $variant,
        array $slides,
        array $sliderOptions = [],
        array $categories = [],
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

        $context = [
            'variant'      => $canonical,
            'variant_attr' => $variantAttr,
            'slides'       => $slides,
            'categories'   => $categories,
            'autoplay_ms'  => $autoplayMs,
            'slider_id'    => $sliderId,
            'shop_base'    => $shopBase,
        ];

        $pluginSlug = 'hero_banner';

        return $this->renderThemeOrLocal(
            [
                "plugins/{$pluginSlug}/{$canonical}.twig",
                "plugins/{$pluginSlug}/default.twig",
                'cms/plugins/hero/slider.twig',
                "@Plugin_{$pluginSlug}/default.twig",
            ],
            'default.twig',
            $context,
        );
    }

    /** @param array<string, mixed> $data */
    public function renderCleanCommerce(array $data): string
    {
        return $this->renderThemeOrLocal(
            ['cms/plugins/hero/clean_commerce.twig', '@Plugin_hero_banner/clean_commerce.twig'],
            'clean_commerce.twig',
            [
                'slide'        => $data,
                'slide_index'  => 0,
                'is_in_slider' => false,
                'hero_id'      => 'ammonlyHero',
                'variant_attr' => 'clean_commerce',
            ],
        );
    }

    /** @param array<string, mixed> $data */
    public function renderEditorialLookbook(array $data): string
    {
        return $this->renderThemeOrLocal(
            ['cms/plugins/hero/editorial_lookbook.twig', '@Plugin_hero_banner/editorial_lookbook.twig'],
            'editorial_lookbook.twig',
            [
                'slide'        => $data,
                'slide_index'  => 0,
                'is_in_slider' => false,
                'hero_id'      => 'ammonlyHero',
            ],
        );
    }

    /**
     * @param array<string, mixed> $data
     * @param list<Category>       $categories
     */
    public function renderBentoMosaic(array $data, array $categories = [], string $shopBase = '/cms'): string
    {
        return $this->renderThemeOrLocal(
            ['cms/plugins/hero/bento_mosaic.twig', '@Plugin_hero_banner/bento_mosaic.twig'],
            'bento_mosaic.twig',
            [
                'slide'        => $data,
                'slide_index'  => 0,
                'is_in_slider' => false,
                'hero_id'      => 'ammonlyHero',
                'categories'   => $this->normalizeCategories($categories, $shopBase),
                'shop_base'    => $shopBase,
            ],
        );
    }

    /** @param array<string, mixed> $data */
    public function renderWcagClean(array $data): string
    {
        return $this->renderThemeOrLocal(
            ['cms/plugins/hero/wcag_clean.twig', '@Plugin_hero_banner/wcag_clean.twig'],
            'wcag_clean.twig',
            [
                'slide'        => $data,
                'slide_index'  => 0,
                'is_in_slider' => false,
                'hero_id'      => 'ammonlyHero',
            ],
        );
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
     * @param list<Category> $categories
     * @return list<array{categoryName: string, slug: string, href: string}>
     */
    private function normalizeCategories(array $categories, string $shopBase): array
    {
        $out = [];
        foreach (array_slice($categories, 0, 4) as $cat) {
            $out[] = [
                'categoryName' => $cat->categoryName,
                'slug'         => $cat->slug,
                'href'         => rtrim($shopBase, '/') . '/category/' . rawurlencode($cat->slug),
            ];
        }

        return $out;
    }

    /**
     * @param list<string>         $themeCandidates
     * @param array<string, mixed> $context
     */
    private function renderThemeOrLocal(array $themeCandidates, string $localFile, array $context): string
    {
        foreach ($themeCandidates as $candidate) {
            $rendered = CmsBlockSupport::renderTwig($this->twig, $candidate, $context);
            if ($rendered !== null) {
                return $rendered;
            }
        }
        if (isset($context['categories']) && is_array($context['categories'])) {
            $rawCats = $context['categories'];
            if (isset($rawCats[0]) && $rawCats[0] instanceof Category) {
                /** @var list<Category> $rawCats */
                $context['categories'] = $this->normalizeCategories(
                    $rawCats,
                    (string) ($context['shop_base'] ?? '/cms'),
                );
            }
        }

        $viewsDir = dirname(__DIR__, 2) . '/Resources/views';
        $rendered = '';
        if (is_dir($viewsDir) && is_file($viewsDir . '/' . $localFile)) {
            try {
                $env = new TwigEnvironment(new FilesystemLoader($viewsDir), ['autoescape' => 'html']);
                $rendered = trim($env->render($localFile, $context));
            } catch (Exception $e) {
                error_log("[HeroBannerVariantRenderer] Local view {$localFile} failed: " . $e->getMessage());
            }
        }

        return $rendered;
    }
}
