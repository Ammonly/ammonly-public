<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Workspace\MapsQuickAction\Presentation\Block\MapsQuickActionPluginBlock;

return [
    'key'              => 'quick_maps',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['workspace'],
    'group'            => 'Workspace',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Maps Quick Action',
    'summary'          => 'Topbar shortcut button to the Maps module when enabled in the active tier.',
    'icon'             => 'bi bi-geo-alt',
    'block_class'      => MapsQuickActionPluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Workspace\\Desk\\Maps\\Presentation\\Block\\MapsQuickActionPluginBlock',
        'App\\Modules\\Map\\Presentation\\Block\\MapsQuickActionPluginBlock',
    ],
    'variants'         => ['default', 'labeled'],
    'default_chrome'   => 'raw',
    'source_url'       => '/maps',
    'source_label'     => 'Open Maps',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'label' => ['uitype' => 1001, 'label' => 'Button Label Override', 'default' => '', 'max_length' => 64],
    ],
];
