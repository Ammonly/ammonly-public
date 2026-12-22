<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Tier\Domain\Model\TierDescriptor;

/**
 * Pure Domain Registry auto-discovering core and extension architectural tier descriptors.
 */
final class TierRegistry implements ResettableCacheInterface
{
    private static ?string $configuredRootDir = null;

    /** @var array<string, array<string, TierDescriptor>> */
    private static array $descriptorsByRoot = [];

    public static function resetMemoryState(): void { self::$descriptorsByRoot = []; }

    /** Overrides the active workspace root directory (for isolated tests and CLI runners). */
    public static function setRootDir(?string $rootDir): void
    {
        RuntimeMemoryRegistry::register(self::class);
        self::$configuredRootDir = ($rootDir !== null && trim($rootDir) !== '')
            ? rtrim(str_replace('\\', '/', $rootDir), '/')
            : null;
        self::$descriptorsByRoot = [];
    }

    public static function getRootDir(?string $explicitRootDir = null): string
    {
        if ($explicitRootDir !== null && trim($explicitRootDir) !== '') {
            return rtrim(str_replace('\\', '/', $explicitRootDir), '/');
        }
        if (self::$configuredRootDir !== null && is_dir(self::$configuredRootDir)) {
            return self::$configuredRootDir;
        }

        return rtrim(str_replace('\\', '/', dirname(__DIR__, 5)), '/');
    }

    /**
     * Returns all discovered tier descriptors (core + extension tiers), keyed by tier slug and sorted by ID.
     *
     * @return array<string, TierDescriptor>
     */
    public static function all(?string $rootDir = null): array
    {
        $root = self::getRootDir($rootDir);
        if (isset(self::$descriptorsByRoot[$root])) {
            return self::$descriptorsByRoot[$root];
        }

        RuntimeMemoryRegistry::register(self::class);
        $baseline = self::baselineCoreDescriptors();
        $coreReservedNames = TierDescriptorValidator::collectReservedCoreNames($baseline);
        $discovered = $baseline;
        foreach (self::collectManifestFiles($root) as $manifestFile) {
            $loaded = self::loadManifestArray($manifestFile);
            if ($loaded !== null) {
                $merged = self::inheritBaselineDefaultsIfOmitted($loaded, $baseline);
                $desc = TierDescriptor::fromManifestArray($merged, $manifestFile, $root);
                TierDescriptorValidator::assertValidExtensionIdentity($desc, $loaded, $coreReservedNames);
                $discovered[$desc->name] = $desc;
            }
        }
        TierDescriptorValidator::assertNoCollisions($discovered);

        uasort($discovered, static fn(TierDescriptor $a, TierDescriptor $b): int => $a->id <=> $b->id);
        self::$descriptorsByRoot[$root] = $discovered;

        return $discovered;
    }

    /**
     * Discovers only manifests physically present under `$rootDir` (`profiles/<tier>/install.php`
     * and `extensions/<ext>/tiers/<tier>/install.php`), without synthesizing absent core directories.
     *
     * @return array<string, TierDescriptor>
     */
    public static function discoverPhysical(string $rootDir): array
    {
        $root = self::getRootDir($rootDir);
        $coreReservedNames = TierDescriptorValidator::collectReservedCoreNames(self::baselineCoreDescriptors());
        $discovered = [];
        foreach (self::collectManifestFiles($root) as $manifestFile) {
            $loaded = self::loadManifestArray($manifestFile);
            if ($loaded !== null) {
                $desc = TierDescriptor::fromManifestArray($loaded, $manifestFile, $root);
                TierDescriptorValidator::assertValidExtensionIdentity($desc, $loaded, $coreReservedNames);
                $discovered[$desc->name] = $desc;
            }
        }
        TierDescriptorValidator::assertNoCollisions($discovered);

        uasort($discovered, static fn(TierDescriptor $a, TierDescriptor $b): int => $a->id <=> $b->id);

        return $discovered;
    }

