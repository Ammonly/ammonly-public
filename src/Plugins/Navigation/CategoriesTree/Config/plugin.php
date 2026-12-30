<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Navigation\CategoriesTree\Presentation\Block\CategoriesTreeWidgetBlock;

return [
    'key'              => 'categories_tree',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Navigation',
    'plugin_type'      => 'navigation',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Categories & Knowledge Base Tree',
    'summary'          => 'Renders N-level category/subcategory or Knowledge Base tree starting from any root.',
    'icon'             => 'bi bi-diagram-3',
    'block_class'      => CategoriesTreeWidgetBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\CategoriesTreeWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\CategoriesTreeWidgetBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => CategoriesTreeWidgetBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'inherited',
    'source_url'       => '/categories',
    'source_label'     => 'Manage Categories',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale', 'view_access'], 'tags' => []],
    'parameters'       => [
        'mode' => [
            'uitype'  => 6001,
            'label'   => 'Display Mode',
            'default' => 'shop',
            'options' => ['shop', 'catalog', 'blog', 'knowledge_base', 'kb', 'cms'],
        ],
        'root_category_id' => [
            'uitype'      => 1001,
            'label'       => 'Start From Category (ID, slug, or active_menu)',
            'default'     => '',
            'max_length'  => 120,
            'placeholder' => 'active_menu',
        ],
        'max_depth' => [
            'uitype'  => 2001,
            'label'   => 'Max Subcategory Depth (0 = All)',
            'default' => 0,
            'min'     => 0,
            'max'     => 10,
        ],
        'show_articles_in_tree' => ['uitype' => 5001, 'label' => 'Show Articles Under Categories', 'default' => 1],
        'show_counts'           => ['uitype' => 5001, 'label' => 'Show Item/Article Counts', 'default' => 1],
        'show_empty_categories' => ['uitype' => 5001, 'label' => 'Show Empty Categories', 'default' => 1],
        'expand_mode'           => [
            'uitype'  => 6001,
            'label'   => 'Tree Expand Mode',
            'default' => 'all',
            'options' => ['active_branch', 'all', 'collapsed'],
        ],
    ],
];
