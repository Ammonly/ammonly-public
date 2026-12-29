<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'system_modules',
    'label' => 'Modules',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('module_records'),
    'table_alias' => 'm',
    'route_url' => '/system/modules',
    'api_endpoint' => '/api/v1/engine/system_modules/list',
    'icon_class' => 'bi bi-boxes',
    'description' => 'System modules architecture catalog',
    'id' => 1,
    'tier' => 'panel',
    'pack' => 'System',
    'is_panel_managed' => true,
    'is_configuration' => true,
    'default_view' => 'tree',
    'has_list' => true,
    'has_grid' => false,
    'has_tree' => true,
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-gear',
        'sort_order' => 5,
        'label' => 'Modules',
        'icon' => 'bi bi-boxes',
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system modules catalog',
        'edit' => 'Configure module properties',
    ],
    'settings' => [],
    'cron' => [],
];
