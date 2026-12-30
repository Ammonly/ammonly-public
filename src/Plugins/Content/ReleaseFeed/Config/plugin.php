<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Content\ReleaseFeed\Presentation\Block\ReleaseFeedWidgetBlock;

return [
    'key'              => 'release_feed',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Content',
    'plugin_type'      => 'content',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Software Release Feed',
    'summary'          => 'Fetches, parses, and caches the latest software release version and downloadable artifacts.',
    'icon'             => 'bi bi-box-seam-fill',
    'block_class'      => ReleaseFeedWidgetBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\ReleaseFeedWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\ReleaseFeedWidgetBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => ReleaseFeedWidgetBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'source_url'       => '/automation/integrations',
    'source_label'     => 'Manage Integrations',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'parameters'       => [
        'integration_id' => [
            'uitype' => 2001, 'label' => 'Integration Record ID', 'default' => 0, 'min' => 0,
        ],
        'source_url' => [
            'uitype' => 1009, 'label' => 'Releases API/Feed URL', 'default' => '',
        ],
        'parser_driver' => [
            'uitype' => 6001, 'label' => 'Parser Driver', 'default' => 'github_releases',
            'options' => ['github_releases', 'atom', 'json'],
        ],
        'include_prereleases' => [
            'uitype' => 5001, 'label' => 'Include Pre-Releases', 'default' => 0,
        ],
        'cache_ttl' => [
            'uitype' => 2001, 'label' => 'Cache TTL (seconds)', 'default' => 900, 'min' => 60, 'max' => 86400,
        ],
        'fallback_label' => [
            'uitype' => 1001, 'label' => 'Offline Fallback Label', 'default' => '', 'max_length' => 120,
        ],
        'fallback_releases_url' => [
            'uitype' => 1009, 'label' => 'Offline Fallback URL', 'default' => '',
        ],
        'cli_template' => [
            'uitype' => 1001, 'label' => 'CLI Download Snippet Template', 'default' => '', 'max_length' => 255,
        ],
    ],
];
