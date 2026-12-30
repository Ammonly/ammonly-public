<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Shell\SystemFooterStatus\Presentation\Block\SystemFooterStatusPluginBlock;

return [
    'key'              => 'system_footer_status',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace'],
    'group'            => 'Shell',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'System Footer Status & Telemetry',
    'summary'          => 'Built-in system footer version and runtime diagnostics strip.',
    'icon'             => 'bi bi-activity',
    'block_class'      => SystemFooterStatusPluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Panel\\Server\\About\\Presentation\\Block\\SystemFooterStatusPluginBlock',
        'App\\Modules\\About\\Presentation\\Block\\SystemFooterStatusPluginBlock',
    ],
    'variants'         => ['default', 'minimal', 'telemetry_full'],
    'default_chrome'   => 'raw',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [],
];
