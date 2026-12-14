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
    'is_panel_managed' => true,
    'default_view' => 'tree',
    'has_list' => true,
    'has_grid' => false,
    'has_tree' => true,
    'allowed_profiles' => ['panel'],
    'fields' => [
        'id' => [
            'label' => 'ID',
            'uitype' => 2001,
            'is_system' => true,
            'is_readonly' => true,
            'sort_order' => 10,
        ],
        'module_id' => [
            'label' => 'Module',
            'uitype' => 7003,
            'is_mandatory' => true,
            'relation' => [
                'module' => 'system_modules',
                'table' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('module_records'),
                'key' => 'id',
                'label' => 'label',
            ],
            'sort_order' => 20,
        ],
        'name' => [
            'label' => 'Machine Name',
            'uitype' => 1001,
            'is_mandatory' => true,
            'placeholder' => 'e.g. lead_status',
            'sort_order' => 30,
        ],
        'label' => [
            'label' => 'Label',
            'uitype' => 1001,
            'is_mandatory' => true,
            'placeholder' => 'e.g. Lead Status',
            'validation_rules' => ['is_link' => true],
            'sort_order' => 40,
        ],
        'description' => [
            'label' => 'Description',
            'uitype' => 1002,
            'is_sortable' => false,
            'sort_order' => 50,
        ],
        'is_active' => [
            'label' => 'Active',
            'uitype' => 5001,
            'default_value' => '1',
            'sort_order' => 60,
        ],
        'is_system' => [
            'label' => 'System',
            'uitype' => 5001,
            'is_system' => true,
            'is_readonly' => true,
            'default_value' => '0',
            'sort_order' => 70,
        ],
        'special_access' => [
            'label' => 'Special Access',
            'uitype' => 6001,
            'picklist_id' => 80,
            'default_value' => '1',
            'is_system' => true,
            'is_readonly' => true,
            'sort_order' => 960,
        ],
    ],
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
