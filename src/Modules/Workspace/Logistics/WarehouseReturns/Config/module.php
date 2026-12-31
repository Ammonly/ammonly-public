<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$zwIcon = 'bi bi-arrow-return-left';

return [
    'id' => 155,
    'name' => 'warehouse_returns',
    'label' => 'Warehouse Returns',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('warehouse_returns'),
    'table_alias' => 'wzw',
    'route_url' => '/logistics/zw',
    'api_endpoint' => '/api/v1/engine/warehouse_returns/list',
    'icon_class' => $zwIcon,
    'description' => 'Warehouse return documents (ZW) returning items back into warehouse stock',
    'tier_id' => 2,
    'tier' => 'workspace',
    'pack' => 'Logistics',
    'allowed_profiles' => ['workspace'],
    'has_line_items' => 1,
    'has_kanban' => 1,
    'kanban_field_name' => 'document_status',
    'prefix' => [
        'code' => 'ZW',
        'field_key' => 'document_number',
        'pattern' => 'ZW/{YYYY}/{NUMBER}',
        'leading_zeros' => 5,
    ],
    'menu' => [
        'parent' => 'logistics',
        'parent_label' => 'Logistics',
        'parent_icon' => 'bi bi-boxes',
        'sort_order' => 60,
        'label' => 'Warehouse Returns',
        'icon' => $zwIcon,
    ],
];
