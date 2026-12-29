<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\PaymentMethods\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 136,
    'name'             => 'cms_payment_methods',
    'is_configuration' => true,
    'label'            => 'Payment Methods',
    'type'             => 'crud',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('payment_methods'),
    'table_alias'      => 'spay',
    'route_url'        => '/settings/payment-methods',
    'api_endpoint'     => '/api/v1/engine/cms_payment_methods/list',
    'icon_class'       => 'bi bi-credit-card-2-front',
    'description'      => 'Storefront payment methods, gateways, fees, B2B credit rules, and IBAN accounts',
    'tier'             => 'cms',
    'pack' => 'Ecommerce',
    'allowed_profiles' => ['panel', 'cms'],
    'menu'             => [
        'parent'       => 'finance',
        'parent_label' => 'Finance',
        'parent_icon'  => 'bi bi-cash-coin',
        'sort_order'   => 50,
        'label'        => 'Payment Methods',
        'icon'         => 'bi bi-credit-card-2-front',
    ],
    'permissions'      => [
        'access' => 'Browse and manage storefront payment methods',
        'create' => 'Create new storefront payment method',
        'edit'   => 'Edit storefront payment method fees, IBAN, and instructions',
        'delete' => 'Delete storefront payment method',
    ],
];