    public static function descriptor(string $tierName, ?string $rootDir = null): ?TierDescriptor
    {
        $clean = strtolower(trim($tierName));
        if ($clean === '') {
            return null;
        }

        $all = self::all($rootDir);
        $matched = $all[$clean] ?? null;
        if ($matched === null) {
            foreach ($all as $desc) {
                if (in_array($clean, $desc->aliases, true)) {
                    $matched = $desc;
                    break;
                }
            }
        }

        return $matched;
    }

    public static function findByPrefix(string $prefix, ?string $rootDir = null): ?TierDescriptor
    {
        $trimmed = strtolower(trim($prefix));
        if ($trimmed === '') {
            return null;
        }
        $normalized = rtrim($trimmed, '_') . '_';

        foreach (self::all($rootDir) as $desc) {
            if ($desc->prefix === $normalized) {
                return $desc;
            }
        }

        return null;
    }

    public static function findById(int $id, ?string $rootDir = null): ?TierDescriptor
    {
        foreach (self::all($rootDir) as $desc) {
            if ($desc->id === $id) {
                return $desc;
            }
        }

        return null;
    }

    /** @return list<string> Canonical table prefixes across all registered tiers. */
    public static function prefixes(?string $rootDir = null): array
    {
        return array_values(array_unique(array_map(
            static fn(TierDescriptor $d): string => $d->prefix,
            array_values(self::all($rootDir))
        )));
    }

    /** @return list<string> Canonical table prefixes strictly for non-Panel workload tiers. */
    public static function workloadPrefixes(?string $rootDir = null): array
    {
        return array_keys(self::workloadPrefixIdMap($rootDir));
    }

    /** Resolves the primary control-plane tier descriptor dynamically by capability (never hardcoded slug). */
    public static function controlPlaneDescriptor(?string $rootDir = null): ?TierDescriptor
    {
        $all = self::all($rootDir);
        foreach ($all as $desc) {
            if ($desc->hasCapability('control_plane') || $desc->preset === 'control_plane') {
                return $desc;
            }
        }

        return $all !== [] ? reset($all) : null;
    }

    /** @return array<string, int> Map of workload tier table prefix => numeric tier ID (excluding control-plane). */
    public static function workloadPrefixIdMap(?string $rootDir = null): array
    {
        $map = [];
        foreach (self::all($rootDir) as $desc) {
            if (!$desc->hasCapability('control_plane') && $desc->preset !== 'control_plane') {
                $map[$desc->prefix] = $desc->id;
            }
        }

        return $map;
    }

    /** @return list<string> Canonical tier slugs across all registered tiers. */
    public static function names(?string $rootDir = null): array
    {
        return array_keys(self::all($rootDir));
    }

    public static function isValidPrefix(string $prefix, ?string $rootDir = null): bool
    {
        return in_array($prefix, self::prefixes($rootDir), true);
    }

    public static function extractTablePrefix(string $tableName, ?string $rootDir = null): ?string
    {
        $lower = strtolower(trim($tableName));
        foreach ($lower !== '' ? self::prefixes($rootDir) : [] as $prefix) {
            if (str_starts_with($lower, $prefix)) {
                return $prefix;
            }
        }

        return null;
    }

    public static function replaceTablePrefix(string $tableName, string $targetPrefix, ?string $rootDir = null): string
    {
        $found = self::extractTablePrefix($tableName, $rootDir);

        return $found !== null ? $targetPrefix . substr($tableName, strlen($found)) : $tableName;
    }

    /** @return list<string> Dedicated tier `Modules/` directories across discovered tiers. */
    public static function extensionTierModuleDirs(?string $rootDir = null, ?string $onlyTier = null): array
    {
        $root = self::getRootDir($rootDir);
        $target = $onlyTier !== null ? strtolower(trim($onlyTier)) : null;
        $dirs = [];
        foreach (self::all($root) as $desc) {
            if ($desc->modulesDir === null || ($target !== null && $desc->name !== $target)) {
                continue;
            }
            $abs = str_starts_with($desc->modulesDir, '/') || preg_match('/^[a-zA-Z]:\//', $desc->modulesDir) === 1
                ? $desc->modulesDir
                : $root . '/' . ltrim($desc->modulesDir, '/');
            if (is_dir($abs)) {
                $dirs[] = $abs;
            }
        }

        return array_values(array_unique($dirs));
    }

