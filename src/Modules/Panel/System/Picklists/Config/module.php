<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'system_picklists',
    'is_configuration' => true,
    'label' => 'Picklists',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('picklist_records'),
    'table_alias' => 'pk',
    'route_url' => '/system/picklists',
    'api_endpoint' => '/api/v1/engine/system_picklists/list',
    'icon_class' => 'bi bi-bookmark-star',
    'description' => 'System dictionary picklists and picklist values catalog',
    'id' => 19,
    'tier' => 'panel',
    'pack' => 'System',
    'is_panel_managed' => true,
    'default_view' => 'tree',
    'has_list' => true,
    'has_grid' => false,
    'has_tree' => true,
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-gear',
        'label' => 'Picklists',
        'icon' => 'bi bi-bookmark-star',
        'sort_order' => 50,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system_picklists module',
        'create' => 'Create system_picklists record',
        'edit' => 'Edit system_picklists record',
        'delete' => 'Delete system_picklists record',
    ],
    'settings' => [],
    'cron' => [],
];
