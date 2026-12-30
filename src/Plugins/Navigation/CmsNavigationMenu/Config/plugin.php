<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Navigation\CmsNavigationMenu\Presentation\Block\NavigationMenuPluginBlock;

return [
    'key'              => 'cms_navigation_menu',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Navigation',
    'plugin_type'      => 'navigation',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'CMS Page Navigation Links',
    'summary'          =>
        'Renders CMS navigation links in horizontal navbar, sidebar pills, footer links, or quick pills.',
    'icon'             => 'bi bi-compass',
    'block_class'      => NavigationMenuPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\NavigationMenuPluginBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\NavigationMenuPluginBlock',
    ],
    'variants'         => ['sidebar_pills', 'navbar_horizontal', 'footer_links', 'quick_pills'],
    'default_chrome'   => 'raw',
    'source_url'       => '/cms-pages',
    'source_label'     => 'Manage Pages',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'parameters'       => [
        'menu_location' => ['uitype' => 1001, 'label' => 'Menu Location', 'default' => '', 'max_length' => 64],
    ],
];
