<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Content\LatestArticles\Presentation\Block\LatestArticlesWidgetBlock;

return [
    'key'              => 'latest_articles',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Content',
    'plugin_type'      => 'content',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Latest Articles & Pages',
    'summary'          => 'Lists recently published CMS pages and articles as cards or compact list.',
    'icon'             => 'bi bi-journal-richtext',
    'block_class'      => LatestArticlesWidgetBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\LatestArticlesWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\LatestArticlesWidgetBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => LatestArticlesWidgetBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'inherited',
    'source_url'       => '/cms-pages',
    'source_label'     => 'Manage Pages',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale', 'view_access'], 'tags' => []],
    'parameters'       => [
        'limit' => [
            'uitype' => 2001, 'label' => 'Max Articles', 'default' => 5, 'min' => 1, 'max' => 24,
        ],
        'root_category' => [
            'uitype' => 1001, 'label' => 'Root Category Slug or ID (CSV)', 'default' => '', 'max_length' => 160,
        ],
        'schema_type' => [
            'uitype' => 1001, 'label' => 'Schema Type Filter (CSV)', 'default' => '', 'max_length' => 120,
        ],
        'sort' => [
            'uitype' => 6001, 'label' => 'Sort Order', 'default' => 'publish_desc',
            'options' => ['publish_desc', 'title_asc'],
        ],
    ],
];
