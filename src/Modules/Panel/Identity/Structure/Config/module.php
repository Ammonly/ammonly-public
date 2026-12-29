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
    'pack' => 'Identity',
    'is_panel_managed' => true,
    'tier_modules' => [
        'panel' => 'system_structure',
        'workspace' => 'system_structure',
        'cms' => 'system_structure',
    ],
    'profiles' => ['workspace', 'panel'],
    'allowed_profiles' => ['workspace', 'panel'],
    'capabilities' => ['structure_hierarchy', 'exclusive_cms_default'],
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
