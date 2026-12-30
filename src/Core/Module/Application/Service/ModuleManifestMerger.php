<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ExtensionClassOverlayAutoloader;
use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;
use App\Core\Module\Domain\Model\ArchetypeModuleManifest;
use App\Core\Module\Domain\Model\CrudModuleManifest;
use App\Core\Tier\Application\Policy\ProfileAllowListMatcher;

/**
 * Discovers and additively merges `Config/module.extend.php` overlays from `extensions`
 * (`release` -> `<slug>` -> `custom`) onto base `CrudModuleManifest` packages without replacing base SQL.
 */
final readonly class ModuleManifestMerger
{
    private const array EXT_MODULE_SUBDIRS = ['/overlay/Modules', '/src/Modules', '/Modules'];
    private const array DEPTH_PATTERNS = [
        '/*/*/*/Config/module.extend.php',
        '/*/*/Config/module.extend.php',
        '/*/Config/module.extend.php',
    ];

    /**
     * Discovers all valid `Config/module.extend.php` overlays grouped by target module `name`.
     *
     * @return array<string, list<array{data: array<string, mixed>, dir: string}>>
     */
    public static function discoverOverlays(string $projectRoot, ?string $profile = null): array
    {
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $grouped = [];
        foreach (ExtensionClassOverlayAutoloader::mergeOrderedExtensionDirs($root) as $extDir) {
            foreach (self::collectSingleExtensionOverlays($extDir) as $file) {
                self::tryCollectOverlayFile($grouped, $file, $profile);
            }
        }

        return $grouped;
    }

    /**
     * Merges discovered `Config/module.extend.php` overlays into `$packages` (also loading extended core modules
     * when `$onlyExtensions` is true so `ExtensionOverlayProvisioner` deploys overlay SQL and extended actions).
     *
     * @param array<string, array{
     *     manifest: CrudModuleManifestInterface, dir: string, extra_sql_dirs?: list<string>
     * }> $packages
     * @return array<string, array{
     *     manifest: CrudModuleManifestInterface, dir: string, extra_sql_dirs?: list<string>
     * }>
     */
    public static function applyOverlaysToPackages(
        array $packages,
        string $projectRoot,
        string $profile,
        bool $onlyExtensions = false,
    ): array {
        $overlaysByModule = self::discoverOverlays($projectRoot, $profile);
        if ($overlaysByModule === []) {
            return $packages;
        }

        $corePool = null;
        foreach ($overlaysByModule as $modName => $overlays) {
            $pkgKey = self::ensureOverlayTargetInPackages(
                $packages,
                $corePool,
                $modName,
                $projectRoot,
                $profile,
                $onlyExtensions
            );
            if ($pkgKey !== null) {
                $packages[$pkgKey]['manifest'] = self::mergeAll($packages[$pkgKey]['manifest'], $overlays);
                $packages[$pkgKey]['extra_sql_dirs'] = self::collectExtraSqlDirs(
                    $packages[$pkgKey]['extra_sql_dirs'] ?? [],
                    $overlays
                );
            }
        }

        return $packages;
    }

    /**
     * @param array<string, array{
     *     manifest: CrudModuleManifestInterface, dir: string, extra_sql_dirs?: list<string>
     * }> $packages
     * @param array<string, array{manifest: CrudModuleManifestInterface, dir: string}>|null $corePool
     */
    private static function ensureOverlayTargetInPackages(
        array &$packages,
        ?array &$corePool,
        string $modName,
        string $projectRoot,
        string $profile,
        bool $onlyExtensions,
    ): ?string {
        $pkgKey = self::resolveTargetPackageKey($packages, $modName, $profile);
        if ($pkgKey !== null || !$onlyExtensions) {
            return $pkgKey;
        }
        $corePool ??= ModuleAutoRegistrar::discoverBasePackagesOnly($projectRoot, $profile, false);
        $coreKey = self::resolveTargetPackageKey($corePool, $modName, $profile);
        if ($coreKey !== null) {
            $packages[$coreKey] = ['manifest' => $corePool[$coreKey]['manifest'], 'dir' => ''];
        }

        return $coreKey;
    }

    /**
     * @param list<string>                                         $existing
     * @param list<array{data: array<string, mixed>, dir: string}> $overlays
     * @return list<string>
     */
    private static function collectExtraSqlDirs(array $existing, array $overlays): array
    {
        $extraDirs = $existing;
        foreach ($overlays as $ov) {
            $sqlDir = $ov['dir'] . '/Infrastructure/Sql';
            if (is_dir($sqlDir) && !in_array($sqlDir, $extraDirs, true)) {
                $extraDirs[] = $sqlDir;
            }
        }

        return $extraDirs;
    }

    /**
     * @param array<string, array{manifest: CrudModuleManifestInterface, dir: string}> $packages
     */
    private static function resolveTargetPackageKey(array $packages, string $modName, string $profile): ?string
    {
        if (isset($packages[$modName])) {
            return $modName;
        }
        $prefixed = strtolower($profile) . '.' . $modName;

        return isset($packages[$prefixed]) ? $prefixed : null;
    }

    /**
     * Applies an ordered list of additive overlay arrays onto a base `CrudModuleManifestInterface`.
     *
     * @param list<array{data: array<string, mixed>, dir: string}> $overlays
     */
    public static function mergeAll(CrudModuleManifestInterface $base, array $overlays): CrudModuleManifestInterface
    {
        $current = $base;
        foreach ($overlays as $overlay) {
            $current = self::mergeOne($current, $overlay['data']);
        }

        return $current;
    }

    /**
     * Applies a single `Config/module.extend.php` array onto a `CrudModuleManifestInterface`.
     *
     * @param array<string, mixed> $ext
     */
    public static function mergeOne(CrudModuleManifestInterface $base, array $ext): CrudModuleManifest
    {
        return new CrudModuleManifest(
            name: $base->getName(),
            label: self::pickString($ext, 'label', $base->getLabel()),
            routeUrl: self::pickString($ext, 'route_url', $base->getRouteUrl()),
            iconClass: self::pickString($ext, 'icon_class', $base->getIconClass()),
            version: self::pickString($ext, 'version', $base->getVersion()),
            id: $base->getId(),
            tableName: $base->getTableName(),
            tableAlias: $base->getTableAlias(),
            apiEndpoint: self::pickNullableString($ext, 'api_endpoint', $base->getApiEndpoint()),
            dependencies: self::mergeUniqueStrings($base->getDependencies(), $ext['dependencies'] ?? null),
            allowedProfiles: self::mergeUniqueStrings(
                $base->getAllowedProfiles(),
                $ext['allowed_profiles'] ?? ($ext['profiles'] ?? null)
            ),
            prefix: is_array($ext['prefix'] ?? null) && $ext['prefix'] !== [] ? $ext['prefix'] : $base->getPrefix(),
            menu: is_array($ext['menu'] ?? null) && $ext['menu'] !== [] ? $ext['menu'] : $base->getMenu(),
            permissions: self::mergeAssoc($base->getPermissions(), $ext['permissions'] ?? null),
            settings: self::mergeAssoc($base->getSettings(), $ext['settings'] ?? null),
            cron: self::mergeListEntries($base->getCron(), $ext['cron'] ?? null),
            type: $base->getType(),
            layoutVariants: self::mergeUniqueStrings($base->getLayoutVariants(), $ext['layout_variants'] ?? null),
            parameterSchema: self::mergeAssoc($base->getParameterSchema(), $ext['parameters'] ?? null),
            cachePolicy: self::mergeCachePolicy($base->getCachePolicy(), $ext['cache'] ?? null),
            guidedTour: is_array($ext['guided_tour'] ?? null) ? $ext['guided_tour'] : $base->getGuidedTour(),
            tier: $base->getTier(),
            description: self::pickNullableString($ext, 'description', $base->getDescription()),
            defaultView: self::pickString($ext, 'default_view', $base->getDefaultView()),
            hasList: is_bool($ext['has_list'] ?? null) ? $ext['has_list'] : $base->hasList(),
            hasGrid: is_bool($ext['has_grid'] ?? null) ? $ext['has_grid'] : $base->hasGrid(),
            hasCalendar: is_bool($ext['has_calendar'] ?? null) ? $ext['has_calendar'] : $base->hasCalendar(),
            hasKanban: is_bool($ext['has_kanban'] ?? null) ? $ext['has_kanban'] : $base->hasKanban(),
            hasTree: is_bool($ext['has_tree'] ?? null) ? $ext['has_tree'] : $base->hasTree(),
            actions: self::mergeActions($base->getActions(), $ext['actions'] ?? null),
            tierModules: self::mergeAssoc($base->getTierModules(), $ext['tier_modules'] ?? null),
            widgets: self::mergeListEntries($base->getWidgets(), $ext['widgets'] ?? null),
            requirements: self::mergeAssoc($base->getRequirements(), $ext['requirements'] ?? null),
            isConfiguration: self::extractBaseConfigurationFlag($base),
            assets: self::mergeAssets(self::extractBaseAssets($base), $ext['assets'] ?? null),
            uitypes: self::mergeAssoc(self::extractBaseUiTypes($base), $ext['uitypes'] ?? null),
            pack: $base->getPack()
        );
    }

    private static function extractBaseConfigurationFlag(CrudModuleManifestInterface $base): bool
    {
        return ($base instanceof CrudModuleManifest || $base instanceof ArchetypeModuleManifest)
            && $base->isConfiguration();
    }

    /** @return array<string, mixed> */
    private static function extractBaseAssets(CrudModuleManifestInterface $base): array
    {
        return ($base instanceof CrudModuleManifest || $base instanceof ArchetypeModuleManifest)
            ? $base->getAssets()
            : [];
    }

    /** @return array<string, array<string, mixed>> */
    private static function extractBaseUiTypes(CrudModuleManifestInterface $base): array
    {
        return ($base instanceof CrudModuleManifest || $base instanceof ArchetypeModuleManifest)
            ? $base->getUiTypes()
            : [];
    }

    /** @return list<string> */
    private static function collectSingleExtensionOverlays(string $extDir): array
    {
        $files = [];
        foreach (self::EXT_MODULE_SUBDIRS as $sub) {
            $base = $extDir . $sub;
            if (!is_link($base) && is_dir($base)) {
                array_push($files, ...self::globSafeOverlayFilesInRoot($base));
            }
        }

        return array_values(array_unique($files));
    }

    /** @return list<string> */
    private static function globSafeOverlayFilesInRoot(string $base): array
    {
        $found = [];
        foreach (self::DEPTH_PATTERNS as $depthPattern) {
            $matches = glob($base . $depthPattern) ?: [];
            natsort($matches);
            foreach ($matches as $candidate) {
                if (!is_link(dirname($candidate)) && !is_link($candidate) && is_file($candidate)) {
                    $found[] = $candidate;
                }
            }
        }

        return $found;
    }

    /**
     * @param array<string, list<array{data: array<string, mixed>, dir: string}>> $grouped
     */
    private static function tryCollectOverlayFile(array &$grouped, string $file, ?string $profile): void
    {
        $raw = (static fn(string $f): mixed => include $f)($file);
        if (!is_array($raw)) {
            return;
        }
        $allowed = (array) ($raw['profiles'] ?? ($raw['allowed_profiles'] ?? []));
        if ($profile !== null && $profile !== '' && $allowed !== []
            && !ProfileAllowListMatcher::isAllowed($allowed, $profile, false)
        ) {
            return;
        }
        $overlayDir = str_replace('\\', '/', dirname($file, 2));
        $inferredName = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', basename($overlayDir)));
        $target = strtolower(trim((string) ($raw['extends'] ?? $raw['name'] ?? $inferredName)));
        if ($target !== '') {
            /** @var array<string, mixed> $typedRaw */
            $typedRaw = $raw;
            $grouped[$target][] = ['data' => $typedRaw, 'dir' => $overlayDir];
        }
    }

    /** @param array<string, mixed> $ext */
    private static function pickString(array $ext, string $key, string $fallback): string
    {
        return is_string($ext[$key] ?? null) && trim($ext[$key]) !== '' ? trim($ext[$key]) : $fallback;
    }

    /** @param array<string, mixed> $ext */
    private static function pickNullableString(array $ext, string $key, ?string $fallback): ?string
    {
        return is_string($ext[$key] ?? null) && trim($ext[$key]) !== '' ? trim($ext[$key]) : $fallback;
    }

    /** @param list<string> $base @return list<string> */
    private static function mergeUniqueStrings(array $base, mixed $extra): array
    {
        if (!is_array($extra)) { return $base; }
        $out = $base;
        foreach ($extra as $item) {
            if (is_string($item) && trim($item) !== '' && !in_array(trim($item), $out, true)) {
                $out[] = trim($item);
            }
        }
        return array_values($out);
    }

    /** @param array<string, mixed> $base @return array<string, mixed> */
    private static function mergeAssoc(array $base, mixed $extra): array
    {
        return is_array($extra) ? array_replace_recursive($base, $extra) : $base;
    }

    /** @param list<mixed> $base @return list<mixed> */
    private static function mergeListEntries(array $base, mixed $extra): array
    {
        return is_array($extra) ? [...$base, ...array_values($extra)] : $base;
    }

    /** @param list<array<string, mixed>> $base @return list<array<string, mixed>> */
    private static function mergeActions(array $base, mixed $extra): array
    {
        if (!is_array($extra)) { return $base; }
        [$byKey, $unkeyed] = [[], []];
        foreach ([...$base, ...array_values($extra)] as $action) {
            if (!is_array($action)) { continue; }
            $actKey = isset($action['name']) && is_string($action['name']) ? trim($action['name']) : '';
            if ($actKey !== '') {
                $byKey[$actKey] = isset($byKey[$actKey]) ? array_replace($byKey[$actKey], $action) : $action;
            } else {
                $unkeyed[] = $action;
            }
        }
        return [...array_values($byKey), ...$unkeyed];
    }

    /**
     * @param array{mode: string, ttl: int, tags: list<string>} $base
     * @return array{mode: string, ttl: int, tags: list<string>}
     */
    private static function mergeCachePolicy(array $base, mixed $extra): array
    {
        if (!is_array($extra)) { return $base; }
        $ttl = isset($extra['ttl']) && is_int($extra['ttl']) && $extra['ttl'] >= 0 ? $extra['ttl'] : $base['ttl'];
        return [
            'mode' => self::pickString($extra, 'mode', $base['mode']),
            'ttl'  => $ttl,
            'tags' => self::mergeUniqueStrings($base['tags'], $extra['tags'] ?? null),
        ];
    }

    /** @param array<string, mixed> $base @return array<string, mixed> */
    private static function mergeAssets(array $base, mixed $extra): array
    {
        if (!is_array($extra)) { return $base; }
        $list = static fn(mixed $a, mixed $b): array => array_merge(is_array($a) ? $a : [], is_array($b) ? $b : []);
        $strFilter = static fn(array $items): array => array_values(array_filter($items, 'is_string'));
        $baseStyles = $strFilter($list($base['styles'] ?? null, $base['css'] ?? null));
        $baseScripts = $strFilter($list($base['scripts'] ?? null, $base['js'] ?? null));
        $baseShell = $strFilter(is_array($base['shell_scripts'] ?? null) ? $base['shell_scripts'] : []);
        $baseAltMods = $strFilter(is_array($base['also_when_modules'] ?? null) ? $base['also_when_modules'] : []);

        $merged = array_replace($base, $extra);
        $extraStyles = $list($extra['styles'] ?? null, $extra['css'] ?? null);
        $extraScripts = $list($extra['scripts'] ?? null, $extra['js'] ?? null);
        $merged['styles'] = self::mergeUniqueStrings($baseStyles, $extraStyles);
        $merged['scripts'] = self::mergeUniqueStrings($baseScripts, $extraScripts);
        $shell = self::mergeUniqueStrings($baseShell, $extra['shell_scripts'] ?? null);
        if ($shell !== []) { $merged['shell_scripts'] = $shell; }
        $altMods = self::mergeUniqueStrings($baseAltMods, $extra['also_when_modules'] ?? null);
        if ($altMods !== []) { $merged['also_when_modules'] = $altMods; }

        return $merged;
    }
}
