<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'system_widgets',
    'label' => 'Widgets - Grid',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::Panel->coreTable('widget_records'),
    'table_alias' => 'wdg',
    'route_url' => '/system/widgets',
    'api_endpoint' => '/htmx/engine/system_widgets/list',
    'icon_class' => 'bi bi-grid-3x3-gap',
    'description' => 'Universal UI widgets and components catalog',
    'id' => 29,
    'tier' => 'panel',
    'allowed_profiles' => ['panel', 'helpdesk', 'crm', 'shop'],
    'fields' => [
        'id' => [
            'label' => 'ID',
            'uitype' => 2001,
            'is_system' => true,
            'is_readonly' => true,
            'sort_order' => 10,
        ],
        'name' => [
            'label' => 'Code Name',
            'uitype' => 1001,
            'is_mandatory' => true,
            'is_unique' => true,
            'placeholder' => 'e.g. custom_sales_kpi',
            'sort_order' => 20,
        ],
        'label' => [
            'label' => 'Label',
            'uitype' => 1001,
            'is_mandatory' => true,
            'sort_order' => 30,
        ],
        'category' => [
            'label' => 'Category',
            'uitype' => 6001,
            'is_mandatory' => true,
            'picklist_id' => 181,
            'default_value' => 'table',
            'sort_order' => 40,
        ],
        'handler_class' => [
            'label' => 'Renderer Class',
            'uitype' => 1001,
            'sort_order' => 50,
        ],
        'default_w' => [
            'label' => 'Default Width (1-12)',
            'uitype' => 2001,
            'is_mandatory' => true,
            'validation_rules' => ['min' => 1, 'max' => 12, 'step' => 1],
            'default_value' => '12',
            'sort_order' => 60,
        ],
        'default_h' => [
            'label' => 'Default Height',
            'uitype' => 2001,
            'is_mandatory' => true,
            'validation_rules' => ['min' => 1, 'max' => 24, 'step' => 1],
            'default_value' => '8',
            'sort_order' => 70,
        ],
        'is_resizable' => [
            'label' => 'Resizable',
            'uitype' => 5001,
            'default_value' => '1',
            'sort_order' => 80,
        ],
        'is_movable' => [
            'label' => 'Movable',
            'uitype' => 5001,
            'default_value' => '1',
            'sort_order' => 90,
        ],
        'is_active' => [
            'label' => 'Active',
            'uitype' => 5001,
            'default_value' => '1',
            'sort_order' => 100,
        ],
        'is_system' => [
            'label' => 'System',
            'uitype' => 5001,
            'is_system' => true,
            'is_readonly' => true,
            'default_value' => '0',
            'sort_order' => 110,
        ],
        'description' => [
            'label' => 'Description',
            'uitype' => 1002,
            'is_sortable' => false,
            'is_filterable' => false,
            'sort_order' => 120,
        ],
        'special_access' => [
            'label' => 'Access',
            'uitype' => 6001,
            'picklist_id' => 80,
            'default_value' => '1',
            'is_system' => true,
            'is_readonly' => true,
            'sort_order' => 960,
        ],
    ],
    'menu' => [
        'parent' => 'widgets',
        'parent_label' => 'Widgets',
        'parent_icon' => 'bi bi-window-stack',
        'label' => 'Widgets - Grid',
        'icon' => 'bi bi-grid-1x2',
        'sort_order' => 10,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system_widgets module',
        'create' => 'Create system_widgets record',
        'edit' => 'Edit system_widgets record',
        'delete' => 'Delete system_widgets record',
    ],
    'settings' => [],
    'cron' => [],
];
