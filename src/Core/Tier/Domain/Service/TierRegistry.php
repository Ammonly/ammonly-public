<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Tier\Domain\Model\TierDescriptor;

/**
 * Pure Domain Registry loading declarative tiers from `config/tiers.php` and extension manifests.
 */
final class TierRegistry implements ResettableCacheInterface
{
    private const string TIERS_CONFIG_REL_PATH = '/config/tiers.php';

    private static ?string $configuredRootDir = null;

    /** @var array<string, array<string, TierDescriptor>> */
    private static array $descriptorsByRoot = [];

    public static function resetMemoryState(): void
    {
        self::$descriptorsByRoot = [];
        TierManifestModuleDiscoverer::resetMemoryState();
    }

    public static function defaultRepositoryRoot(): string
    {
        return rtrim(str_replace('\\', '/', dirname(__DIR__, 5)), '/');
    }

    /** Overrides the active workspace root directory (for isolated tests and CLI runners). */
    public static function setRootDir(?string $rootDir): void
    {
        RuntimeMemoryRegistry::register(self::class);
        self::$configuredRootDir = ($rootDir !== null && trim($rootDir) !== '')
            ? rtrim(str_replace('\\', '/', $rootDir), '/')
            : null;
        self::resetMemoryState();
    }

    public static function getRootDir(?string $explicitRootDir = null): string
    {
        if ($explicitRootDir !== null && trim($explicitRootDir) !== '') {
            return rtrim(str_replace('\\', '/', $explicitRootDir), '/');
        }
        if (self::$configuredRootDir !== null && is_dir(self::$configuredRootDir)) {
            return self::$configuredRootDir;
        }

        return self::defaultRepositoryRoot();
    }

