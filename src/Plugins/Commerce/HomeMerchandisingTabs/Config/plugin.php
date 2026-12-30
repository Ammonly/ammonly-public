<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Commerce\HomeMerchandisingTabs\Presentation\Block\HomeMerchandisingTabsWidgetBlock;

return [
    'key'              => 'home_merchandising_tabs',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Commerce',
    'plugin_type'      => 'commerce',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Homepage Merchandising Tabs',
    'summary'          => 'Tabbed Featured, New Arrivals, Bestsellers, and Promotions storefront section.',
    'icon'             => 'bi bi-collection',
    'block_class'      => HomeMerchandisingTabsWidgetBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\HomeMerchandisingTabsWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\HomeMerchandisingTabsWidgetBlock',
        'HomeMerchandisingTabsWidgetBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => HomeMerchandisingTabsWidgetBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'source_url'       => '/products',
    'source_label'     => 'Manage Products',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale', 'view_access'], 'tags' => []],
    'parameters'       => [
        'limit' => ['uitype' => 2001, 'label' => 'Products Per Tab', 'default' => 8, 'min' => 1, 'max' => 16],
    ],
];
