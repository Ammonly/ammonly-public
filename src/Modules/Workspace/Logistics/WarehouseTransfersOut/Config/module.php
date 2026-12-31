<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$mwIcon = 'bi bi-arrow-up-right-square';

return [
    'id' => 156,
    'name' => 'warehouse_transfers_out',
    'label' => 'Transfer Issues',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('warehouse_transfers_out'),
    'table_alias' => 'wmw',
    'route_url' => '/logistics/mw',
    'api_endpoint' => '/api/v1/engine/warehouse_transfers_out/list',
    'icon_class' => $mwIcon,
    'description' => 'Inter-warehouse transfer issue documents (MW) deducting stock from issuing warehouse',
    'tier_id' => 2,
    'tier' => 'workspace',
    'pack' => 'Logistics',
    'allowed_profiles' => ['workspace'],
    'has_line_items' => 1,
    'has_kanban' => 1,
    'kanban_field_name' => 'document_status',
    'prefix' => [
        'code' => 'MW',
        'field_key' => 'document_number',
        'pattern' => 'MW/{YYYY}/{NUMBER}',
        'leading_zeros' => 5,
    ],
    'menu' => [
        'parent' => 'logistics',
        'parent_label' => 'Logistics',
        'parent_icon' => 'bi bi-boxes',
        'sort_order' => 70,
        'label' => 'Transfer Issues',
        'icon' => $mwIcon,
    ],
];
