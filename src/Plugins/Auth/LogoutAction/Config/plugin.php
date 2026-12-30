<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Auth\LogoutAction\Presentation\Block\LogoutActionPluginBlock;

return [
    'key'              => 'logout_action',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace', 'cms'],
    'group'            => 'Auth',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Sign Out Action Button',
    'summary'          => 'Built-in secure CSRF-protected sign-out button.',
    'icon'             => 'bi bi-box-arrow-right',
    'block_class'      => LogoutActionPluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Workspace\\Start\\Users\\Presentation\\Block\\LogoutActionPluginBlock',
        'App\\Modules\\User\\Presentation\\Block\\LogoutActionPluginBlock',
    ],
    'variants'         => ['default', 'labeled'],
    'default_chrome'   => 'raw',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'label' => ['uitype' => 1001, 'label' => 'Button Label Override', 'default' => '', 'max_length' => 64],
    ],
];
