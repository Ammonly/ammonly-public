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
    'preset'         => 'control_plane',
    'aliases'        => ['admin', 'platform'],
    'capabilities'   => ['control_plane', 'multi_tier_management', 'admin'],
    'modules_dir'    => '',
    'modules'        => [
        'about_libraries', 'about_licenses', 'about_requirements', 'account_lockouts',
        'automation_cron', 'automation_queue', 'categories', 'checklist', 'currencies',
        'dashboard', 'data_mapping', 'discounts', 'impersonation', 'integrations',
        'ksef_sync_logs', 'layout_widgets', 'logs_ai_chat', 'logs_api', 'logs_audit_actions',
        'logs_audit_create', 'logs_audit_delete', 'logs_audit_guest', 'logs_audit_read',
        'logs_audit_update', 'logs_auth', 'logs_cron', 'logs_sessions', 'mail_queue',
        'mail_reputation', 'mail_reputation_events', 'mail_servers', 'mail_smtp',
        'mail_templates', 'maps', 'notifications', 'pdf_templates', 'server_dns',
        'server_instances', 'settings_parameters', 'shop_categories', 'shop_inquiries', 'shop_pages',
        'shop_payment_methods', 'shop_shipping_methods', 'sso_providers', 'sync_monitor',
        'sync_profiles', 'system_access', 'system_actions', 'system_api', 'system_debugging',
        'system_fields', 'system_filters', 'system_languages', 'system_menu', 'system_modules',
        'system_picklists', 'system_prefixes', 'system_profiles', 'system_record_views',
        'system_relations_1m', 'system_relations_grid', 'system_relations_mm', 'system_sections',
        'system_sharing', 'system_structure', 'system_tags', 'system_uitypes', 'system_updates',
        'system_widgets', 'system_widgets_record', 'taxes', 'user_mailboxes',
        'user_password_resets', 'users', 'view_templates', 'workflows',
    ],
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
