<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Forms\Newsletter\Presentation\Block\NewsletterPluginBlock;

return [
    'key'              => 'newsletter',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Forms',
    'plugin_type'      => 'form',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'GDPR Newsletter Subscription',
    'summary'          => 'GDPR double-opt-in newsletter subscription widget connected to Shop Newsletter.',
    'icon'             => 'bi bi-envelope-paper-heart',
    'block_class'      => NewsletterPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Forms\\Presentation\\Block\\NewsletterPluginBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\NewsletterPluginBlock',
    ],
    'shortcode'        => [
        'enabled' => true,
        'aliases' => ['newsletter_form'],
    ],
    'variants'         => NewsletterPluginBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'source_url'       => '/settings/parameters',
    'source_label'     => 'Configure Newsletter',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'parameters'       => [
        'campaign_names' => [
            'uitype' => 1001, 'label' => 'Public Campaign Names (CSV)', 'default' => 'Store News', 'max_length' => 255,
        ],
        'form_fields' => [
            'uitype' => 1001, 'label' => 'Contact Field Spec', 'default' => '', 'max_length' => 255,
        ],
        'consents' => [
            'uitype' => 8002, 'label' => 'GDPR Consents (Campaign, Purpose & Clause)', 'default' => [],
        ],
    ],
];
