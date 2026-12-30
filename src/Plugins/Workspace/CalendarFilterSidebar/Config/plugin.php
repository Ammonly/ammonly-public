<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Workspace\CalendarFilterSidebar\Presentation\Block\CalendarFilterSidebarPluginBlock;

return [
    'key'              => 'calendar_filter_sidebar',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['workspace'],
    'group'            => 'Workspace',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Calendar Filter Sidebar',
    'summary'          => 'Workspace Calendar Filter panel (sidebar-right / workspace-left) with 1000+ user scopes.',
    'icon'             => 'bi bi-sliders',
    'block_class'      => CalendarFilterSidebarPluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Workspace\\Desk\\Calendar\\Presentation\\Block\\CalendarFilterSidebarPluginBlock',
        'App\\Modules\\Calendar\\Presentation\\Block\\CalendarFilterSidebarPluginBlock',
    ],
    'variants'         => ['default', 'compact', 'wcag'],
    'default_chrome'   => 'raw',
    'source_url'       => '/calendar',
    'source_label'     => 'Open Calendar',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [],
];
