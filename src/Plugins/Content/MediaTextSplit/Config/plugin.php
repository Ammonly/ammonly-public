<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Content\MediaTextSplit\Presentation\Block\MediaTextSplitWidgetBlock;

return [
    'key'              => 'media_text_split',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Content',
    'plugin_type'      => 'content',
    'editor_archetype' => 'structured_params',
    'label'            => 'Media & Text Split',
    'summary'          => 'Reversible 50/50 split showcase combining image or video with copy and CTA.',
    'icon'             => 'bi bi-layout-split',
    'block_class'      => MediaTextSplitWidgetBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\MediaTextSplitWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\MediaTextSplitWidgetBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => MediaTextSplitWidgetBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'parameters'       => [
        'eyebrow' => ['uitype' => 1001, 'label' => 'Eyebrow Label', 'default' => '', 'max_length' => 80],
        'heading' => ['uitype' => 1001, 'label' => 'Section Heading', 'default' => '', 'max_length' => 160],
        'body'    => ['uitype' => 1002, 'label' => 'Body Copy', 'default' => '', 'max_length' => 1000],
        'image_url' => ['uitype' => 1009, 'label' => 'Local Image Path', 'default' => ''],
        'video_url' => ['uitype' => 1009, 'label' => 'Local Video Path', 'default' => ''],
        'media_position' => [
            'uitype' => 6001, 'label' => 'Media Column Side', 'default' => 'left',
            'options' => ['left', 'right'],
        ],
        'cta_label' => ['uitype' => 1001, 'label' => 'CTA Button Label', 'default' => '', 'max_length' => 80],
        'cta_url'   => ['uitype' => 1009, 'label' => 'CTA Button URL', 'default' => '#'],
    ],
];
