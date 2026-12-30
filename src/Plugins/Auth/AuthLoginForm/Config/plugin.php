<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Plugins\Auth\AuthLoginForm\Presentation\Block\AuthLoginFormPluginBlock;

return [
    'key'              => 'auth_login_form',
    'origin'           => 'core',
    'version'          => '1.0.0',
    'profiles'         => ['panel', 'workspace', 'cms'],
    'group'            => 'Auth',
    'plugin_type'      => 'ui_plugin',
    'editor_archetype' => 'system_fixed',
    'label'            => 'Authentication Sign-In Form',
    'summary'          => 'Built-in authentication sign-in form with MFA and SSO.',
    'icon'             => 'bi bi-shield-lock',
    'block_class'      => AuthLoginFormPluginBlock::class,
    'class_aliases'    => [
        'App\\Modules\\Workspace\\Start\\Users\\Presentation\\Block\\AuthLoginFormPluginBlock',
        'App\\Modules\\User\\Presentation\\Block\\AuthLoginFormPluginBlock',
    ],
    'variants'         => ['default', 'card', 'minimal'],
    'default_chrome'   => 'raw',
    'cache'            => ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []],
    'parameters'       => [
        'wrap_in_card' => ['uitype' => 5001, 'label' => 'Wrap Form in Card', 'default' => false],
    ],
];
