<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Navigation\MobileBottomNav\Presentation\Block\MobileBottomNavPluginBlock;

return [
    'key'              => 'mobile_bottom_nav',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace'],
    'group'            => 'Navigation',
    'plugin_type'      => 'navigation',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Mobile Bottom Navigation Dock',
    'summary'          => 'Built-in responsive mobile bottom navigation dock.',
    'icon'             => 'bi bi-phone',
    'block_class'      => MobileBottomNavPluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Panel\\System\\Menu\\Presentation\\Block\\MobileBottomNavPluginBlock',
        'App\\Modules\\Menu\\Presentation\\Block\\MobileBottomNavPluginBlock',
    ],
    'variants'         => ['default', 'compact'],
    'default_chrome'   => 'raw',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [],
];
