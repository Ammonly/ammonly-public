<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Tier\Domain\Model\TierDescriptor;

/**
 * Pure Domain Registry auto-discovering core (`profiles/<tier>/install.php`) and extension
 * (`extensions/<ext>/tiers/<tier>/install.php`) architectural tier descriptors.
 *
 * @package App\Core\Tier\Domain\Service
 */
final class TierRegistry implements ResettableCacheInterface
{
    private static ?string $configuredRootDir = null;

    /**
     * @var array<string, array<string, TierDescriptor>> Keyed by normalized rootDir => [tierName => TierDescriptor].
     */
    private static array $descriptorsByRoot = [];

    public static function resetMemoryState(): void
    {
        self::$descriptorsByRoot = [];
    }

    /**
     * Overrides the active workspace root directory (primarily for isolated tests and CLI runners).
     */
    public static function setRootDir(?string $rootDir): void
    {
        RuntimeMemoryRegistry::register(self::class);
        self::$descriptorsByRoot = [];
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
        if (self::$configuredRootDir !== null) {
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
        $discovered = self::baselineCoreDescriptors();
        foreach (self::collectManifestFiles($root) as $manifestFile) {
            $loaded = self::loadManifestArray($manifestFile);
            if ($loaded !== null) {
                $desc = TierDescriptor::fromManifestArray($loaded, $manifestFile, $root);
                $discovered[$desc->name] = $desc;
            }
        }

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
        $discovered = [];
        foreach (self::collectManifestFiles($root) as $manifestFile) {
            $loaded = self::loadManifestArray($manifestFile);
            if ($loaded !== null) {
                $desc = TierDescriptor::fromManifestArray($loaded, $manifestFile, $root);
                $discovered[$desc->name] = $desc;
            }
        }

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

    /**
     * @return list<string> Canonical table prefixes across all registered tiers (e.g. ['p_', 'h_', 'c_', 's_', ...]).
     */
    public static function prefixes(?string $rootDir = null): array
    {
        return array_values(array_unique(array_map(
            static fn(TierDescriptor $d): string => $d->prefix,
            array_values(self::all($rootDir))
        )));
    }

    /**
     * @return list<string> Canonical table prefixes strictly for non-Panel workload tiers.
     */
    public static function workloadPrefixes(?string $rootDir = null): array
    {
        $prefixes = [];
        foreach (self::all($rootDir) as $desc) {
            if ($desc->id !== 1 && $desc->name !== 'panel' && $desc->prefix !== 'p_') {
                $prefixes[] = $desc->prefix;
            }
        }

        return array_values(array_unique($prefixes));
    }

    /**
     * @return array<string, int> Map of workload tier table prefix => numeric tier ID (excluding Panel).
     */
    public static function workloadPrefixIdMap(?string $rootDir = null): array
    {
        $map = [];
        foreach (self::all($rootDir) as $desc) {
            if ($desc->id !== 1 && $desc->name !== 'panel' && $desc->prefix !== 'p_') {
                $map[$desc->prefix] = $desc->id;
            }
        }

        return $map;
    }

    /**
     * @return list<string> Canonical tier slugs across all registered tiers.
     */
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
        if ($lower === '') {
            return null;
        }
        foreach (self::prefixes($rootDir) as $prefix) {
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

    /**
     * @return list<string> Extension tier `Modules/` directories across all discovered extension tiers.
     */
    public static function extensionTierModuleDirs(?string $rootDir = null, ?string $onlyTier = null): array
    {
        $root = self::getRootDir($rootDir);
        $target = $onlyTier !== null ? strtolower(trim($onlyTier)) : null;
        $dirs = [];
        foreach (self::all($root) as $desc) {
            if (!$desc->isExtensionTier || $desc->modulesDir === null) {
                continue;
            }
            if ($target !== null && $desc->name !== $target) {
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

    /**
     * @return list<string>
     */
    private static function collectManifestFiles(string $root): array
    {
        $patterns = [
            $root . '/profiles/*/install.php',
            $root . '/extensions/*/tiers/*/install.php',
        ];
        $files = [];
        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                if (is_file($file) && !is_link($file)) {
                    $files[] = str_replace('\\', '/', $file);
                }
            }
        }
        sort($files);

        return $files;
    }

    /**
     * @return array<string, mixed>|null
     */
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
                'prefix' => 'p_', 'icon' => 'bi bi-hdd-rack', 'route' => '/panel',
                'aliases' => ['admin', 'platform'],
                'capabilities' => ['control_plane', 'admin'],
                'description' => 'Global Panel Management Console: administration, identity, and topology',
            ]),
            'helpdesk' => TierDescriptor::fromManifestArray([
                'id' => 2, 'name' => 'helpdesk', 'label' => 'Customer Helpdesk', 'display_name' => 'Helpdesk',
                'prefix' => 'h_', 'icon' => 'bi bi-headset', 'route' => '/helpdesk',
                'aliases' => ['tenant'],
                'capabilities' => ['workload', 'helpdesk', 'tickets', 'support'],
                'description' => 'Customer Service & Helpdesk Portal: ticketing, communication, and support',
            ]),
            'crm' => TierDescriptor::fromManifestArray([
                'id' => 3, 'name' => 'crm', 'label' => 'SaaS CRM', 'display_name' => 'CRM',
                'prefix' => 'c_', 'icon' => 'bi bi-building', 'route' => '/crm',
                'aliases' => ['user', 'client'],
                'capabilities' => ['workload', 'crm', 'sales', 'dav', 'impersonation_target'],
                'description' => 'End-User SaaS CRM Business Application: sales, operations, and inventory',
            ]),
            'shop' => TierDescriptor::fromManifestArray([
                'id' => 4, 'name' => 'shop', 'label' => 'Storefront & E-commerce', 'display_name' => 'Shop',
                'prefix' => 's_', 'icon' => 'bi bi-shop', 'route' => '/shop',
                'aliases' => ['store', 'ecommerce'],
                'capabilities' => ['workload', 'shop', 'storefront'],
                'description' => 'Online E-commerce Storefront: catalog, cart, checkout, B2B/B2C purchasing',
            ]),
        ];
    }
}
