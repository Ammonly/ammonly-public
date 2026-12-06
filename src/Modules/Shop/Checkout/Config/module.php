<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 134,
    'name'             => 'shop_checkout',
    'label'            => 'Shop Checkout',
    'type'             => 'dynamic',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('shop')->moduleTable('orders'),
    'table_alias'      => 'ord',
    'route_url'        => '/checkout',
    'icon_class'       => 'bi bi-credit-card',
    'description'      => 'Storefront checkout, B2B/B2C order placement and confirmations',
    'tier'             => 'shop',
    'allowed_profiles' => [
        'shop',
    ],
];
