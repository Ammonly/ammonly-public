<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 133,
    'name' => 'shop_coupons',
    'label' => 'Coupons',
    'type' => 'dynamic',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('shop')->moduleTable('coupons'),
    'table_alias' => 'cpn',
    'route_url' => '/shop/coupons',
    'icon_class' => 'bi bi-ticket-perforated',
    'description' => 'Storefront discount coupons and voucher code management',
    'tier' => 'shop',
    'allowed_profiles' => ['shop'],
    'menu' => null,
    'dependencies' => [],
    'permissions' => [
        'access' => 'Manage storefront coupons',
    ],
];
