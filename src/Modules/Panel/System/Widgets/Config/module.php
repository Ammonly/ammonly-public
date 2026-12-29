<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'system_widgets',
    'is_configuration' => true,
    'label' => 'Widgets - Grid',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('widget_records'),
    'table_alias' => 'wdg',
    'route_url' => '/system/widgets',
    'api_endpoint' => '/api/v1/engine/system_widgets/list',
    'icon_class' => 'bi bi-grid-3x3-gap',
    'description' => 'Universal UI widgets and components catalog',
    'id' => 29,
    'tier' => 'panel',
    'pack' => 'System',
    'allowed_profiles' => ['panel'],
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
