<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Auth\UserProfileLauncher\Presentation\Block\UserProfileLauncherPluginBlock;

return [
    'key'              => 'user_profile_launcher',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace'],
    'group'            => 'Auth',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'User Profile Launcher',
    'summary'          => 'Built-in user avatar and profile menu launcher.',
    'icon'             => 'bi bi-person-badge',
    'block_class'      => UserProfileLauncherPluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Workspace\\Start\\Users\\Presentation\\Block\\UserProfileLauncherPluginBlock',
        'App\\Modules\\User\\Presentation\\Block\\UserProfileLauncherPluginBlock',
    ],
    'variants'         => ['default', 'avatar_pill', 'labeled'],
    'default_chrome'   => 'raw',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [],
];
