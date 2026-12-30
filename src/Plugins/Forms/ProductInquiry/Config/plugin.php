<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Forms\ProductInquiry\Presentation\Block\ProductInquiryPluginBlock;

return [
    'key'              => 'product_inquiry',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Forms',
    'plugin_type'      => 'form',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Product Inquiry Form',
    'summary'          => 'Storefront product inquiry drawer and inline question form.',
    'icon'             => 'bi bi-question-square',
    'block_class'      => ProductInquiryPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\ProductInquiryPluginBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\ProductInquiryPluginBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => ProductInquiryPluginBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'source_url'       => '/products',
    'source_label'     => 'Manage Products',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'parameters'       => [
        'product_id'   => ['uitype' => 2001, 'label' => 'Target Product ID', 'default' => 0, 'min' => 0],
        'product_name' => ['uitype' => 1001, 'label' => 'Heading / Product Name', 'default' => '', 'max_length' => 191],
    ],
];
