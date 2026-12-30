<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Content\HeroBanner\Presentation\Block\HeroBannerWidgetBlock;

return [
    'key'              => 'hero_banner',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Content',
    'plugin_type'      => 'banner',
    'editor_archetype' => 'structured_params',
    'label'            => 'Hero Stage & Slider',
    'summary'          => 'Storefront hero stage & accessible slider with headline, CTA buttons, media, and metrics.',
    'icon'             => 'bi bi-stars',
    'block_class'      => HeroBannerWidgetBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Cms\\Start\\Banners\\Presentation\\Block\\HeroBannerWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\HeroBannerWidgetBlock',
        'HeroBannerWidgetBlock',
    ],
    'variants'         => HeroBannerWidgetBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale', 'view_access'], 'tags' => []],
    'parameters'       => [
        'title_lead' => [
            'uitype' => 1001, 'label' => 'Headline Lead', 'default' => '', 'max_length' => 160,
        ],
        'title_accent' => [
            'uitype' => 1001, 'label' => 'Headline Accent', 'default' => '', 'max_length' => 160,
        ],
        'subtitle' => [
            'uitype' => 1002, 'label' => 'Subtitle Copy', 'default' => '', 'max_length' => 500,
        ],
        'badge_lead' => [
            'uitype' => 1001, 'label' => 'Eyebrow Badge Lead', 'default' => '', 'max_length' => 120,
        ],
        'badge_tag' => [
            'uitype' => 1001, 'label' => 'Eyebrow Badge Tag', 'default' => '', 'max_length' => 60,
        ],
        'primary_cta_label' => [
            'uitype' => 1001, 'label' => 'Primary CTA Label', 'default' => '', 'max_length' => 80,
        ],
        'primary_cta_url' => [
            'uitype' => 1009, 'label' => 'Primary CTA URL', 'default' => '#categories',
        ],
        'secondary_cta_label' => [
            'uitype' => 1001, 'label' => 'Secondary CTA Label', 'default' => '', 'max_length' => 80,
        ],
        'secondary_cta_url' => [
            'uitype' => 1009, 'label' => 'Secondary CTA URL', 'default' => '',
        ],
        'showcase_sku' => [
            'uitype' => 1001, 'label' => 'Showcase Product SKU', 'default' => '', 'max_length' => 64,
        ],
        'showcase_image' => [
            'uitype' => 1009, 'label' => 'Showcase Image Path', 'default' => '',
        ],
        'autoplay_ms' => [
            'uitype' => 2001, 'label' => 'Slider Autoplay (ms)', 'default' => 6000, 'min' => 0, 'max' => 60000,
        ],
    ],
];
