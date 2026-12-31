<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 1062,
    'name' => 'sync_monitor',
    'is_panel_managed' => true,
    'is_configuration' => true,
    'label' => 'Sync Logs',
    'type' => 'log',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('sync_monitor'),
    'table_alias' => 'mon',
    'route_url' => '/logs/sync',
    'api_endpoint' => '/api/v1/engine/sync_monitor/list',
    'icon_class' => 'bi bi-arrow-repeat',
    'description' => 'Synchronization operations and REST API audit log registry',
    'tier_id' => 1,
    'tier' => 'panel',
    'pack' => 'Logs',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'group_audit_logs',
        'parent_label' => 'Audit & Logs',
        'parent_icon' => 'bi bi-shield-check',
        'sort_order' => 15,
        'label' => 'Sync Logs',
        'icon' => 'bi bi-arrow-repeat',
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access sync monitor',
        'retry' => 'Retry sync requests',
    ],
    'settings' => [],
    'cron' => [],
];
