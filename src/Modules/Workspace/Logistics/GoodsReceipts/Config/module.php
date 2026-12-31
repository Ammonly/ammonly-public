<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$pzIcon = 'bi bi-box-arrow-in-down';

return [
    'id' => 151,
    'name' => 'goods_receipts',
    'label' => 'Goods Receipts',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('goods_receipts'),
    'table_alias' => 'wpz',
    'route_url' => '/logistics/pz',
    'api_endpoint' => '/api/v1/engine/goods_receipts/list',
    'icon_class' => $pzIcon,
    'description' => 'External warehouse goods receipt documents (PZ) increasing warehouse stock',
    'tier_id' => 2,
    'tier' => 'workspace',
    'pack' => 'Logistics',
    'allowed_profiles' => ['workspace'],
    'has_line_items' => 1,
    'has_kanban' => 1,
    'kanban_field_name' => 'document_status',
    'prefix' => [
        'code' => 'PZ',
        'field_key' => 'document_number',
        'pattern' => 'PZ/{YYYY}/{NUMBER}',
        'leading_zeros' => 5,
    ],
    'menu' => [
        'parent' => 'logistics',
        'parent_label' => 'Logistics',
        'parent_icon' => 'bi bi-boxes',
        'sort_order' => 20,
        'label' => 'Goods Receipts',
        'icon' => $pzIcon,
    ],
];
