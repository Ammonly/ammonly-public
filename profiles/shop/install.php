<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Declarative installation configuration for Shop (Tier 4).
 *
 * @return array<string, mixed>
 */
return [
    'id'             => 4,
    'name'           => 'shop',
    'label'          => 'Storefront & E-commerce',
    'display_name'   => 'Shop',
    'icon'           => 'bi bi-shop',
    'route'          => '/shop',
    'prefix'         => 's_',
    'preset'         => 'storefront',
    'aliases'        => ['store', 'ecommerce'],
    'capabilities'   => ['workload', 'shop', 'storefront'],
    'modules_dir'    => '',
    'modules'        => [
        'categories', 'dashboard', 'mail_reputation', 'mail_reputation_events', 'notifications',
        'shop_banners', 'shop_cart', 'shop_catalog',
        'shop_categories', 'shop_checkout', 'shop_companies', 'shop_complaints', 'shop_contacts',
        'shop_digital_deliveries', 'shop_inquiries', 'shop_invoices', 'shop_leads',
        'shop_newsletter', 'shop_orders', 'shop_pages', 'shop_products', 'shop_quotes',
        'shop_returns', 'shop_reviews', 'shop_services', 'shop_settings', 'shop_tickets',
    ],
    'description'    => 'Online E-commerce Storefront: catalog, cart, checkout, B2B/B2C purchasing',
    'users_table'    => 's_mod_users_records',
    'users_module'   => 'users',
    'session_table'  => 's_mod_user_sessions',
    'session_cookie' => 'ammonly_shop_sess',
    'default_user'   => [
        'first_name' => 'Shop',
        'last_name'  => 'Manager',
        'title'      => 'Storefront Operations Specialist',
        'color'      => 'teal',
    ],
    'sql_dir'        => 'profiles/shop/sql',
    'seeds'          => [],
    'post_install'   => [
        \App\Core\Installer\PostInstall\TierApiMethodsPostInstallHook::class,
        \App\Core\Installer\PostInstall\ProfilePermissionsPostInstallHook::class,
        \App\Core\Installer\PostInstall\StorefrontBaselinePostInstallHook::class,
        \App\Core\Installer\PostInstall\BuiltInApiAccountsPostInstallHook::class,
        \App\Core\Installer\PostInstall\TierUiPluginsBaselineSeeder::class,
    ],
];
