<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Workspace\CalendarQuickAction\Presentation\Block\CalendarQuickActionPluginBlock;

return [
    'key'              => 'quick_calendar',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['workspace'],
    'group'            => 'Workspace',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Calendar Quick Action',
    'summary'          => 'Topbar shortcut button to the Calendar module when enabled in the active tier.',
    'icon'             => 'bi bi-calendar3',
    'block_class'      => CalendarQuickActionPluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Workspace\\Desk\\Calendar\\Presentation\\Block\\CalendarQuickActionPluginBlock',
        'App\\Modules\\Calendar\\Presentation\\Block\\CalendarQuickActionPluginBlock',
    ],
    'variants'         => ['default', 'labeled'],
    'default_chrome'   => 'raw',
    'source_url'       => '/calendar',
    'source_label'     => 'Open Calendar',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'label' => ['uitype' => 1001, 'label' => 'Button Label Override', 'default' => '', 'max_length' => 64],
    ],
];
