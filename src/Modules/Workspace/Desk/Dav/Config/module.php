<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 1053,
    'name' => 'dav',
    'label' => 'DAV Synchronization',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleSubTable('dav_devices'),
    'table_alias' => 'dav',
    'route_url' => '/dav/setup',
    'api_endpoint' => '/api/v1/dav/devices',
    'icon_class' => 'bi bi-phone',
    'description' => 'CardDAV and CalDAV mobile device synchronization module',
    'tier' => 'workspace',
    'pack' => 'Desk',
    'allowed_profiles' => ['workspace'],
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
            'name' => 'dav_pull_sync',
            'label' => 'DAV Inbound Pull Sync Worker',
            'command_class' => 'App\\Modules\\Workspace\\Desk\\Dav\\Application\\Task\\PullDavSyncTask',
            'expression' => '*/2 * * * *',
            'timeout_seconds' => 300,
        ],
    ],
];
