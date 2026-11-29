<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative installation configuration for CRM (Tier 3).
 *
 * @return array<string, mixed>
 */
return [
    'id'             => 3,
    'name'           => 'crm',
    'label'          => 'SaaS CRM',
    'display_name'   => 'CRM',
    'icon'           => 'bi bi-building',
    'route'          => '/crm',
    'prefix'         => 'c_',
    'aliases'        => ['user', 'client'],
    'capabilities'   => ['workload', 'crm', 'sales', 'dav', 'impersonation_target'],
    'description'    => 'End-User SaaS CRM Business Application: sales, operations, and inventory',
    'users_table'    => 'c_mod_users_records',
    'users_module'   => 'users',
    'session_table'  => 'c_mod_user_sessions',
    'session_cookie' => 'ammonly_crm_sess',
    'default_user'   => [
        'first_name' => 'CRM',
        'last_name'  => 'Manager',
        'title'      => 'CRM Operations Specialist',
        'color'      => 'indigo',
    ],
    'sql_dir'        => 'profiles/crm/sql',
    'seeds'          => [],
    'post_install'   => [
        \App\Core\Installer\PostInstall\CrmMailboxPostInstallHook::class,
        \App\Core\Installer\PostInstall\TierApiMethodsPostInstallHook::class,
        \App\Core\Installer\PostInstall\ProfilePermissionsPostInstallHook::class,
        \App\Core\Installer\PostInstall\BuiltInApiAccountsPostInstallHook::class,
        \App\Core\Installer\PostInstall\TierUiPluginsBaselineSeeder::class,
    ],
];
