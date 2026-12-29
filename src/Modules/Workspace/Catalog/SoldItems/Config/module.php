<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$soldItemsIcon = 'bi bi-box-arrow-up-right';
$soldItemsLabel = 'Sold Items';

return [
    'id' => 92,
    'name' => 'sold_items',
    'label' => $soldItemsLabel,
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('sold_items'),
    'table_alias' => 'sitm',
    'route_url' => '/sold-items',
    'api_endpoint' => '/api/v1/engine/sold_items/list',
    'icon_class' => $soldItemsIcon,
    'description' => 'Unified sold products, services, and digital entitlements registry module',
    'tier_id' => 3,
    'tier' => 'workspace',
    'pack' => 'Catalog',
    'allowed_profiles' => ['workspace'],
    'prefix' => [
        'code' => 'SP',
        'field_key' => 'sold_item_no',
        'pattern' => '{PREFIX}{NUMBER}',
        'leading_zeros' => 5,
    ],
    'menu' => [
        'parent' => 'catalog',
        'parent_label' => 'Products & Services',
        'parent_icon' => 'bi bi-box-seam',
        'sort_order' => 30,
        'label' => $soldItemsLabel,
        'icon' => $soldItemsIcon,
    ],
    'permissions' => [
        'access' => 'Access sold_items module',
        'create' => 'Create sold_items record',
        'edit' => 'Edit sold_items record',
        'delete' => 'Delete sold_items record',
    ],
    'has_list' => 1,
    'has_grid' => 1,
    'default_view' => 'list',
    'dependencies' => ['products', 'services', 'digitals'],
];
