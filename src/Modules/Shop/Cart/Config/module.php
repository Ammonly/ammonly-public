<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 124,
    'name'             => 'shop_cart',
    'label'            => 'Shop Cart',
    'type'             => 'crud',
    'version'          => '1.0.0',
    'table_name'       => 's_mod_cart_records',
    'table_alias'      => 'cart',
    'route_url'        => '/cart',
    'icon_class'       => 'bi bi-cart',
    'description'      => 'Storefront session cart and item management',
    'tier'             => 'shop',
    'allowed_profiles' => [
        'shop',
    ],
];
