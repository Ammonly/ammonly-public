<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Shell\BrandIdentity\Presentation\Block\BrandIdentityPluginBlock;

return [
    'key'              => 'brand_identity',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace', 'cms'],
    'group'            => 'Shell',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Application Brand Identity & Logo',
    'summary'          => 'Application brand identity and logo sourced from System Parameters.',
    'icon'             => 'bi bi-award',
    'block_class'      => BrandIdentityPluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Panel\\System\\ViewTemplates\\Presentation\\Block\\BrandIdentityPluginBlock',
        'App\\Modules\\Admin\\ViewTemplates\\Presentation\\Block\\BrandIdentityPluginBlock',
    ],
    'variants'         => ['default', 'compact_icon', 'logo_only', 'horizontal_bar'],
    'default_chrome'   => 'raw',
    'source_url'       => '/settings/parameters',
    'source_label'     => 'Edit Brand Settings',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['theme'], 'tags' => []],
    'parameters'       => [],
];
