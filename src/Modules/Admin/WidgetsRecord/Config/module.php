<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$widgetIcon = 'bi bi-window-stack';

return [
    'name' => 'system_widgets_record',
    'is_configuration' => true,
    'label' => 'Widgets - Record',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('record_widget_records'),
    'table_alias' => 'rwdg',
    'route_url' => '/system/widgets-record',
    'api_endpoint' => '/api/v1/engine/system_widgets_record/list',
    'icon_class' => $widgetIcon,
    'description' => 'Single record detail and edit widgets catalog',
    'id' => 33,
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
        'name' => [
            'label' => 'Code Name',
            'uitype' => 1001,
            'is_mandatory' => true,
            'is_unique' => true,
            'placeholder' => 'e.g. record_custom_summary',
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
            'uitype' => 1001,
            'is_mandatory' => true,
            'default_value' => 'overview',
            'sort_order' => 40,
        ],
        'widget_type' => [
            'label' => 'Widget Type',
            'uitype' => 1001,
            'is_mandatory' => true,
            'default_value' => 'custom',
            'sort_order' => 50,
        ],
        'handler_class' => [
            'label' => 'Renderer Class',
            'uitype' => 1001,
            'sort_order' => 60,
        ],
        'is_global' => [
            'label' => 'Global',
            'uitype' => 5001,
            'default_value' => '1',
            'sort_order' => 70,
        ],
        'default_w' => [
            'label' => 'Default Width (1-12)',
            'uitype' => 2001,
            'is_mandatory' => true,
            'validation_rules' => ['min' => 1, 'max' => 12, 'step' => 1],
            'default_value' => '6',
            'sort_order' => 80,
        ],
        'default_h' => [
            'label' => 'Default Height',
            'uitype' => 2001,
            'is_mandatory' => true,
            'validation_rules' => ['min' => 1, 'max' => 24, 'step' => 1],
            'default_value' => '6',
            'sort_order' => 90,
        ],
        'is_resizable' => [
            'label' => 'Resizable',
            'uitype' => 5001,
            'default_value' => '1',
            'sort_order' => 100,
        ],
        'is_movable' => [
            'label' => 'Movable',
            'uitype' => 5001,
            'default_value' => '1',
            'sort_order' => 110,
        ],
        'is_active' => [
            'label' => 'Active',
            'uitype' => 5001,
            'default_value' => '1',
            'sort_order' => 120,
        ],
        'is_system' => [
            'label' => 'System',
            'uitype' => 5001,
            'is_system' => true,
            'is_readonly' => true,
            'default_value' => '0',
            'sort_order' => 130,
        ],
        'description' => [
            'label' => 'Description',
            'uitype' => 1002,
            'is_sortable' => false,
            'is_filterable' => false,
            'sort_order' => 140,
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
        'parent_icon' => $widgetIcon,
        'label' => 'Widgets - Record',
        'icon' => $widgetIcon,
        'sort_order' => 20,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system_widgets_record module',
        'create' => 'Create system_widgets_record record',
        'edit' => 'Edit system_widgets_record record',
        'delete' => 'Delete system_widgets_record record',
    ],
    'settings' => [],
    'cron' => [],
];
