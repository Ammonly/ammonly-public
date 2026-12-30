<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Commerce\RecentlyViewed\Presentation\Block\RecentlyViewedWidgetBlock;

return [
    'key'              => 'recently_viewed',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Commerce',
    'plugin_type'      => 'commerce',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Recently Viewed Products Carousel',
    'summary'          => 'Horizontal scroll-snap carousel of recently viewed catalog products.',
    'icon'             => 'bi bi-clock-history',
    'block_class'      => RecentlyViewedWidgetBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\RecentlyViewedWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\RecentlyViewedWidgetBlock',
        'RecentlyViewedWidgetBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => RecentlyViewedWidgetBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'source_url'       => '/products',
    'source_label'     => 'Manage Products',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale', 'view_access'], 'tags' => []],
    'parameters'       => [
        'limit' => ['uitype' => 2001, 'label' => 'Max Products', 'default' => 8, 'min' => 1, 'max' => 16],
    ],
];
