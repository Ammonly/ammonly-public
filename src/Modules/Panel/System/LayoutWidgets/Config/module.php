<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 1081,
    'name' => 'layout_widgets',
    'is_configuration' => true,
    'label' => 'Plugins',
    'type' => 'crud',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('layout_widgets'),
    'table_alias' => 'lwdg',
    'primary_key' => 'id',
    'version' => '2.0.0',
    'route_url' => '/system/widgets-layout',
    'api_endpoint' => '/api/v1/engine/layout_widgets/list',
    'icon_class' => 'bi bi-plug',
    'description' => 'Unified UI plugins and CMS layout widgets assigned to template positions across tiers',
    'tier' => 'panel',
    'pack' => 'System',
    'is_panel_managed' => true,
    'allowed_profiles' => ['panel'],
    'assets' => [
        'include_on_control_plane' => true,
        'shell_scripts'            => [
            '/assets/engine/record/layout-widget-position-helper.js',
        ],
    ],
    'menu' => [
        'parent' => 'group_navigation',
        'parent_label' => 'Navigation & Appearance',
        'parent_icon' => 'bi bi-layout-sidebar-inset',
        'label' => 'Plugins',
        'icon' => 'bi bi-plug',
        'route' => '/system/widgets-layout',
        'sort_order' => 9,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access layout widgets',
        'create' => 'Create layout widget',
        'edit' => 'Edit layout widget',
        'delete' => 'Delete layout widget',
    ],
    'settings' => [],
    'cron' => [],
];
