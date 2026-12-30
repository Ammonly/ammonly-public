<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Navigation\NavigationMenu\Presentation\Block\NavigationMenuBlock;

return [
    'key'              => 'navigation_menu',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace', 'cms'],
    'group'            => 'Navigation',
    'plugin_type'      => 'navigation',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Primary Navigation Menu',
    'summary'          => 'Renders navigation items managed in the Menu module for the active tier.',
    'icon'             => 'bi bi-menu-button-wide',
    'block_class'      => NavigationMenuBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Panel\\System\\Menu\\Presentation\\Block\\NavigationMenuBlock',
        'App\\Modules\\Menu\\Presentation\\Block\\NavigationMenuBlock',
    ],
    'variants'         => ['default', 'vertical_sidebar', 'horizontal_navbar', 'footer_links'],
    'default_chrome'   => 'raw',
    'source_url'       => '/system/menu',
    'source_label'     => 'Open Menu Manager',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => ['menu']],
    'parameters'       => [
        'menu_location' => ['uitype' => 1001, 'label' => 'Menu Location', 'default' => '', 'max_length' => 64],
    ],
];
