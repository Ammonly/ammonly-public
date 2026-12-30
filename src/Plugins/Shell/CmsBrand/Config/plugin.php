<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Shell\CmsBrand\Presentation\Block\CmsBrandPluginBlock;

return [
    'key'              => 'storefront_brand',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Shell',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Storefront Brand Logo',
    'summary'          => 'Storefront brand logo and home link sourced from Shop Settings.',
    'icon'             => 'bi bi-shop',
    'block_class'      => CmsBrandPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\CmsBrandPluginBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\CmsBrandPluginBlock',
    ],
    'variants'         => ['default', 'compact', 'wcag'],
    'default_chrome'   => 'raw',
    'source_url'       => '/settings/parameters',
    'source_label'     => 'Edit Storefront Brand',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['theme'], 'tags' => []],
    'parameters'       => [],
];
