<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$poIcon = 'bi bi-bag-plus';

return [
    'id' => 158,
    'name' => 'purchase_orders',
    'label' => 'Purchase Orders',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('purchase_orders'),
    'table_alias' => 'wpo',
    'route_url' => '/logistics/purchase-orders',
    'api_endpoint' => '/api/v1/engine/purchase_orders/list',
    'icon_class' => $poIcon,
    'description' => 'Supplier purchase orders targeting a delivery warehouse with commercial line items',
    'tier_id' => 2,
    'tier' => 'workspace',
    'pack' => 'Logistics',
    'allowed_profiles' => ['workspace'],
    'has_line_items' => 1,
    'has_kanban' => 1,
    'kanban_field_name' => 'po_status',
    'prefix' => [
        'code' => 'PO',
        'field_key' => 'po_number',
        'pattern' => 'PO/{YYYY}/{NUMBER}',
        'leading_zeros' => 5,
    ],
    'menu' => [
        'parent' => 'logistics',
        'parent_label' => 'Logistics',
        'parent_icon' => 'bi bi-boxes',
        'sort_order' => 15,
        'label' => 'Purchase Orders',
        'icon' => $poIcon,
    ],
];
