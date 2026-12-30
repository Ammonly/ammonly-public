<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\PostInstall\BuiltInApiAccountsPostInstallHook;
use App\Core\Installer\PostInstall\CmsBaselinePostInstallHook;
use App\Core\Installer\PostInstall\ProfilePermissionsPostInstallHook;
use App\Core\Installer\PostInstall\TierApiMethodsPostInstallHook;
use App\Core\Installer\PostInstall\TierUiPluginsBaselineSeeder;
use App\Core\Installer\PostInstall\WorkspaceMailboxPostInstallHook;

/**
 * Single declarative registry of architectural tiers (`INT UNSIGNED` `id >= 1`).
 *
 * Adding any custom tier (`id = 4, 10, 100, 10000+`) requires only adding an entry to this array.
 * Operational `modules` are discovered dynamically by `TierRegistry` from
 * `src/Modules/<Tier>/<Pack>/<Module>/Config/module.php` and `<sql_dir>/05*.sql`, merged with `shared_modules`.
 *
 * @return array<string, array<string, mixed>>
 */
return [
    'panel' => [
        'id'             => 1,
        'name'           => 'panel',
        'label'          => 'Management Panel',
        'display_name'   => 'Panel',
        'icon'           => 'bi bi-hdd-rack',
        'route'          => '/panel',
        'prefix'         => 't1_',
        'preset'         => 'control_plane',
        'residency_mode' => 'control_plane',
        'aliases'        => [],
        'capabilities'   => ['control_plane', 'multi_tier_management'],
        'modules_dir'    => '',
        'shared_modules' => [
            'cms_categories', 'cms_inquiries', 'cms_pages', 'cms_payment_methods', 'cms_shipping_methods',
        ],
        'description'    => 'Global Panel Management Console: administration, identity, and topology',
        'users_module'   => 'users',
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
            TierApiMethodsPostInstallHook::class,
            ProfilePermissionsPostInstallHook::class,
            BuiltInApiAccountsPostInstallHook::class,
            TierUiPluginsBaselineSeeder::class,
        ],
    ],
    'workspace' => [
        'id'             => 2,
        'name'           => 'workspace',
        'label'          => 'Operational Workspace',
        'display_name'   => 'Workspace',
        'icon'           => 'bi bi-building',
        'route'          => '/workspace',
        'prefix'         => 't2_',
        'preset'         => 'workload',
        'residency_mode' => 'persistent',
        'aliases'        => [],
        'capabilities'   => [
            'workload', 'workspace', 'sales', 'commerce_catalog', 'sales_conversions', 'dav', 'impersonation_target',
        ],
        'modules_dir'    => '',
        'shared_modules' => ['categories', 'maps', 'notifications', 'user_mailboxes'],
        'description'    => 'Operational Workspace Business Application: sales, projects, support, and line items',
        'users_module'   => 'users',
        'session_cookie' => 'ammonly_workspace_sess',
        'default_user'   => [
            'first_name' => 'Workspace',
            'last_name'  => 'Manager',
            'title'      => 'Workspace Operations Specialist',
            'color'      => 'indigo',
        ],
        'sql_dir'        => 'profiles/workspace/sql',
        'seeds'          => [],
        'post_install'   => [
            WorkspaceMailboxPostInstallHook::class,
            TierApiMethodsPostInstallHook::class,
            ProfilePermissionsPostInstallHook::class,
            BuiltInApiAccountsPostInstallHook::class,
            TierUiPluginsBaselineSeeder::class,
        ],
    ],
    'cms' => [
        'id'             => 3,
        'name'           => 'cms',
        'label'          => 'CMS & E-Commerce',
        'display_name'   => 'CMS',
        'icon'           => 'bi bi-shop',
        'route'          => '/cms',
        'prefix'         => 't3_',
        'preset'         => 'cms',
        'residency_mode' => 'on_demand',
        'aliases'        => [],
        'capabilities'   => [
            'workload', 'cms', 'guest_access', 'public_registration', 'content_publishing',
            'commerce_storefront', 'b2b_commerce', 'self_service_portal', 'shared_grants',
        ],
        'modules_dir'    => '',
        'shared_modules' => ['categories', 'notifications'],
        'description'    => 'Public CMS & E-Commerce Application: pages, catalog, cart, checkout, and B2B/B2C',
        'users_module'   => 'users',
        'session_cookie' => 'ammonly_cms_sess',
        'default_user'   => [
            'first_name' => 'CMS',
            'last_name'  => 'Manager',
            'title'      => 'CMS Operations Specialist',
            'color'      => 'teal',
        ],
        'sql_dir'        => 'profiles/cms/sql',
        'seeds'          => [],
        'post_install'   => [
            TierApiMethodsPostInstallHook::class,
            ProfilePermissionsPostInstallHook::class,
            CmsBaselinePostInstallHook::class,
            BuiltInApiAccountsPostInstallHook::class,
            TierUiPluginsBaselineSeeder::class,
        ],
    ],
];
