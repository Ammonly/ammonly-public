<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative installation configuration for Panel (Tier 1).
 *
 * @return array<string, mixed>
 */
return [
    'id'             => 1,
    'name'           => 'panel',
    'label'          => 'Management Panel',
    'display_name'   => 'Panel',
    'icon'           => 'bi bi-hdd-rack',
    'route'          => '/panel',
    'prefix'         => 'p_',
    'aliases'        => ['admin', 'platform'],
    'capabilities'   => ['control_plane', 'admin'],
    'description'    => 'Global Panel Management Console: administration, identity, and topology',
    'users_table'    => 'p_mod_users_records',
    'users_module'   => 'users',
    'session_table'  => 'p_mod_user_sessions',
    'session_cookie' => 'ammonly_panel_sess',
    'default_user'   => [
        'first_name' => 'Panel',
        'last_name'  => 'Administrator',
        'title'      => 'Panel Administrator',
        'color'      => 'primary',
    ],
    'sql_dir'        => 'profiles/panel/sql',
    'seeds'          => [],
    'post_install'   => [
        \App\Core\Installer\PostInstall\TierApiMethodsPostInstallHook::class,
        \App\Core\Installer\PostInstall\ProfilePermissionsPostInstallHook::class,
        \App\Core\Installer\PostInstall\BuiltInApiAccountsPostInstallHook::class,
        \App\Core\Installer\PostInstall\TierUiPluginsBaselineSeeder::class,
    ],
];
