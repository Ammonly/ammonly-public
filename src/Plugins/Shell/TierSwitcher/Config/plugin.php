<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Shell\TierSwitcher\Presentation\Block\TierSwitcherPluginBlock;

return [
    'key'              => 'tier_switcher',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace', 'cms'],
    'group'            => 'Shell',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Tier Context Switcher',
    'summary'          => 'Built-in Panel/Workspace/CMS tier context switcher.',
    'icon'             => 'bi bi-layers',
    'block_class'      => TierSwitcherPluginBlock::class,
    'class_aliases'    => [
        'App\\Core\\Tier\\Presentation\\Block\\TierSwitcherPluginBlock',
    ],
    'variants'         => ['default', 'compact', 'segmented_pills', 'portal_launcher'],
    'default_chrome'   => 'raw',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'allowed_tiers' => ['uitype' => 1001, 'label' => 'Allowed Tiers (comma-separated)', 'default' => ''],
        'mode'          => [
            'uitype'  => 6001,
            'label'   => 'Switcher Mode',
            'default' => 'dropdown',
            'options' => ['dropdown' => 'Admin Context Dropdown', 'portal_launcher' => 'Portal Navigation Links'],
        ],
    ],
];
