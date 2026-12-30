<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Seo\GoogleTag\Presentation\Block\GoogleTagPluginBlock;

return [
    'key'              => 'google_tag',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace', 'cms'],
    'group'            => 'Seo',
    'plugin_type'      => 'seo',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Google Tag & Tag Manager',
    'summary'          =>
        'Injects Google Tag Manager (GTM-*) or Google Tag (G-* / GT-* / AW-*) into <head> with CSP & Consent Mode.',
    'icon'             => 'bi bi-google',
    'block_class'      => GoogleTagPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Analytics\\Presentation\\Block\\GoogleTagPluginBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\GoogleTagPluginBlock',
    ],
    'variants'         => ['default'],
    'default_chrome'   => 'raw',
    'source_url'       => '/settings/parameters',
    'source_label'     => 'Edit Store Settings',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'tag_id' => [
            'uitype'      => 1001,
            'label'       => 'Google Tag / Container ID',
            'default'     => '',
            'max_length'  => 64,
            'placeholder' => 'GTM-XXXXXXX or G-XXXXXXXXXX',
        ],
        'loader_mode' => [
            'uitype'  => 6001,
            'label'   => 'Tag Loader Mode',
            'default' => 'auto',
            'options' => ['auto' => 'Auto', 'gtm' => 'Google Tag Manager', 'gtag' => 'Google Tag (gtag.js)'],
        ],
        'consent_mode' => [
            'uitype'  => 5001,
            'label'   => 'Google Consent Mode v2 (GDPR Denied Default)',
            'default' => 1,
        ],
        'render_noscript' => [
            'uitype'  => 5001,
            'label'   => 'Render GTM <noscript> in <body>',
            'default' => 1,
        ],
        'data_layer_name' => [
            'uitype'      => 1001,
            'label'       => 'Custom dataLayer Name',
            'default'     => 'dataLayer',
            'max_length'  => 64,
            'placeholder' => 'dataLayer',
        ],
        'integration_id' => [
            'uitype'  => 2001,
            'label'   => 'Override Integration ID (#80 Integrations)',
            'default' => 0,
            'min'     => 0,
        ],
    ],
];
