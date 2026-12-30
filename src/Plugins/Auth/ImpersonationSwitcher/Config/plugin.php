<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Auth\ImpersonationSwitcher\Presentation\Block\ImpersonationSwitcherPluginBlock;

return [
    'key'              => 'impersonation_switcher',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace'],
    'group'            => 'Auth',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'User Impersonation Switcher',
    'summary'          => 'Built-in administrator user impersonation switcher.',
    'icon'             => 'bi bi-person-check',
    'block_class'      => ImpersonationSwitcherPluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Workspace\\Start\\Users\\Presentation\\Block\\ImpersonationSwitcherPluginBlock',
        'App\\Modules\\User\\Presentation\\Block\\ImpersonationSwitcherPluginBlock',
    ],
    'variants'         => ['default', 'pill'],
    'default_chrome'   => 'raw',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [],
];
