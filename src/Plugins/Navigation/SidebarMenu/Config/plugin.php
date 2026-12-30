<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Navigation\SidebarMenu\Presentation\Block\SidebarMenuBlock;

return [
    'key'              => 'sidebar_menu',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace'],
    'group'            => 'Navigation',
    'plugin_type'      => 'navigation',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Sidebar Accordion Menu',
    'summary'          => 'Vertical sidebar navigation delegating to NavigationMenuBlock.',
    'icon'             => 'bi bi-layout-sidebar',
    'block_class'      => SidebarMenuBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Panel\\System\\Menu\\Presentation\\Block\\SidebarMenuBlock',
        'App\\Modules\\Menu\\Presentation\\Block\\SidebarMenuBlock',
    ],
    'variants'         => ['default', 'vertical_sidebar'],
    'default_chrome'   => 'raw',
    'source_url'       => '/system/menu',
    'source_label'     => 'Open Menu Manager',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => ['menu']],
    'parameters'       => [],
];
