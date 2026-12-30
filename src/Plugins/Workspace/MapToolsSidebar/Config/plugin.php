<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Workspace\MapToolsSidebar\Presentation\Block\MapToolsSidebarPluginBlock;

return [
    'key'              => 'map_tools_sidebar',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['workspace'],
    'group'            => 'Workspace',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Map Tools & Routing Sidebar',
    'summary'          => 'Maps geocoding search, A-to-B routing, TSP trip optimizer & hierarchy sidebar.',
    'icon'             => 'bi bi-geo-alt',
    'block_class'      => MapToolsSidebarPluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Workspace\\Desk\\Maps\\Presentation\\Block\\MapToolsSidebarPluginBlock',
        'App\\Modules\\Map\\Presentation\\Block\\MapToolsSidebarPluginBlock',
    ],
    'variants'         => ['default', 'compact', 'wcag'],
    'default_chrome'   => 'raw',
    'source_url'       => '/maps',
    'source_label'     => 'Open Maps',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'external_nav_url' => ['uitype' => 1007, 'label' => 'External Navigation URL Template', 'default' => ''],
    ],
];
