<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Commerce\SearchBox\Presentation\Block\SearchBoxPluginBlock;

return [
    'key'              => 'search_box',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Commerce',
    'plugin_type'      => 'commerce',
    'editor_archetype' => 'system_shell',
    'label'            => 'Storefront Catalog Search Box',
    'summary'          => 'Built-in storefront catalog search input.',
    'icon'             => 'bi bi-search',
    'block_class'      => SearchBoxPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\SearchBoxPluginBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\SearchBoxPluginBlock',
    ],
    'variants'         => SearchBoxPluginBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'placeholder' => [
            'uitype' => 1001, 'label' => 'Input Placeholder', 'default' => 'Search products, SKU, articles...',
            'max_length' => 120,
        ],
        'action_url' => [
            'uitype' => 1009, 'label' => 'Search Action Path', 'default' => '/cms/search',
        ],
    ],
];
