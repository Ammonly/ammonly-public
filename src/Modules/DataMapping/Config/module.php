<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\DataMapping\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'data_mapping',
    'is_configuration' => true,
    'label' => 'Data Mapping',
    'type' => 'crud',
    'id' => 1019,
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('data_mapping_records'),
    'table_alias' => 'dmap',
    'route_url' => '/settings/data-mapping',
    'api_endpoint' => '/htmx/data-mapping/editor',
    'icon_class' => 'bi bi-shuffle',
    'description' => 'Field data mapping rules for module data import and export',
    'tier' => 'panel',
    'allowed_profiles' => [
        'panel',
        'helpdesk',
        'crm',
    ],
    'default_view' => 'list',
    'has_list' => 1,
    'has_grid' => 0,
    'assets' => ['disable_engine_create' => true],
    'menu' => [
        'parent' => 'system',
        'parent_label' => 'System',
        'parent_icon' => 'bi bi-gear',
        'sort_order' => 60,
        'label' => 'Data Mapping',
        'icon' => 'bi bi-shuffle',
    ],
    'dependencies' => [
        'system_modules',
        'system_fields',
    ],
    'permissions' => [
        'access' => 'Access data mapping editor',
        'save' => 'Create and update data mapping rules',
    ],
    'settings' => [],
    'cron' => [],
];
