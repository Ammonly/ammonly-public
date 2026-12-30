<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Shell\NotificationsBell\Presentation\Block\NotificationsBellPluginBlock;

return [
    'key'              => 'notifications_bell',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace'],
    'group'            => 'Shell',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Notifications Bell',
    'summary'          => 'Built-in workspace notifications bell with live unread badge.',
    'icon'             => 'bi bi-bell',
    'block_class'      => NotificationsBellPluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Panel\\Start\\Notifications\\Presentation\\Block\\NotificationsBellPluginBlock',
        'App\\Modules\\Admin\\Notifications\\Presentation\\Block\\NotificationsBellPluginBlock',
    ],
    'variants'         => ['default', 'compact'],
    'default_chrome'   => 'raw',
    'source_url'       => '/system/notifications',
    'source_label'     => 'Manage Notifications',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'label' => ['uitype' => 1001, 'label' => 'Bell Label Override', 'default' => '', 'max_length' => 64],
    ],
];
