<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Content\PromoBanner\Presentation\Block\PromoBannerWidgetBlock;

return [
    'key'              => 'promo_banner',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Content',
    'plugin_type'      => 'banner',
    'editor_archetype' => 'structured_params',
    'label'            => 'Promotional Banner & Tiles',
    'summary'          => 'Promotional banner or 2-3 tile grid with split media, countdown badge, and CTA button.',
    'icon'             => 'bi bi-megaphone',
    'block_class'      => PromoBannerWidgetBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Cms\\Start\\Banners\\Presentation\\Block\\PromoBannerWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\PromoBannerWidgetBlock',
    ],
    'variants'         => PromoBannerWidgetBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'parameters'       => [
        'heading'     => ['uitype' => 1001, 'label' => 'Banner Heading', 'default' => '', 'max_length' => 160],
        'description' => ['uitype' => 1002, 'label' => 'Banner Copy', 'default' => '', 'max_length' => 600],
        'badge'       => ['uitype' => 1001, 'label' => 'Badge Text', 'default' => '', 'max_length' => 60],
        'cta_label'   => ['uitype' => 1001, 'label' => 'CTA Button Label', 'default' => '', 'max_length' => 80],
        'cta_url'     => ['uitype' => 1009, 'label' => 'CTA Button URL', 'default' => ''],
        'image_url'   => ['uitype' => 1009, 'label' => 'Local Artwork Path', 'default' => ''],
        'countdown_until' => [
            'uitype' => 1001, 'label' => 'Countdown UTC Deadline', 'default' => '', 'max_length' => 40,
        ],
    ],
];
