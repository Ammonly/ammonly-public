<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Shell\GlobalSearch\Presentation\Block\GlobalSearchPluginBlock;

return [
    'key'              => 'global_search',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace', 'cms'],
    'group'            => 'Shell',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Global Search Bar',
    'summary'          => 'Built-in global search bar with live autocomplete.',
    'icon'             => 'bi bi-search',
    'block_class'      => GlobalSearchPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Search\\Presentation\\Block\\GlobalSearchPluginBlock',
    ],
    'variants'         => ['default', 'compact', 'storefront'],
    'default_chrome'   => 'raw',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'placeholder' => ['uitype' => 1001, 'label' => 'Search Placeholder', 'default' => '', 'max_length' => 80],
    ],
];
