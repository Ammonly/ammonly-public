<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Content\FeaturePillars\Presentation\Block\FeaturePillarsWidgetBlock;

return [
    'key'              => 'feature_pillars',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Content',
    'plugin_type'      => 'content',
    'editor_archetype' => 'structured_params',
    'label'            => 'Feature & Trust Pillars',
    'summary'          => 'Multi-column trust & benefit pillars or USP strip with icons, headings, and copy.',
    'icon'             => 'bi bi-grid-1x2',
    'block_class'      => FeaturePillarsWidgetBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\FeaturePillarsWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\FeaturePillarsWidgetBlock',
    ],
    'variants'         => FeaturePillarsWidgetBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'parameters'       => [
        'columns' => ['uitype' => 2001, 'label' => 'Columns (1-4)', 'default' => 4, 'min' => 1, 'max' => 4],
    ],
];
