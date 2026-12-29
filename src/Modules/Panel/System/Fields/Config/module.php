<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'system_fields',
    'is_configuration' => true,
    'label' => 'Fields',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('field_records'),
    'table_alias' => 'f',
    'route_url' => '/system/fields',
    'api_endpoint' => '/api/v1/engine/system_fields/list',
    'icon_class' => 'bi bi-list-columns',
    'description' => 'System module field definitions catalog',
    'id' => 10,
    'tier' => 'panel',
    'pack' => 'System',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-gear',
        'label' => 'Fields',
        'icon' => 'bi bi-list-columns',
        'sort_order' => 35,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system_fields module',
        'create' => 'Create system_fields record',
        'edit' => 'Edit system_fields record',
        'delete' => 'Delete system_fields record',
    ],
    'settings' => [],
    'cron' => [],
];
