<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Commerce\CheckoutTrustAndCrossSell\Presentation\Block\CheckoutTrustAndCrossSellPluginBlock;

return [
    'key'              => 'checkout_trust',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Commerce',
    'plugin_type'      => 'commerce',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Checkout Trust & Cross-Sell',
    'summary'          => 'Checkout trust guarantees, local payment method badges, post-order help & cross-sell cards.',
    'icon'             => 'bi bi-shield-lock',
    'block_class'      => CheckoutTrustAndCrossSellPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\CheckoutTrustAndCrossSellPluginBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\CheckoutTrustAndCrossSellPluginBlock',
    ],
    'variants'         => CheckoutTrustAndCrossSellPluginBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'source_url'       => '/settings/parameters',
    'source_label'     => 'Configure Checkout Trust',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale', 'view_access'], 'tags' => []],
    'parameters'       => [
        'return_days' => [
            'uitype' => 2001, 'label' => 'Return Window (days)', 'default' => 14, 'min' => 1, 'max' => 365,
        ],
        'support_phone' => [
            'uitype' => 1001, 'label' => 'Override Support Phone', 'default' => '', 'max_length' => 64,
        ],
    ],
];
