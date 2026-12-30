<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Shell\GuestTemplateSwitcher\Presentation\Block\GuestTemplateSwitcherPluginBlock;

return [
    'key'              => 'template_switcher',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace', 'cms'],
    'group'            => 'Shell',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Shell Template Switcher',
    'summary'          => 'Built-in shell template switcher for guest and workspace themes.',
    'icon'             => 'bi bi-palette2',
    'block_class'      => GuestTemplateSwitcherPluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Panel\\System\\ViewTemplates\\Presentation\\Block\\GuestTemplateSwitcherPluginBlock',
        'App\\Modules\\Admin\\ViewTemplates\\Presentation\\Block\\GuestTemplateSwitcherPluginBlock',
    ],
    'variants'         => ['auto', 'pill', 'form'],
    'default_chrome'   => 'raw',
    'source_url'       => '/system/view-templates',
    'source_label'     => 'Manage Templates',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['theme'], 'tags' => []],
    'parameters'       => [
        'label' => ['uitype' => 1001, 'label' => 'Switcher Label Override', 'default' => '', 'max_length' => 64],
    ],
];
