<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Commerce\FlashSaleCountdown\Presentation\Block\FlashSaleCountdownWidgetBlock;

return [
    'key'              => 'flash_sale_countdown',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Commerce',
    'plugin_type'      => 'commerce',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Flash Sale Countdown Ticker',
    'summary'          => 'Live flash-sale countdown ticker driven by product sale dates or explicit deadline.',
    'icon'             => 'bi bi-lightning-charge',
    'block_class'      => FlashSaleCountdownWidgetBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Cms\\Start\\Banners\\Presentation\\Block\\FlashSaleCountdownWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\FlashSaleCountdownWidgetBlock',
        'FlashSaleCountdownWidgetBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => FlashSaleCountdownWidgetBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'source_url'       => '/products',
    'source_label'     => 'Manage Promotions',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale', 'view_access'], 'tags' => []],
    'parameters'       => [
        'deadline' => ['uitype' => 1001, 'label' => 'Explicit UTC Deadline', 'default' => '', 'max_length' => 40],
        'limit'    => ['uitype' => 2001, 'label' => 'Max Sale Products', 'default' => 4, 'min' => 1, 'max' => 8],
    ],
];