    /** Checks whether `$moduleName` is physically declared under the given tier's dedicated `Modules/` directory. */
    public static function ownsTierModule(string $tierName, string $moduleName, ?string $rootDir = null): bool
    {
        $cleanMod = strtolower(trim($moduleName));
        foreach ($cleanMod !== '' ? self::extensionTierModuleDirs($rootDir, $tierName) : [] as $modsDir) {
            foreach ([$modsDir . '/*/*/Config/module.php', $modsDir . '/*/Config/module.php'] as $pattern) {
                foreach (glob($pattern) ?: [] as $manifestFile) {
                    $loaded = self::loadManifestArray($manifestFile);
                    if (is_array($loaded) && strtolower(trim((string) ($loaded['name'] ?? ''))) === $cleanMod) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed>          $loaded
     * @param array<string, TierDescriptor> $baseline
     * @return array<string, mixed>
     */
    private static function inheritBaselineDefaultsIfOmitted(array $loaded, array $baseline): array
    {
        $base = $baseline[strtolower(trim((string) ($loaded['name'] ?? '')))] ?? null;
        if ($base !== null) {
            $loaded['modules'] ??= $base->modules;
            $loaded['capabilities'] ??= $base->capabilities;
        }

        return $loaded;
    }

    /** @return list<string> */
    private static function collectManifestFiles(string $root): array
    {
        $files = [];
        foreach ([$root . '/profiles/*/install.php', $root . '/extensions/*/tiers/*/install.php'] as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                if (is_file($file) && !is_link($file)) {
                    $files[] = str_replace('\\', '/', $file);
                }
            }
        }
        sort($files);

        return $files;
    }

    /** @return array<string, mixed>|null */
    private static function loadManifestArray(string $filePath): ?array
    {
        $loaded = (static fn(string $f): mixed => include $f)($filePath);

        return is_array($loaded) ? $loaded : null;
    }

    /**
     * Built-in baseline definitions ensuring core tiers remain resolvable even in synthetic temp directories.
     *
     * @return array<string, TierDescriptor>
     */
    private static function baselineCoreDescriptors(): array
    {
        return [
            'panel' => TierDescriptor::fromManifestArray([
                'id' => 1, 'name' => 'panel', 'label' => 'Management Panel', 'display_name' => 'Panel',
                'prefix' => 'p_', 'preset' => 'control_plane', 'icon' => 'bi bi-hdd-rack', 'route' => '/panel',
                'aliases' => ['admin', 'platform'],
                'capabilities' => ['control_plane', 'multi_tier_management', 'admin'],
                'modules' => [
                    'about_libraries', 'about_licenses', 'about_requirements', 'account_lockouts', 'automation_cron',
                    'automation_queue', 'categories', 'checklist', 'currencies', 'dashboard', 'data_mapping',
                    'discounts', 'impersonation', 'integrations', 'ksef_sync_logs', 'layout_widgets', 'logs_ai_chat',
                    'logs_api', 'logs_audit_actions', 'logs_audit_create', 'logs_audit_delete', 'logs_audit_guest',
                    'logs_audit_read', 'logs_audit_update', 'logs_auth', 'logs_cron', 'logs_sessions', 'mail_queue',
                    'mail_reputation', 'mail_reputation_events', 'mail_servers', 'mail_smtp', 'mail_templates',
                    'maps', 'notifications', 'pdf_templates', 'server_dns', 'server_instances', 'settings_parameters',
                    'shop_categories', 'shop_inquiries', 'shop_pages', 'shop_payment_methods', 'shop_shipping_methods',
                    'sso_providers',
                    'sync_monitor', 'sync_profiles', 'system_access', 'system_actions', 'system_api',
                    'system_debugging', 'system_fields', 'system_filters', 'system_languages', 'system_menu',
                    'system_modules', 'system_picklists', 'system_prefixes', 'system_profiles', 'system_record_views',
                    'system_relations_1m', 'system_relations_grid', 'system_relations_mm', 'system_sections',
                    'system_sharing', 'system_structure', 'system_tags', 'system_uitypes', 'system_updates',
                    'system_widgets', 'taxes', 'user_mailboxes', 'user_password_resets',
                    'users', 'view_templates', 'workflows',
                ],
                'description' => 'Global Panel Management Console: administration, identity, and topology',
            ]),
            'helpdesk' => TierDescriptor::fromManifestArray([
                'id' => 2, 'name' => 'helpdesk', 'label' => 'Customer Helpdesk', 'display_name' => 'Helpdesk',
                'prefix' => 'h_', 'preset' => 'workload', 'icon' => 'bi bi-headset', 'route' => '/helpdesk',
                'aliases' => ['tenant'],
                'capabilities' => ['workload', 'helpdesk', 'tickets', 'support', 'company_isolation'],
                'modules' => [
                    'categories', 'comments', 'companies', 'contracts', 'dashboard', 'documents', 'emails',
                    'invoices', 'knowledge_base', 'mail_reputation', 'mail_reputation_events',
                    'notifications', 'process_targets', 'sold_items', 'tickets', 'work_time',
                ],
                'description' => 'Customer Service & Helpdesk Portal: ticketing, communication, and support',
            ]),
            'crm' => TierDescriptor::fromManifestArray([
                'id' => 3, 'name' => 'crm', 'label' => 'SaaS CRM', 'display_name' => 'CRM',
                'prefix' => 'c_', 'preset' => 'workload', 'icon' => 'bi bi-building', 'route' => '/crm',
                'aliases' => ['user', 'client'],
                'capabilities' => [
                    'workload', 'crm', 'sales', 'commerce_catalog', 'sales_conversions', 'dav', 'impersonation_target',
                ],
                'modules' => [
                    'bank_accounts', 'calendar', 'carts', 'categories', 'comments', 'companies', 'contacts',
                    'contracts', 'cost_invoices', 'dashboard', 'dav', 'digitals', 'documents', 'emails', 'inquiries',
                    'inventory', 'invoice_payments', 'invoices', 'knowledge_base', 'mail_reputation',
                    'mail_reputation_events', 'maps', 'newsletter', 'notifications', 'opportunities', 'orders',
                    'partners', 'pricing_lookup', 'process_targets', 'products', 'proforma_invoices', 'project_stages',
                    'project_tasks', 'projects', 'quotes', 'reviews', 'services', 'sold_items', 'suppliers', 'tickets',
                    'user_mailboxes', 'webmail', 'work_time',
                ],
                'description' => 'End-User SaaS CRM Business Application: sales, operations, and inventory',
            ]),
            'shop' => TierDescriptor::fromManifestArray([
                'id' => 4, 'name' => 'shop', 'label' => 'Storefront & E-commerce', 'display_name' => 'Shop',
                'prefix' => 's_', 'preset' => 'storefront', 'icon' => 'bi bi-shop', 'route' => '/shop',
                'aliases' => ['store', 'ecommerce'],
                'capabilities' => ['workload', 'shop', 'storefront'],
                'modules' => [
                    'categories', 'dashboard', 'mail_reputation', 'mail_reputation_events', 'notifications',
                    'shop_banners', 'shop_cart', 'shop_catalog', 'shop_categories', 'shop_checkout',
                    'shop_companies', 'shop_complaints', 'shop_contacts', 'shop_digital_deliveries',
                    'shop_inquiries', 'shop_invoices', 'shop_newsletter', 'shop_orders', 'shop_pages',
                    'shop_products', 'shop_quotes', 'shop_returns', 'shop_reviews', 'shop_services',
                    'shop_settings', 'shop_tickets',
                ],
                'description' => 'Online E-commerce Storefront: catalog, cart, checkout, B2B/B2C purchasing',
            ]),
        ];
    }
}
