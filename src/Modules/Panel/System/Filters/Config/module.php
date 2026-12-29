<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'system_filters',
    'is_configuration' => true,
    'label' => 'Filters - List',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('filter_records'),
    'table_alias' => 'flt',
    'route_url' => '/system/filters',
    'api_endpoint' => '/api/v1/engine/system_filters/list',
    'icon_class' => 'bi bi-funnel',
    'description' => 'Module list view and column visibility filters',
    'id' => 11,
    'tier' => 'panel',
    'pack' => 'System',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-gear',
        'label' => 'Filters',
        'icon' => 'bi bi-funnel',
        'sort_order' => 60,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system_filters module',
        'create' => 'Create system_filters record',
        'edit' => 'Edit system_filters record',
        'delete' => 'Delete system_filters record',
    ],
    'settings' => [],
    'cron' => [],
];
