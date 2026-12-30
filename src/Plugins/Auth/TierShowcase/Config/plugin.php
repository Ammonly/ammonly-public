<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Auth\TierShowcase\Presentation\Block\TierShowcasePluginBlock;

return [
    'key'              => 'tier_showcase',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace', 'cms'],
    'group'            => 'Auth',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Guest Login Tier Showcase',
    'summary'          => 'Built-in guest login workspace showcase panel.',
    'icon'             => 'bi bi-window-sidebar',
    'block_class'      => TierShowcasePluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Workspace\\Start\\Users\\Presentation\\Block\\TierShowcasePluginBlock',
        'App\\Modules\\User\\Presentation\\Block\\TierShowcasePluginBlock',
    ],
    'variants'         => ['default', 'compact'],
    'default_chrome'   => 'raw',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => ['theme'], 'tags' => []],
    'parameters'       => [],
];
