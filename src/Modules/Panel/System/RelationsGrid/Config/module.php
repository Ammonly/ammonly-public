<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'system_relations_grid',
    'is_configuration' => true,
    'label' => 'Relations GRID',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('relation_grid_records'),
    'table_alias' => 'relgrid',
    'route_url' => '/system/relations-grid',
    'api_endpoint' => '/api/v1/engine/system_relations_grid/list',
    'icon_class' => 'bi bi-grid-1x2-fill',
    'description' => 'Gridstack widget layout relations catalog',
    'id' => 30,
    'tier' => 'panel',
    'pack' => 'System',
    'allowed_profiles' => ['panel'],
    'menu' => [
        'parent' => 'other',
        'parent_label' => 'Other',
        'parent_icon' => 'bi bi-gear',
        'label' => 'Relations GRID',
        'icon' => 'bi bi-grid-1x2-fill',
        'sort_order' => 65,
    ],
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access system_relations_grid module',
        'create' => 'Create system_relations_grid record',
        'edit' => 'Edit system_relations_grid record',
        'delete' => 'Delete system_relations_grid record',
    ],
    'settings' => [],
    'cron' => [],
];
