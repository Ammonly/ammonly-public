<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Content\PrivacyRetentionMatrix\Presentation\Block\PrivacyRetentionMatrixPluginBlock;

return [
    'key'              => 'privacy_retention_matrix',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Content',
    'plugin_type'      => 'content',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'GDPR Privacy Retention Matrix',
    'summary'          => 'Automated GDPR retention schedule table derived from Shop configuration.',
    'icon'             => 'bi bi-shield-check',
    'block_class'      => PrivacyRetentionMatrixPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\PrivacyRetentionMatrixPluginBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\PrivacyRetentionMatrixPluginBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => ['default'],
    'default_chrome'   => 'none',
    'source_url'       => '/settings/parameters',
    'source_label'     => 'Configure Retention Policy',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'parameters'       => [],
];
