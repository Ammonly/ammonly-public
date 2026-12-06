<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dav\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'dav',
    'label' => 'DAV Synchronization',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('crm')->prefix() . 'mod_dav_devices',
    'table_alias' => 'dav',
    'route_url' => '/dav/setup',
    'api_endpoint' => '/api/v1/dav/devices',
    'icon_class' => 'bi bi-phone',
    'description' => 'CardDAV and CalDAV mobile device synchronization module',
    'tier' => 'crm',
    'allowed_profiles' => [
        'crm',
    ],
    'default_view' => 'list',
    'has_list' => 1,
    'has_grid' => 0,
    'assets' => ['disable_engine_create' => true],
    'menu' => null,
    'dependencies' => [
        'users',
        'calendar',
        'contacts',
    ],
    'permissions' => [
        'access' => 'Access DAV synchronization module',
        'manage' => 'Manage paired DAV devices',
    ],
    'settings' => [],
    'cron' => [
        [
            'name' => 'dav_queue_worker',
            'label' => 'DAV Push Queue Worker',
            'command_class' => 'App\\Modules\\Dav\\Application\\Task\\ProcessDavQueueTask',
            'expression' => '* * * * *',
            'timeout_seconds' => 300,
        ],
        [
            'name' => 'dav_pull_sync',
            'label' => 'DAV Inbound Pull Sync Worker',
            'command_class' => 'App\\Modules\\Dav\\Application\\Task\\PullDavSyncTask',
            'expression' => '*/2 * * * *',
            'timeout_seconds' => 300,
        ],
    ],
];
