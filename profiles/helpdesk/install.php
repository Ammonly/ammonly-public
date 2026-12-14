<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative installation configuration for Helpdesk (Tier 2).
 *
 * @return array<string, mixed>
 */
return [
    'id'             => 2,
    'name'           => 'helpdesk',
    'label'          => 'Customer Helpdesk',
    'display_name'   => 'Helpdesk',
    'icon'           => 'bi bi-headset',
    'route'          => '/helpdesk',
    'prefix'         => 'h_',
    'preset'         => 'workload',
    'aliases'        => ['tenant'],
    'capabilities'   => ['workload', 'helpdesk', 'tickets', 'support', 'company_isolation'],
    'modules_dir'    => '',
    'modules'        => [
        'categories', 'comments', 'companies', 'contracts', 'dashboard', 'documents',
        'emails', 'invoices', 'knowledge_base', 'mail_reputation', 'mail_reputation_events',
        'notifications', 'process_targets', 'sold_items', 'tickets', 'work_time',
    ],
    'description'    => 'Customer Service & Helpdesk Portal: ticketing, communication, and support',
    'users_table'    => 'h_mod_users_records',
    'users_module'   => 'users',
    'session_table'  => 'h_mod_user_sessions',
    'session_cookie' => 'ammonly_helpdesk_sess',
    'default_user'   => [
        'first_name' => 'Helpdesk',
        'last_name'  => 'Specialist',
        'title'      => 'Customer Service Agent',
        'color'      => 'purple',
    ],
    'sql_dir'        => 'profiles/helpdesk/sql',
    'seeds'          => [],
    'post_install'   => [
        \App\Core\Installer\PostInstall\TierApiMethodsPostInstallHook::class,
        \App\Core\Installer\PostInstall\ProfilePermissionsPostInstallHook::class,
        \App\Core\Installer\PostInstall\BuiltInApiAccountsPostInstallHook::class,
        \App\Core\Installer\PostInstall\TierUiPluginsBaselineSeeder::class,
    ],
];
