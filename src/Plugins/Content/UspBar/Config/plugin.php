<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Content\UspBar\Presentation\Block\UspBarWidgetBlock;

return [
    'key'              => 'usp_bar',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Content',
    'plugin_type'      => 'banner',
    'editor_archetype' => 'structured_params',
    'label'            => 'Storefront USP Benefits Bar',
    'summary'          => 'Horizontal storefront USP & trust benefits bar with icons and concise value props.',
    'icon'             => 'bi bi-patch-check',
    'block_class'      => UspBarWidgetBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Cms\\Start\\Banners\\Presentation\\Block\\UspBarWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\UspBarWidgetBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => UspBarWidgetBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'parameters'       => [],
];
