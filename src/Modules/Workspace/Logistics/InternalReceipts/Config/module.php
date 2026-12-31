<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$pwIcon = 'bi bi-box-arrow-in-right';

return [
    'id' => 153,
    'name' => 'internal_receipts',
    'label' => 'Internal Receipts',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('internal_receipts'),
    'table_alias' => 'wpw',
    'route_url' => '/logistics/pw',
    'api_endpoint' => '/api/v1/engine/internal_receipts/list',
    'icon_class' => $pwIcon,
    'description' => 'Internal warehouse receipt documents (PW) increasing warehouse stock',
    'tier_id' => 2,
    'tier' => 'workspace',
    'pack' => 'Logistics',
    'allowed_profiles' => ['workspace'],
    'has_line_items' => 1,
    'has_kanban' => 1,
    'kanban_field_name' => 'document_status',
    'prefix' => [
        'code' => 'PW',
        'field_key' => 'document_number',
        'pattern' => 'PW/{YYYY}/{NUMBER}',
        'leading_zeros' => 5,
    ],
    'menu' => [
        'parent' => 'logistics',
        'parent_label' => 'Logistics',
        'parent_icon' => 'bi bi-boxes',
        'sort_order' => 40,
        'label' => 'Internal Receipts',
        'icon' => $pwIcon,
    ],
];
