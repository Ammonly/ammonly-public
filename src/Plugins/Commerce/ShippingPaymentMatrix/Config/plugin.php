<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Commerce\ShippingPaymentMatrix\Presentation\Block\ShippingPaymentMatrixPluginBlock;

return [
    'key'              => 'shipping_payment_matrix',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Commerce',
    'plugin_type'      => 'commerce',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Shipping & Payment Rates Matrix',
    'summary'          => 'Live table of active shipping carriers and payment methods from Shop settings.',
    'icon'             => 'bi bi-truck',
    'block_class'      => ShippingPaymentMatrixPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\ShippingPaymentMatrixPluginBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\ShippingPaymentMatrixPluginBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => ShippingPaymentMatrixPluginBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'source_url'       => '/settings/shipping-methods',
    'source_label'     => 'Manage Shipping & Payments',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'parameters'       => [],
];
