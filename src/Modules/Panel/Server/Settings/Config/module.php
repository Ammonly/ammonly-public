<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'settings_parameters',
    'is_configuration' => true,
    'label' => 'Parameters',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('settings_records'),
    'table_alias' => 's',
    'route_url' => '/settings/parameters',
    'api_endpoint' => '/api/v1/engine/settings_parameters/list',
    'icon_class' => 'bi bi-sliders2',
    'description' => 'Global system parameter settings catalog',
    'id' => 8,
    'tier' => 'panel',
    'pack' => 'Server',
    'has_list' => true,
    'has_grid' => false,
    'has_tree' => true,
    'default_view' => 'tree',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-sliders',
        'sort_order' => 10,
        'label' => 'Parameters',
        'icon' => 'bi bi-sliders2',
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system settings parameters',
        'edit' => 'Edit system settings parameters',
    ],
    'settings' => [],
    'cron' => [],
];
