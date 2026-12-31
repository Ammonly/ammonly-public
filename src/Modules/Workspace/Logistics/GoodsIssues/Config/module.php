<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$wzIcon = 'bi bi-box-arrow-up';

return [
    'id' => 152,
    'name' => 'goods_issues',
    'label' => 'Goods Issues',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('goods_issues'),
    'table_alias' => 'wwz',
    'route_url' => '/logistics/wz',
    'api_endpoint' => '/api/v1/engine/goods_issues/list',
    'icon_class' => $wzIcon,
    'description' => 'External warehouse goods issue documents (WZ) decreasing warehouse stock',
    'tier_id' => 2,
    'tier' => 'workspace',
    'pack' => 'Logistics',
    'allowed_profiles' => ['workspace'],
    'has_line_items' => 1,
    'has_kanban' => 1,
    'kanban_field_name' => 'document_status',
    'prefix' => [
        'code' => 'WZ',
        'field_key' => 'document_number',
        'pattern' => 'WZ/{YYYY}/{NUMBER}',
        'leading_zeros' => 5,
    ],
    'menu' => [
        'parent' => 'logistics',
        'parent_label' => 'Logistics',
        'parent_icon' => 'bi bi-boxes',
        'sort_order' => 30,
        'label' => 'Goods Issues',
        'icon' => $wzIcon,
    ],
];
