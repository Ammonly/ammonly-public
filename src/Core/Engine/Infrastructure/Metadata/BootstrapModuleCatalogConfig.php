<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Metadata;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Loads declarative pre-DB / unit-test fallback definitions from `config/engine/bootstrap_modules.php`.
 */
final class BootstrapModuleCatalogConfig implements ResettableCacheInterface
{
    public const array PANEL_ONLY_MODULES = [
        'settings_parameters', 'system_clusters', 'system_api', 'server_instances', 'system_record_views',
        'sso_providers', 'sync_monitor', 'sync_profiles', 'system_debugging', 'system_sharing', 'system_updates',
    ];

    /** @var array<string, mixed>|null */
    private static ?array $config = null;

    public static function resetMemoryState(): void
    {
        self::$config = null;
    }

    /** @return array<string, mixed> */
    public static function load(): array
    {
        if (self::$config !== null) {
            return self::$config;
        }

        $file = dirname(__DIR__, 5) . '/config/engine/bootstrap_modules.php';
        $loaded = is_file($file) ? require $file : [];
        self::$config = is_array($loaded) ? $loaded : [];

        return self::$config;
    }

    /** @return list<string> */
    public static function getStringList(string $key): array
    {
        $cfg = self::load();
        $raw = $cfg[$key] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        return array_values(array_filter($raw, static fn(mixed $v): bool => is_string($v) && $v !== ''));
    }

    /** @return list<int> */
    public static function resolveMultiTierIds(string $cleanModuleName): array
    {
        $cfg = self::load();
        $multi = is_array($cfg['multi_tier_modules'] ?? null) ? $cfg['multi_tier_modules'] : [];
        $list = $multi[$cleanModuleName] ?? [];
        if (!is_array($list)) {
            return [];
        }

        $ints = [];
        foreach ($list as $id) {
            if (is_numeric($id)) {
                $ints[] = (int) $id;
            }
        }

        return $ints;
    }

    /** @return list<int> */
    public static function resolveAllowedTiers(string $cleanModuleName): array
    {
        if (
            in_array($cleanModuleName, self::getStringList('control_plane_only'), true)
            || in_array($cleanModuleName, self::getStringList('configuration_modules'), true)
        ) {
            return [1];
        }
        $declarative = [];
        foreach (\App\Core\Tier\Domain\Service\TierRegistry::all() as $desc) {
            if (
                \App\Core\Tier\Application\Policy\TierDescriptorCompatHelper::allowsModule($desc, $cleanModuleName)
                || \App\Core\Tier\Application\Policy\TierDescriptorCompatHelper::ownsTierModule(
                    $desc->name,
                    $cleanModuleName
                )
            ) {
                $declarative[] = $desc->id;
            }
        }
        $resolved = $declarative !== [] ? $declarative : self::resolveMultiTierIds($cleanModuleName);
        if ($resolved !== []) {
            return $resolved;
        }
        $tier = self::findModuleTier($cleanModuleName);

        return $tier !== null ? [$tier->tierId()] : [];
    }

    public static function findModuleTier(string $cleanModuleName): ?AppTier
    {
        $cfg = self::load();
        $tierMap = is_array($cfg['tier_modules'] ?? null) ? $cfg['tier_modules'] : [];
        foreach ($tierMap as $tierName => $mods) {
            if (is_string($tierName) && is_array($mods) && in_array($cleanModuleName, $mods, true)) {
                return AppTier::tryFromProfile($tierName);
            }
        }
        $candidates = [];
        foreach (\App\Core\Tier\Domain\Service\TierRegistry::all() as $desc) {
            if (\App\Core\Tier\Application\Policy\TierDescriptorCompatHelper::ownsTierModule(
                $desc->name,
                $cleanModuleName
            )) {
                return AppTier::tryFromProfile($desc->name);
            }
            if (
                !$desc->hasCapability('control_plane')
                && \App\Core\Tier\Application\Policy\TierDescriptorCompatHelper::allowsModule($desc, $cleanModuleName)
            ) {
                $candidates[] = $desc->name;
            }
        }

        return count($candidates) === 1 ? AppTier::tryFromProfile($candidates[0]) : null;
    }

    /** @return list<string> */
    public static function getRouteAliases(string $moduleName): array
    {
        $cfg = self::load();
        $aliases = is_array($cfg['route_aliases'] ?? null) ? $cfg['route_aliases'] : [];
        $list = $aliases[$moduleName] ?? [];

        return is_array($list)
            ? array_values(array_filter($list, static fn(mixed $v): bool => is_string($v) && $v !== ''))
            : [];
    }

    public static function hasCapability(string $moduleName, string $capability): bool
    {
        $clean = strtolower(trim($moduleName));
        if (str_contains($clean, '.')) {
            $clean = substr($clean, (int) strpos($clean, '.') + 1);
        }
        $caps = self::load()['module_capabilities'] ?? [];
        $list = is_array($caps) ? ($caps[$capability] ?? []) : [];

        return is_array($list) && in_array($clean, $list, true);
    }

    public static function resolveCanonicalAlias(string $moduleName): string
    {
        $aliases = self::load()['canonical_module_aliases'] ?? [];
        $target = is_array($aliases) ? ($aliases[$moduleName] ?? null) : null;

        return is_string($target) && $target !== '' ? $target : $moduleName;
    }

    public static function resolveDefaultPasswordTier(string $moduleName): ?AppTier
    {
        $map = self::load()['password_default_tier_map'] ?? [];
        $tierKey = is_array($map) ? ($map[$moduleName] ?? null) : null;

        return is_string($tierKey) ? AppTier::tryFromProfile($tierKey) : null;
    }

    /** @return array<string, array{table: string, fk: string}> */
    public static function getContactOrgPivotMap(): array
    {
        $raw = self::load()['contact_org_pivot_map'] ?? [];
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $key => $spec) {
            $valid = is_string($key) && is_array($spec)
                && is_string($spec['table'] ?? null) && is_string($spec['fk'] ?? null);
            if ($valid) {
                $out[$key] = ['table' => $spec['table'], 'fk' => $spec['fk']];
            }
        }

        return $out;
    }
}
