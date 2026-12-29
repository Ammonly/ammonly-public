<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\TierDescriptor;

/**
 * Discovers operational module slugs for declarative tier manifests without circular runtime `include` calls.
 */
final class TierManifestModuleDiscoverer
{
    private const string MODULE_NAME_REGEX = "/'name'\\s*=>\\s*'([a-z0-9_]+)'/i";

    /** @var array<string, array<string, true>> */
    private static array $configModuleSlugsByRoot = [];

    public static function resetMemoryState(): void
    {
        self::$configModuleSlugsByRoot = [];
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function enrichManifestModules(
        array $config,
        string $manifestFile,
        string $root,
        string $defaultRepoRoot,
    ): array {
        if (isset($config['modules']) && is_array($config['modules'])) {
            return $config;
        }
        $probe = TierDescriptor::fromManifestArray($config, $manifestFile, $root);
        $isCp = $probe->hasCapability('control_plane') || $probe->preset === 'control_plane';
        $sharedSet = self::extractSharedModuleSet($config);
        $cfgExclude = $isCp ? [] : self::collectConfigurationModuleSlugs($root, $defaultRepoRoot);
        $found = [
            'dashboard',
            ...array_keys($sharedSet),
            ...self::discoverThreeLevelManifestSlugs($root, $probe->name, $isCp, $cfgExclude, $sharedSet),
        ];
        if (!$isCp && $probe->sqlDir !== '') {
            array_push($found, ...self::discoverTierSqlSlugs($root, $probe->sqlDir, $cfgExclude, $sharedSet));
        }
        $config['modules'] = array_values(array_unique($found));

        return $config;
    }

    public static function extractManifestModuleSlug(string $manifestFile): ?string
    {
        $src = is_file($manifestFile) ? (string) file_get_contents($manifestFile) : '';

        return preg_match(self::MODULE_NAME_REGEX, $src, $m) === 1 ? strtolower($m[1]) : null;
    }

    public static function tierHasOwnCoreManifest(string $projectRoot, string $tierName, string $slug): bool
    {
        if ($slug === '') {
            return false;
        }
        $tierFolder = str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', strtolower(trim($tierName)))));
        $pattern = rtrim(str_replace('\\', '/', $projectRoot), '/')
            . '/src/Modules/' . $tierFolder . '/*/*/Config/module.php';
        foreach (glob($pattern) ?: [] as $manifestFile) {
            $src = (string) file_get_contents($manifestFile);
            $enabled = preg_match("/'auto_install'\\s*=>\\s*false\\b/i", $src) !== 1;
            if ($enabled && preg_match(self::MODULE_NAME_REGEX, $src, $m) === 1 && strtolower($m[1]) === $slug) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, true>
     */
    private static function extractSharedModuleSet(array $config): array
    {
        $raw = is_array($config['shared_modules'] ?? null) ? $config['shared_modules'] : [];
        $set = [];
        foreach ($raw as $item) {
            if (is_string($item) && ($clean = strtolower(trim($item))) !== '') {
                $set[$clean] = true;
            }
        }

        return $set;
    }

    /**
     * @param array<string, true> $cfgExclude
     * @param array<string, true> $sharedSet
     * @return list<string>
     */
    private static function discoverThreeLevelManifestSlugs(
        string $root,
        string $tierName,
        bool $isCp,
        array $cfgExclude,
        array $sharedSet,
    ): array {
        $pascal = str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $tierName)));
        $slugs = [];
        foreach (glob($root . '/src/Modules/' . $pascal . '/*/*/Config/module.php') ?: [] as $mf) {
            $slug = self::extractDiscoverableModuleSlug($mf, $isCp);
            if ($slug !== null && ($isCp || !isset($cfgExclude[$slug]) || isset($sharedSet[$slug]))) {
                $slugs[] = $slug;
            }
        }

        return $slugs;
    }

    /**
     * @param array<string, true> $cfgExclude
     * @param array<string, true> $sharedSet
     * @return list<string>
     */
    private static function discoverTierSqlSlugs(
        string $root,
        string $sqlDir,
        array $cfgExclude,
        array $sharedSet,
    ): array {
        $absSqlDir = str_starts_with($sqlDir, '/') || preg_match('/^[a-zA-Z]:\//', $sqlDir) === 1
            ? $sqlDir
            : $root . '/' . ltrim($sqlDir, '/');
        $slugs = [];
        foreach (glob($absSqlDir . '/05*.sql') ?: [] as $sf) {
            array_push($slugs, ...self::extractSqlOperationalModuleSlugs($sf, $cfgExclude, $sharedSet));
        }

        return $slugs;
    }

    /** @return array<string, true> */
    private static function collectConfigurationModuleSlugs(string $root, string $defaultRepoRoot): array
    {
        $scanRoot = is_dir($root . '/src/Modules') ? $root : $defaultRepoRoot;
        if (isset(self::$configModuleSlugsByRoot[$scanRoot])) {
            return self::$configModuleSlugsByRoot[$scanRoot];
        }
        $exclude = ['users' => true, 'mail_reputation' => true, 'mail_reputation_events' => true];
        foreach (glob($scanRoot . '/src/Modules/*/*/*/Config/module.php') ?: [] as $mf) {
            $src = (string) file_get_contents($mf);
            if (
                preg_match("/'is_configuration'\\s*=>\\s*true\\b/i", $src) === 1
                && preg_match(self::MODULE_NAME_REGEX, $src, $nm) === 1
            ) {
                $exclude[strtolower($nm[1])] = true;
            }
        }

        return self::$configModuleSlugsByRoot[$scanRoot] = $exclude;
    }

    private static function extractDiscoverableModuleSlug(string $manifestFile, bool $isCp): ?string
    {
        $src = (string) file_get_contents($manifestFile);
        $skip = preg_match("/'auto_install'\\s*=>\\s*false\\b/i", $src) === 1
            || preg_match("/'schema_only'\\s*=>\\s*true\\b/i", $src) === 1
            || (!$isCp && preg_match("/'is_configuration'\\s*=>\\s*true\\b/i", $src) === 1);

        return (!$skip && preg_match(self::MODULE_NAME_REGEX, $src, $m) === 1) ? strtolower($m[1]) : null;
    }

    /**
     * @param array<string, true> $cfgExclude
     * @param array<string, true> $sharedSet
     * @return list<string>
     */
    private static function extractSqlOperationalModuleSlugs(
        string $sqlFile,
        array $cfgExclude,
        array $sharedSet,
    ): array {
        $sql = (string) file_get_contents($sqlFile);
        if (preg_match_all('/INSERT\s+(?:IGNORE\s+)?INTO\s+`?\w+_core_module_records`?.*?;/is', $sql, $stmts) < 1) {
            return [];
        }
        $slugs = [];
        foreach ($stmts[0] as $st) {
            if (preg_match_all("/\(\s*\d+\s*,\s*'[a-z_]+'\s*,\s*'([a-z0-9_]+)'/i", $st, $m) > 0) {
                array_push($slugs, ...self::filterOperationalSlugs($m[1], $cfgExclude, $sharedSet));
            }
        }

        return $slugs;
    }

    /**
     * @param list<string>        $candidates
     * @param array<string, true> $cfgExclude
     * @param array<string, true> $sharedSet
     * @return list<string>
     */
    private static function filterOperationalSlugs(array $candidates, array $cfgExclude, array $sharedSet): array
    {
        $out = [];
        foreach ($candidates as $raw) {
            $slug = strtolower($raw);
            if (!isset($cfgExclude[$slug]) || isset($sharedSet[$slug])) {
                $out[] = $slug;
            }
        }

        return $out;
    }
}
