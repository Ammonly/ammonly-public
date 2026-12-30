<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Shell\SidebarCollapseToggle\Presentation\Block\SidebarCollapseTogglePluginBlock;

return [
    'key'              => 'sidebar_collapse_toggle',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace'],
    'group'            => 'Shell',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Sidebar Collapse Toggle',
    'summary'          => 'Built-in sidebar collapse and expand toggle button.',
    'icon'             => 'bi bi-layout-sidebar',
    'block_class'      => SidebarCollapseTogglePluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Panel\\System\\ViewTemplates\\Presentation\\Block\\SidebarCollapseTogglePluginBlock',
        'App\\Modules\\Admin\\ViewTemplates\\Presentation\\Block\\SidebarCollapseTogglePluginBlock',
    ],
    'variants'         => ['default', 'labeled'],
    'default_chrome'   => 'raw',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'label' => ['uitype' => 1001, 'label' => 'Button Label Override', 'default' => '', 'max_length' => 64],
    ],
];
