<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$soldItemsIcon = 'bi bi-box-arrow-up-right';
$soldItemsLabel = 'Sold Items';

return [
    'id' => 2092,
    'name' => 'sold_items',
    'label' => $soldItemsLabel,
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('helpdesk')->moduleTable('sold_items'),
    'table_alias' => 'sitm',
    'route_url' => '/sold-items',
    'api_endpoint' => '/api/v1/engine/sold_items/list',
    'icon_class' => $soldItemsIcon,
    'description' => 'Customer purchased products, services, and digital entitlements for Helpdesk',
    'tier_id' => 2,
    'tier' => 'helpdesk',
    'allowed_profiles' => ['helpdesk'],
    'prefix' => [
        'code' => 'SP',
        'field_key' => 'sold_item_no',
        'pattern' => '{PREFIX}{NUMBER}',
        'leading_zeros' => 5,
    ],
    'menu' => [
        'parent' => 'group_support',
        'parent_label' => 'Support',
        'parent_icon' => 'bi bi-headset',
        'sort_order' => 25,
        'label' => $soldItemsLabel,
        'icon' => $soldItemsIcon,
    ],
    'has_list' => 1,
    'has_grid' => 1,
    'default_view' => 'list',
];
