<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Content\CustomHtml\Presentation\Block\CustomHtmlWidgetBlock;

return [
    'key'              => 'custom_html',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace', 'cms'],
    'group'            => 'Content',
    'plugin_type'      => 'content',
    'editor_archetype' => 'html',
    'label'            => 'Custom HTML & Rich Content',
    'summary'          => 'Sanitized rich-text HTML block with allowlisted {{ store.* }} token resolution.',
    'icon'             => 'bi bi-code-slash',
    'block_class'      => CustomHtmlWidgetBlock::class,
    'class_aliases'    => [
        'App\\Core\\Layout\\Domain\\Block\\CustomHtmlWidgetBlock',
        'App\\Core\\Content\\Settings\\Presentation\\Block\\CustomHtmlWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\CustomHtmlWidgetBlock',
        'CustomHtmlWidgetBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => ['default', 'card', 'compact'],
    'default_chrome'   => 'card',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'parameters'       => [
        'content_html' => ['uitype' => 1019, 'label' => 'Rich HTML Content', 'default' => ''],
    ],
];
