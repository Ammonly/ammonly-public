<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$warehousesIcon = 'bi bi-boxes';

return [
    'id' => 150,
    'name' => 'warehouses',
    'label' => 'Warehouses',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('warehouses'),
    'table_alias' => 'wh',
    'route_url' => '/warehouses',
    'api_endpoint' => '/api/v1/engine/warehouses/list',
    'icon_class' => $warehousesIcon,
    'description' => 'Hierarchical physical, digital, and service-capacity warehouses registry',
    'tier_id' => 2,
    'tier' => 'workspace',
    'pack' => 'Logistics',
    'allowed_profiles' => ['workspace'],
    'has_tree' => 1,
    'has_nested_set' => 1,
    'workspace_partial' => 'engine/partials/warehouses_tree_board.twig',
    'assets_json' => [
        'tree_label' => 'Warehouse Tree',
        'tree_icon' => 'bi bi-diagram-3',
        'tree_scripts' => ['/assets/modules/warehouses/warehouses-tree-manager.js'],
    ],
    'menu' => [
        'parent' => 'logistics',
        'parent_label' => 'Logistics',
        'parent_icon' => $warehousesIcon,
        'sort_order' => 10,
        'label' => 'Warehouses',
        'icon' => $warehousesIcon,
    ],
];
