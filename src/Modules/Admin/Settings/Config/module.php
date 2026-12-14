<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'settings_parameters',
    'is_configuration' => true,
    'label' => 'Parameters',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('settings_records'),
    'table_alias' => 's',
    'route_url' => '/settings/parameters',
    'api_endpoint' => '/api/v1/engine/settings_parameters/list',
    'icon_class' => 'bi bi-sliders2',
    'description' => 'Global system parameter settings catalog',
    'id' => 8,
    'tier' => 'panel',
    'has_list' => true,
    'has_grid' => false,
    'has_tree' => true,
    'default_view' => 'tree',
    'allowed_profiles' => ['panel'],
    'fields' => [
        'id' => [
            'label' => 'ID',
            'uitype' => 2001,
            'is_system' => true,
            'is_readonly' => true,
            'sort_order' => 10,
        ],
        'category' => [
            'label' => 'Category',
            'uitype' => 6001,
            'is_mandatory' => true,
            'is_system' => true,
            'is_readonly' => true,
            'picklist_id' => 6,
            'sort_order' => 20,
        ],
        'setting_key' => [
            'label' => 'Key',
            'uitype' => 1001,
            'is_mandatory' => true,
            'is_unique' => true,
            'is_system' => true,
            'is_readonly' => true,
            'sort_order' => 30,
        ],
        'setting_value' => [
            'label' => 'Value',
            'uitype' => 1002,
            'is_sortable' => false,
            'is_filterable' => false,
            'sort_order' => 40,
            'validation_rules' => [
                'secret_key_field' => 'setting_key',
            ],
        ],
        'description' => [
            'label' => 'Description',
            'uitype' => 1002,
            'is_sortable' => false,
            'is_filterable' => false,
            'sort_order' => 50,
        ],
        'used_by' => [
            'label' => 'Used By',
            'uitype' => 1001,
            'is_sortable' => false,
            'is_filterable' => false,
            'is_system' => true,
            'is_readonly' => true,
            'sort_order' => 55,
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
    'filters' => [
        [
            'name' => 'all',
            'label' => 'All',
            'icon_class' => 'bi bi-sliders',
            'visible_fields' => ['setting_key', 'category', 'setting_value', 'description', 'special_access'],
            'default_sort' => 'setting_key',
            'default_order' => 'ASC',
            'per_page' => 15,
            'is_default' => true,
            'scope' => 'public',
        ],
    ],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-sliders',
        'sort_order' => 10,
        'label' => 'Parameters',
        'icon' => 'bi bi-sliders2',
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system settings parameters',
        'edit' => 'Edit system settings parameters',
    ],
    'settings' => [],
    'cron' => [],
];