    /**
     * Returns all discovered tier descriptors (declarative `config/tiers.php` + extension tiers), sorted by ID.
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
        $hasOwnTiersConfig = is_file($root . self::TIERS_CONFIG_REL_PATH);
        $baseline = $hasOwnTiersConfig ? self::loadTiersConfigDescriptors($root, $root) : self::loadRepoBaseline();
        $coreReservedNames = TierDescriptorValidator::collectReservedCoreNames($baseline);
        $discovered = $baseline;

        foreach (self::collectManifestFiles($root, !$hasOwnTiersConfig) as $manifestFile) {
            $loaded = self::loadManifestArray($manifestFile);
            if ($loaded !== null) {
                $merged = self::enrichManifestDefaults($loaded, $manifestFile, $root, $baseline);
                $desc = TierDescriptor::fromManifestArray($merged, $manifestFile, $root);
                TierDescriptorValidator::assertValidExtensionIdentity($desc, $merged, $coreReservedNames);
                $discovered[$desc->name] = $desc;
            }
        }
        TierDescriptorValidator::assertNoCollisions($discovered);
        uasort($discovered, static fn(TierDescriptor $a, TierDescriptor $b): int => $a->id <=> $b->id);
        self::$descriptorsByRoot[$root] = $discovered;

        return $discovered;
    }

    /** @return array<string, TierDescriptor> Discovers manifests physically present under `$rootDir`. */
    public static function discoverPhysical(string $rootDir): array
    {
        $root = self::getRootDir($rootDir);
        $hasOwnTiersConfig = is_file($root . self::TIERS_CONFIG_REL_PATH);
        $baseline = $hasOwnTiersConfig ? self::loadTiersConfigDescriptors($root, $root) : self::loadRepoBaseline();
        $coreReservedNames = TierDescriptorValidator::collectReservedCoreNames($baseline);
        $discovered = $hasOwnTiersConfig ? $baseline : [];
        $repoRoot = self::defaultRepositoryRoot();

        foreach (self::collectManifestFiles($root, !$hasOwnTiersConfig) as $manifestFile) {
            $loaded = self::loadManifestArray($manifestFile);
            if ($loaded !== null) {
                $enriched = TierManifestModuleDiscoverer::enrichManifestModules(
                    $loaded, $manifestFile, $root, $repoRoot
                );
                $desc = TierDescriptor::fromManifestArray($enriched, $manifestFile, $root);
                TierDescriptorValidator::assertValidExtensionIdentity($desc, $enriched, $coreReservedNames);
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

        return $all[$clean] ?? array_find(
            $all,
            static fn(TierDescriptor $d): bool => in_array($clean, $d->aliases, true)
        );
    }

    public static function findByPrefix(string $prefix, ?string $rootDir = null): ?TierDescriptor
    {
        $trimmed = strtolower(trim($prefix));
        if ($trimmed === '') {
            return null;
        }
        $normalized = rtrim($trimmed, '_') . '_';

        return array_find(
            self::all($rootDir),
            static fn(TierDescriptor $d): bool => $d->prefix === $normalized
        );
    }

    public static function findById(int $id, ?string $rootDir = null): ?TierDescriptor
    {
        return array_find(self::all($rootDir), static fn(TierDescriptor $d): bool => $d->id === $id);
    }

    /** @return list<string> Canonical table prefixes across all registered tiers. */
    public static function prefixes(?string $rootDir = null): array
    {
        return array_values(array_unique(array_map(
            static fn(TierDescriptor $d): string => $d->prefix,
            array_values(self::all($rootDir))
        )));
    }

    /** @return list<string> Canonical table prefixes strictly for non-control-plane workload tiers. */
    public static function workloadPrefixes(?string $rootDir = null): array
    {
        return array_keys(self::workloadPrefixIdMap($rootDir));
    }

    /** Resolves the primary control-plane tier descriptor dynamically by capability. */
    public static function controlPlaneDescriptor(?string $rootDir = null): ?TierDescriptor
    {
        $all = self::all($rootDir);
        $matched = array_find(
            $all,
            static fn(TierDescriptor $d): bool => $d->hasCapability('control_plane') || $d->preset === 'control_plane'
        );

        return $matched ?? ($all !== [] ? reset($all) : null);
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
    public static function names(?string $rootDir = null): array { return array_keys(self::all($rootDir)); }

    /** @return list<string> Canonical tier slugs strictly for non-control-plane workload tiers. */
    public static function workloadNames(?string $rootDir = null): array
    {
        return array_values(array_map(
            static fn(TierDescriptor $d): string => $d->name,
            array_filter(
                self::all($rootDir),
                static fn(TierDescriptor $d): bool => !$d->hasCapability('control_plane')
                    && $d->preset !== 'control_plane'
            )
        ));
    }

    public static function isValidPrefix(string $prefix, ?string $rootDir = null): bool
    {
        return in_array($prefix, self::prefixes($rootDir), true);
    }

    /**
     * Parses a physical SQL table name (`t1_..t100000_` or custom prefix) using longest-prefix matching.
     *
     * @return array{prefix: string, bare: string, tier: ?TierDescriptor}|null
     */
    public static function parseTableName(string $tableName, ?string $rootDir = null): ?array
    {
        $trimmed = trim($tableName);
        if ($trimmed === '') {
            return null;
        }
        $lower = strtolower($trimmed);
        $descriptors = array_values(self::all($rootDir));
        usort(
            $descriptors,
            static fn(TierDescriptor $a, TierDescriptor $b): int => strlen($b->prefix) <=> strlen($a->prefix)
        );
        $resolved = null;
        foreach ($descriptors as $desc) {
            if (str_starts_with($lower, $desc->prefix)) {
                $bare = substr($trimmed, strlen($desc->prefix));
                if ($bare !== '' && preg_match('/^\w+$/', $bare) === 1) {
                    $resolved = ['prefix' => $desc->prefix, 'bare' => $bare, 'tier' => $desc];
                    break;
                }
            }
        }
        if ($resolved === null && preg_match('/^(t[1-9]\d*_)(\w+)$/i', $trimmed, $m) === 1) {
            $pfx = strtolower($m[1]);
            $resolved = ['prefix' => $pfx, 'bare' => $m[2], 'tier' => self::findByPrefix($pfx, $rootDir)];
        }

        return $resolved;
    }

    public static function extractTablePrefix(string $tableName, ?string $rootDir = null): ?string
    {
        $parsed = self::parseTableName($tableName, $rootDir);
        if ($parsed !== null && ($parsed['tier'] !== null || self::isValidPrefix($parsed['prefix'], $rootDir))) {
            return $parsed['prefix'];
        }
        $lower = strtolower(trim($tableName));
        $prefixes = self::prefixes($rootDir);
        usort($prefixes, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

        return $lower !== ''
            ? array_find($prefixes, static fn(string $p): bool => str_starts_with($lower, $p))
            : null;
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
            foreach (['/*/*/*/Config/module.php', '/*/*/Config/module.php', '/*/Config/module.php'] as $depth) {
                foreach (glob($modsDir . $depth) ?: [] as $manifestFile) {
                    if (TierManifestModuleDiscoverer::extractManifestModuleSlug($manifestFile) === $cleanMod) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** @return array<string, TierDescriptor> */
    private static function loadRepoBaseline(): array
    {
        return self::loadTiersConfigDescriptors(self::defaultRepositoryRoot(), self::defaultRepositoryRoot());
    }

    /** @return array<string, TierDescriptor> */
    private static function loadTiersConfigDescriptors(string $configRoot, string $discoveryRoot): array
    {
        $file = $configRoot . self::TIERS_CONFIG_REL_PATH;
        $raw = is_file($file) ? self::loadManifestArray($file) : null;
        $repoRoot = self::defaultRepositoryRoot();
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $key => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            if (!isset($entry['name']) && is_string($key) && $key !== '') {
                $entry['name'] = $key;
            }
            $enriched = TierManifestModuleDiscoverer::enrichManifestModules($entry, $file, $discoveryRoot, $repoRoot);
            $desc = TierDescriptor::fromManifestArray($enriched, $file, $discoveryRoot);
            $out[$desc->name] = $desc;
        }

        return $out;
    }

    /**
     * @param array<string, mixed>          $loaded
     * @param array<string, TierDescriptor> $baseline
     * @return array<string, mixed>
     */
    private static function enrichManifestDefaults(
        array $loaded,
        string $manifestFile,
        string $root,
        array $baseline,
    ): array {
        $base = $baseline[strtolower(trim((string) ($loaded['name'] ?? '')))] ?? null;
        if ($base !== null) {
            $loaded['id'] ??= $base->id;
            $loaded['prefix'] ??= $base->prefix;
            $loaded['modules'] ??= $base->modules;
            $loaded['capabilities'] ??= $base->capabilities;
        }

        return TierManifestModuleDiscoverer::enrichManifestModules(
            $loaded,
            $manifestFile,
            $root,
            self::defaultRepositoryRoot()
        );
    }

    /** @return list<string> */
    private static function collectManifestFiles(string $root, bool $includeProfiles): array
    {
        $patterns = $includeProfiles
            ? [$root . '/profiles/*/install.php', $root . '/extensions/*/tiers/*/install.php']
            : [$root . '/extensions/*/tiers/*/install.php'];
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

    /** @return array<string, mixed>|null */
    private static function loadManifestArray(string $filePath): ?array
    {
        $loaded = (static fn(string $f): mixed => include $f)($filePath);

        return is_array($loaded) ? $loaded : null;
    }
}
