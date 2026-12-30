<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Workspace\MentionsQuickAction\Presentation\Block\MentionsQuickActionPluginBlock;

return [
    'key'              => 'quick_mentions',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['workspace'],
    'group'            => 'Workspace',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Mentions (@) Quick Action',
    'summary'          => 'Topbar shortcut button to the Mentions (@) inbox when Comments is enabled.',
    'icon'             => 'bi bi-at',
    'block_class'      => MentionsQuickActionPluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Workspace\\Start\\Comments\\Presentation\\Block\\MentionsQuickActionPluginBlock',
        'App\\Modules\\Comments\\Presentation\\Block\\MentionsQuickActionPluginBlock',
    ],
    'variants'         => ['default', 'labeled'],
    'default_chrome'   => 'raw',
    'source_url'       => '/mentions',
    'source_label'     => 'Open Mentions',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'label' => ['uitype' => 1001, 'label' => 'Button Label Override', 'default' => '', 'max_length' => 64],
    ],
];
