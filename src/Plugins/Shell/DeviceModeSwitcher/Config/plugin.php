<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Shell\DeviceModeSwitcher\Presentation\Block\DeviceModeSwitcherPluginBlock;

return [
    'key'              => 'device_mode_switcher',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace'],
    'group'            => 'Shell',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Device Density & Mode Switcher',
    'summary'          => 'Built-in desktop/tablet/mobile display mode switcher.',
    'icon'             => 'bi bi-display',
    'block_class'      => DeviceModeSwitcherPluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Panel\\System\\ViewTemplates\\Presentation\\Block\\DeviceModeSwitcherPluginBlock',
        'App\\Modules\\Admin\\ViewTemplates\\Presentation\\Block\\DeviceModeSwitcherPluginBlock',
    ],
    'variants'         => ['auto', 'segmented_icons', 'segmented_labeled'],
    'default_chrome'   => 'raw',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'label' => ['uitype' => 1001, 'label' => 'Group Label Override', 'default' => '', 'max_length' => 64],
    ],
];
