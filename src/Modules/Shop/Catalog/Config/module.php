<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 1087,
    'name'             => 'shop_catalog',
    'label'            => 'Shop Catalog',
    'type'             => 'dynamic',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('shop')->moduleTable('products'),
    'table_alias'      => 'prod',
    'route_url'        => '/products',
    'icon_class'       => 'bi bi-grid',
    'description'      => 'Storefront product catalog, variants and categories',
    'tier'             => 'shop',
    'allowed_profiles' => [
        'shop',
    ],
    'menu'             => [
        'parent'       => 'shop',
        'parent_label' => 'Shop',
        'parent_icon'  => 'bi bi-shop',
        'sort_order'   => 10,
        'label'        => 'Catalog',
        'icon'         => 'bi bi-grid',
    ],
    'permissions'      => [
        'access' => 'Browse shop catalog',
    ],
];
