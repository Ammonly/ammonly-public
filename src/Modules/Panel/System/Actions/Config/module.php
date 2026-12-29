<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'system_actions',
    'is_configuration' => true,
    'label' => 'Actions',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('action_records'),
    'table_alias' => 'act',
    'route_url' => '/system/actions',
    'api_endpoint' => '/api/v1/engine/system_actions/list',
    'icon_class' => 'bi bi-lightning-charge',
    'description' => 'System actions, toolbars, and DataGrid mass actions catalog',
    'id' => 52,
    'tier' => 'panel',
    'pack' => 'System',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-gear',
        'label' => 'Actions',
        'icon' => 'bi bi-lightning-charge',
        'sort_order' => 90,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system_actions module',
        'create' => 'Create system_actions record',
        'edit' => 'Edit system_actions record',
        'delete' => 'Delete system_actions record',
    ],
    'settings' => [],
    'cron' => [],
];
