<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 1080,
    'name' => 'view_templates',
    'is_configuration' => true,
    'label' => 'Templates',
    'type' => 'crud',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('view_template_records'),
    'table_alias' => 'vt',
    'primary_key' => 'id',
    'version' => '1.0.0',
    'route_url' => '/system/view-templates',
    'api_endpoint' => '/api/v1/engine/view_templates/list',
    'icon_class' => 'bi bi-layout-text-window-reverse',
    'description' => 'Universal per-tier shell and view templates with layout slot positions and package importer',
    'tier' => 'panel',
    'pack' => 'System',
    'is_panel_managed' => true,
    'allowed_profiles' => ['panel'],
    'assets' => [
        'include_on_control_plane' => true,
        'shell_scripts'            => [
            '/assets/engine/record/template-style-helper.js',
            '/assets/engine/record/template-import-modal.js',
        ],
    ],
    'menu' => [
        'parent' => 'navigation',
        'parent_label' => 'Navigation & Appearance',
        'parent_icon' => 'bi bi-layout-sidebar-inset',
        'label' => 'Templates',
        'icon' => 'bi bi-layout-text-window-reverse',
        'route' => '/system/view-templates',
        'sort_order' => 8,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access view templates',
        'create' => 'Create view template',
        'edit' => 'Edit view template',
        'delete' => 'Delete view template',
    ],
    'settings' => [],
    'cron' => [],
];
