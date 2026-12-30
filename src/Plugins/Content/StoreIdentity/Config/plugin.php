<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Content\StoreIdentity\Presentation\Block\StoreIdentityWidgetBlock;

return [
    'key'              => 'store_identity',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['cms'],
    'group'            => 'Content',
    'plugin_type'      => 'content',
    'editor_archetype' => 'dynamic_config',
    'label'            => 'Store Legal & Seller Identity',
    'summary'          => 'Displays seller legal identity, address, Tax ID, and contact data from Settings.',
    'icon'             => 'bi bi-building-check',
    'block_class'      => StoreIdentityWidgetBlock::class,
    'class_aliases'    => [
        'App\\Core\\Content\\Settings\\Presentation\\Block\\StoreIdentityWidgetBlock',
        'App\\Modules\\Cms\\Presentation\\Block\\StoreIdentityWidgetBlock',
    ],
    'shortcode'        => ['enabled' => true],
    'variants'         => StoreIdentityWidgetBlock::SUPPORTED_VARIANTS,
    'default_chrome'   => 'none',
    'source_url'       => '/settings/parameters',
    'source_label'     => 'Edit Store Settings',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['locale'], 'tags' => []],
    'parameters'       => [],
];
