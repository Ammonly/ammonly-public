<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Shell\TaskQueue\Presentation\Block\TaskQueuePluginBlock;

return [
    'key'              => 'task_queue_button',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace'],
    'group'            => 'Shell',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Background Task Queue Button',
    'summary'          => 'Built-in workspace background task queue button and live progress drawer.',
    'icon'             => 'bi bi-layers',
    'block_class'      => TaskQueuePluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Panel\\Automation\\Queue\\Presentation\\Block\\TaskQueuePluginBlock',
        'App\\Modules\\Automation\\Queue\\Presentation\\Block\\TaskQueuePluginBlock',
    ],
    'variants'         => ['default', 'compact'],
    'default_chrome'   => 'raw',
    'source_url'       => '/automation/queue',
    'source_label'     => 'Manage Task Queue',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'label' => ['uitype' => 1001, 'label' => 'Button Label Override', 'default' => '', 'max_length' => 64],
    ],
];
