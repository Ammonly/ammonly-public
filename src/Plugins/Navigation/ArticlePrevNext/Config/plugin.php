<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Navigation\ArticlePrevNext\Presentation\Block\ArticlePrevNextPluginBlock;

return [
    'key'              => 'article_prev_next',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Navigation',
    'plugin_type'      => 'navigation',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Previous / Next Article Navigation',
    'summary'          => 'Previous and Next adjacent article navigation cards for CMS & Knowledge Base pages.',
    'icon'             => 'bi bi-arrow-left-right',
    'block_class'      => ArticlePrevNextPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\ArticlePrevNextPluginBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\ArticlePrevNextPluginBlock',
    ],
    'variants'         => ['default', 'card', 'compact'],
    'default_chrome'   => 'raw',
    'source_url'       => '/cms-pages',
    'source_label'     => 'Manage Pages',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'parameters'       => [
        'prev_label' => ['uitype' => 1001, 'label' => 'Previous Label Override', 'default' => '', 'max_length' => 80],
        'next_label' => ['uitype' => 1001, 'label' => 'Next Label Override', 'default' => '', 'max_length' => 80],
    ],
];
