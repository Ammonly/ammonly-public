<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Commerce\FeaturedProducts\Presentation\Block\FeaturedProductsWidgetBlock;

return [
    'key'              => 'featured_products',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Commerce',
    'plugin_type'      => 'commerce',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Featured Storefront Products',
    'summary'          => 'Displays featured storefront products in grid, carousel, or compact layout.',
    'icon'             => 'bi bi-bag-star',
    'block_class'      => FeaturedProductsWidgetBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\FeaturedProductsWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\FeaturedProductsWidgetBlock',
        'FeaturedProductsWidgetBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => FeaturedProductsWidgetBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'inherited',
    'source_url'       => '/products',
    'source_label'     => 'Manage Products',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale', 'view_access'], 'tags' => []],
    'parameters'       => [
        'limit'   => ['uitype' => 2001, 'label' => 'Max Products', 'default' => 4, 'min' => 1, 'max' => 24],
        'columns' => ['uitype' => 2001, 'label' => 'Columns (1-4)', 'default' => 4, 'min' => 1, 'max' => 4],
    ],
];
