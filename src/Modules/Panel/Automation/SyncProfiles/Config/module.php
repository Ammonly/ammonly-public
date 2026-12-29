<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'sync_profiles',
    'is_configuration' => true,
    'label' => 'Sync Profiles',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('sync_profiles'),
    'table_alias' => 'sync',
    'route_url' => '/sync/profiles',
    'api_endpoint' => '/api/v1/engine/sync_profiles/list',
    'icon_class' => 'bi bi-sliders',
    'description' => 'Manage REST API synchronization profiles and mapping between CRM and Helpdesk',
    'tier' => 'panel',
    'pack' => 'Automation',
    'allowed_profiles' => ['panel'],
    'menu' => ['hidden' => true],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access sync profiles',
        'create' => 'Create sync profile',
        'edit' => 'Edit sync profile',
        'delete' => 'Delete sync profile',
    ],
    'settings' => [],
    'cron' => [],
];
