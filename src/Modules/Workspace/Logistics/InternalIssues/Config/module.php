<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$rwIcon = 'bi bi-box-arrow-left';

return [
    'id' => 154,
    'name' => 'internal_issues',
    'label' => 'Internal Issues',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('internal_issues'),
    'table_alias' => 'wrw',
    'route_url' => '/logistics/rw',
    'api_endpoint' => '/api/v1/engine/internal_issues/list',
    'icon_class' => $rwIcon,
    'description' => 'Internal warehouse issue documents (RW) decreasing warehouse stock',
    'tier_id' => 2,
    'tier' => 'workspace',
    'pack' => 'Logistics',
    'allowed_profiles' => ['workspace'],
    'has_line_items' => 1,
    'has_kanban' => 1,
    'kanban_field_name' => 'document_status',
    'prefix' => [
        'code' => 'RW',
        'field_key' => 'document_number',
        'pattern' => 'RW/{YYYY}/{NUMBER}',
        'leading_zeros' => 5,
    ],
    'menu' => [
        'parent' => 'logistics',
        'parent_label' => 'Logistics',
        'parent_icon' => 'bi bi-boxes',
        'sort_order' => 50,
        'label' => 'Internal Issues',
        'icon' => $rwIcon,
    ],
];
