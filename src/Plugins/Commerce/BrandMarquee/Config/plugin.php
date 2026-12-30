<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Commerce\BrandMarquee\Presentation\Block\BrandMarqueeWidgetBlock;

return [
    'key'              => 'brand_marquee',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Commerce',
    'plugin_type'      => 'commerce',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Authorized Brands & Suppliers Marquee',
    'summary'          => 'Authorized brands and suppliers logo strip or grid backed by Shop Suppliers.',
    'icon'             => 'bi bi-award',
    'block_class'      => BrandMarqueeWidgetBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\BrandMarqueeWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\BrandMarqueeWidgetBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => BrandMarqueeWidgetBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'source_url'       => '/suppliers',
    'source_label'     => 'Manage Suppliers',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'parameters'       => [
        'limit' => ['uitype' => 2001, 'label' => 'Max Brands', 'default' => 12, 'min' => 1, 'max' => 24],
    ],
];
