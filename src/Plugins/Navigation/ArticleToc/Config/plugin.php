<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Navigation\ArticleToc\Presentation\Block\ArticleTocPluginBlock;

return [
    'key'              => 'article_toc',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Navigation',
    'plugin_type'      => 'navigation',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Article Table of Contents',
    'summary'          => 'Dynamic Article Table of Contents with ScrollSpy, reading progress, and section switcher.',
    'icon'             => 'bi bi-list-nested',
    'block_class'      => ArticleTocPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\ArticleTocPluginBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\ArticleTocPluginBlock',
    ],
    'variants'         => ['card', 'default', 'inline', 'compact'],
    'default_chrome'   => 'raw',
    'source_url'       => '/cms-pages',
    'source_label'     => 'Manage Pages',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'assets'           => [
        'styles'       => [],
        'scripts'      => ['/assets/js/cms-toc-navigator.js'],
        'dependencies' => [],
    ],
    'parameters'       => [
        'default_mode' => [
            'uitype'  => 6001,
            'label'   => 'TOC Default Mode',
            'default' => 'scroll',
            'options' => ['scroll' => 'Continuous ScrollSpy', 'sections' => 'Section Switcher'],
        ],
        'min_headings' => [
            'uitype'  => 2001,
            'label'   => 'Minimum Headings Count',
            'default' => 2,
            'min'     => 1,
            'max'     => 20,
        ],
        'show_progress' => [
            'uitype'  => 5001,
            'label'   => 'Show Reading Progress',
            'default' => 1,
        ],
        'collapsible_subheadings' => [
            'uitype'  => 5001,
            'label'   => 'Collapsible H3 Subsections',
            'default' => 1,
        ],
    ],
];
