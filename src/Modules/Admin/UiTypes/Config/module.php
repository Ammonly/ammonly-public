<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'system_uitypes',
    'is_configuration' => true,
    'label' => 'UiTypes',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('uitype_records'),
    'table_alias' => 'u',
    'route_url' => '/system/uitypes',
    'api_endpoint' => '/api/v1/engine/system_uitypes/list',
    'icon_class' => 'bi bi-ui-checks',
    'description' => 'UI input field types catalog',
    'id' => 3,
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
        'label' => [
            'label' => 'Label',
            'uitype' => 1001,
            'is_mandatory' => true,
            'sort_order' => 20,
        ],
        'name' => [
            'label' => 'Name',
            'uitype' => 1001,
            'is_mandatory' => true,
            'is_unique' => true,
            'is_system' => true,
            'is_readonly' => true,
            'sort_order' => 30,
        ],
        'category' => [
            'label' => 'Category',
            'uitype' => 6001,
            'picklist_id' => 5,
            'is_mandatory' => true,
            'is_system' => true,
            'is_readonly' => true,
            'sort_order' => 40,
        ],
        'db_type' => [
            'label' => 'DB Type',
            'uitype' => 1001,
            'is_system' => true,
            'is_readonly' => true,
            'sort_order' => 50,
        ],
        'example' => [
            'label' => 'Example',
            'uitype' => 1001,
            'is_sortable' => false,
            'is_filterable' => false,
            'sort_order' => 60,
        ],
        'validation_path' => [
            'label' => 'Validation Path',
            'uitype' => 1001,
            'is_sortable' => false,
            'is_filterable' => false,
            'is_system' => true,
            'is_readonly' => true,
            'sort_order' => 65,
        ],
        'form_render_path' => [
            'label' => 'Form Render Path',
            'uitype' => 1001,
            'is_sortable' => false,
            'is_filterable' => false,
            'is_system' => true,
            'is_readonly' => true,
            'sort_order' => 66,
        ],
        'search_render_path' => [
            'label' => 'Search Render Path',
            'uitype' => 1001,
            'is_sortable' => false,
            'is_filterable' => false,
            'is_system' => true,
            'is_readonly' => true,
            'sort_order' => 67,
        ],
        'description' => [
            'label' => 'Description',
            'uitype' => 1002,
            'is_sortable' => false,
            'is_filterable' => false,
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
        'sort_order' => 25,
        'label' => 'UiTypes',
        'icon' => 'bi bi-ui-checks',
    ],
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access UI field types catalog',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
