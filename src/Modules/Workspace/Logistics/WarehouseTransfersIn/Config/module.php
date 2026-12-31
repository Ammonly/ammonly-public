<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$mpIcon = 'bi bi-arrow-down-left-square';

return [
    'id' => 157,
    'name' => 'warehouse_transfers_in',
    'label' => 'Transfer Receipts',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('warehouse_transfers_in'),
    'table_alias' => 'wmp',
    'route_url' => '/logistics/mp',
    'api_endpoint' => '/api/v1/engine/warehouse_transfers_in/list',
    'icon_class' => $mpIcon,
    'description' => 'Inter-warehouse transfer receipt documents (MP) adding stock to receiving warehouse',
    'tier_id' => 2,
    'tier' => 'workspace',
    'pack' => 'Logistics',
    'allowed_profiles' => ['workspace'],
    'has_line_items' => 1,
    'has_kanban' => 1,
    'kanban_field_name' => 'document_status',
    'prefix' => [
        'code' => 'MP',
        'field_key' => 'document_number',
        'pattern' => 'MP/{YYYY}/{NUMBER}',
        'leading_zeros' => 5,
    ],
    'menu' => [
        'parent' => 'logistics',
        'parent_label' => 'Logistics',
        'parent_icon' => 'bi bi-boxes',
        'sort_order' => 80,
        'label' => 'Transfer Receipts',
        'icon' => $mpIcon,
    ],
];
