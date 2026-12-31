<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$digitalsIcon = 'bi bi-cloud-check';

return [
    'id' => 99,
    'name' => 'digitals',
    'label' => 'Digitals',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('digitals'),
    'table_alias' => 'dig',
    'route_url' => '/digitals',
    'api_endpoint' => '/api/v1/engine/digitals/list',
    'icon_class' => $digitalsIcon,
    'description' => 'Digital goods, SaaS subscriptions, software licenses, vouchers, and virtual entitlements catalog',
    'tier_id' => 3,
    'tier' => 'workspace',
    'pack' => 'Catalog',
    'allowed_profiles' => ['workspace'],
    'assets' => [
        'supports_purchase_order_reorder' => true,
        'grid_scripts' => ['/assets/engine/logistics/catalog-reorder-modal.js'],
    ],
    'prefix' => [
        'code' => 'CY',
        'field_key' => 'digital_no',
        'pattern' => '{PREFIX}{NUMBER}',
        'leading_zeros' => 5,
    ],
    'menu' => [
        'parent' => 'catalog',
        'parent_label' => 'Products & Services',
        'parent_icon' => 'bi bi-box-seam',
        'sort_order' => 22,
        'label' => 'Digitals',
        'icon' => $digitalsIcon,
    ],
    'has_list' => 1,
    'has_grid' => 1,
    'default_view' => 'list',
];
