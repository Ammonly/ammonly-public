<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Forms\ContactForm\Presentation\Block\ContactFormPluginBlock;

return [
    'key'              => 'contact_form',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Forms',
    'plugin_type'      => 'form',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Customer Contact Form',
    'summary'          => 'Interactive customer contact form with anti-spam protection.',
    'icon'             => 'bi bi-chat-square-text',
    'block_class'      => ContactFormPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Forms\\Presentation\\Block\\ContactFormPluginBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\ContactFormPluginBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => ContactFormPluginBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'source_url'       => '/settings/parameters',
    'source_label'     => 'Configure Contact Details',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'parameters'       => [],
];
