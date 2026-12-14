<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'system_tags',
    'is_configuration' => true,
    'label' => 'Tags',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('tag_records'),
    'table_alias' => 'tg',
    'route_url' => '/system/tags',
    'api_endpoint' => '/api/v1/engine/system_tags/list',
    'icon_class' => 'bi bi-tags',
    'description' => 'System tags and user-created tags catalog with block and creator governance',
    'id' => 25,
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
            'is_global_search' => true,
            'placeholder' => 'e.g. companies_tags',
            'sort_order' => 30,
        ],
        'label' => [
            'label' => 'Label',
            'uitype' => 1001,
            'is_mandatory' => true,
            'is_global_search' => true,
            'placeholder' => 'e.g. Company Tags',
            'validation_rules' => ['is_link' => true],
            'sort_order' => 40,
        ],
        'description' => [
            'label' => 'Description',
            'uitype' => 1002,
            'is_sortable' => false,
            'sort_order' => 50,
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
            'label' => 'Access',
            'uitype' => 6010,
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
        'label' => 'Tags',
        'icon' => 'bi bi-tags',
        'sort_order' => 55,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system_tags module',
        'create' => 'Create system_tags record',
        'edit' => 'Edit system_tags record',
        'delete' => 'Delete system_tags record',
    ],
    'settings' => [],
    'cron' => [],
];
