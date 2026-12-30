<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Commerce\CartIndicator\Presentation\Block\CartIndicatorPluginBlock;

return [
    'key'              => 'cart_indicator',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Commerce',
    'plugin_type'      => 'commerce',
    'editor_archetype' => 'system_shell',
    'label'            => 'Storefront Mini-Cart Indicator',
    'summary'          => 'Built-in storefront mini-cart counter and drawer trigger.',
    'icon'             => 'bi bi-cart3',
    'block_class'      => CartIndicatorPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\CartIndicatorPluginBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\CartIndicatorPluginBlock',
    ],
    'variants'         => CartIndicatorPluginBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'label'    => ['uitype' => 1001, 'label' => 'Button Label', 'default' => '', 'max_length' => 60],
        'cart_url' => ['uitype' => 1009, 'label' => 'Cart Page Path', 'default' => '/cms/cart'],
    ],
];
