<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'system_sections',
    'is_configuration' => true,
    'label' => 'Sections',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('section_records'),
    'table_alias' => 'sec',
    'route_url' => '/system/sections',
    'api_endpoint' => '/api/v1/engine/system_sections/list',
    'icon_class' => 'bi bi-layout-split',
    'description' => 'Module field sections management',
    'id' => 37,
    'tier' => 'panel',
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
            'placeholder' => 'e.g. basic',
            'sort_order' => 30,
        ],
        'label' => [
            'label' => 'Label',
            'uitype' => 1001,
            'is_mandatory' => true,
            'placeholder' => 'e.g. Basic',
            'validation_rules' => ['is_link' => true],
            'sort_order' => 40,
        ],
        'icon_class' => [
            'label' => 'Icon Class',
            'uitype' => 6002,
            'is_sortable' => false,
            'default_value' => 'bi bi-info-circle',
            'placeholder' => 'e.g. bi bi-info-circle',
            'sort_order' => 50,
        ],
        'sort_order' => [
            'label' => 'Sort Order',
            'uitype' => 2001,
            'default_value' => '10',
            'placeholder' => '10',
            'sort_order' => 60,
        ],
        'is_default' => [
            'label' => 'Default Tab',
            'uitype' => 5001,
            'default_value' => '0',
            'sort_order' => 70,
        ],
        'is_active' => [
            'label' => 'Active',
            'uitype' => 5001,
            'default_value' => '1',
            'sort_order' => 80,
        ],
        'is_system' => [
            'label' => 'System',
            'uitype' => 5001,
            'is_system' => true,
            'is_readonly' => true,
            'default_value' => '0',
            'sort_order' => 90,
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
        'label' => 'Sections',
        'icon' => 'bi bi-layout-split',
        'sort_order' => 85,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system_sections module',
        'create' => 'Create system_sections record',
        'edit' => 'Edit system_sections record',
        'delete' => 'Delete system_sections record',
    ],
    'settings' => [],
    'cron' => [],
];
