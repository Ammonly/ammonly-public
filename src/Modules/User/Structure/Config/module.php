<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$icon = 'bi bi-diagram-3';

return [
    'id' => 82,
    'name' => 'system_structure',
    'is_configuration' => true,
    'label' => 'Structure',
    'type' => 'crud',
    'archetype' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->moduleTable('structure'),
    'table_alias' => 'str',
    'route_url' => '/structure',
    'api_endpoint' => '/api/v1/engine/system_structure/list',
    'icon_class' => $icon,
    'tier' => 'panel',
    'is_panel_managed' => true,
    'tier_modules' => [
        'panel' => 'system_structure',
        'helpdesk' => 'system_structure',
        'crm' => 'system_structure',
        'shop' => 'system_structure',
    ],
    'profiles' => ['crm', 'helpdesk', 'panel'],
    'allowed_profiles' => ['crm', 'helpdesk', 'panel'],
    'capabilities' => ['structure_hierarchy', 'exclusive_storefront_default'],
    'has_list' => true,
    'has_grid' => false,
    'has_tree' => true,
    'views' => ['list', 'tree'],
    'default_view' => 'tree',
    'menu' => [
        'parent' => 'organization',
        'parent_label' => 'Organization',
        'parent_icon' => 'bi bi-building',
        'label' => 'Structure',
        'icon' => $icon,
        'sort_order' => 15,
    ],
    'sections' => [
        ['key' => 'basic', 'label' => 'Basic', 'icon' => 'bi bi-info-circle'],
        ['key' => 'address_info', 'label' => 'Address', 'icon' => 'bi bi-geo-alt'],
        ['key' => 'system', 'label' => 'System', 'icon' => 'bi bi-gear'],
    ],
    'filters' => [
        [
            'name' => 'all',
            'label' => 'All Units',
            'icon_class' => $icon,
            'visible_fields' => [
                'logo', 'name', 'parent_id', 'structure_type', 'is_storefront_default',
                'address_full', 'status', 'special_access',
            ],
            'default_sort' => 'sort_order',
            'default_order' => 'ASC',
            'per_page' => 20,
            'is_default' => 1,
        ],
        [
            'name' => 'active',
            'label' => 'Active Units',
            'icon_class' => 'bi bi-check-circle',
            'visible_fields' => ['logo', 'name', 'parent_id', 'structure_type', 'is_storefront_default'],
            'default_sort' => 'sort_order',
            'default_order' => 'ASC',
            'per_page' => 20,
            'is_default' => 0,
            'conditions' => [['field' => 'status', 'op' => 'eq', 'val' => 'active']],
        ],
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access structure module',
        'create' => 'Create organizational unit',
        'edit' => 'Edit organizational unit',
        'delete' => 'Delete organizational unit',
    ],
    'settings' => [],
    'cron' => [],
];
