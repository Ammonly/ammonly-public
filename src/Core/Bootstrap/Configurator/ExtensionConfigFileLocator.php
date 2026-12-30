<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Discovers extension and core configuration files (`di.php`, `routes.php`, `*ServiceProvider.php`) across
 * package-level, module, and independent plugin directories while enforcing symlink rejection, tier scoping,
 * and deterministic `release` < `<slug>` < `custom` cascade ordering.
 *
 * @package App\Core\Bootstrap\Configurator
 */
final readonly class ExtensionConfigFileLocator
{
    private const array CORE_CONFIG_SUBPATHS = [
        '/src/Modules/*/*/*/Config/',
        '/src/Modules/*/*/Config/',
        '/src/Modules/*/Config/',
        '/src/Plugins/*/*/Config/',
    ];

    /**
     * Collects package-level (`Config/<file>`, `overlay/Config/<file>`), module-level, and plugin-level config files
     * across all discovered extensions in `release` -> `<slug>` -> `custom` precedence order, filtered by profile.
     *
     * @return list<string>
     */
    public static function collectExtensionFiles(
        string $basePath,
        ?string $activeProfile,
        string $fileName,
    ): array {
        $extDirs = ExtensionClassOverlayAutoloader::mergeOrderedExtensionDirs($basePath);
        $apcuKey = self::buildExtensionApcuKey($basePath, $activeProfile, $fileName, $extDirs);
        $cached = self::fetchApcuFileList($apcuKey);
        if ($cached !== null) {
            return $cached;
        }

        $collected = [];
        $seen = [];
        foreach ($extDirs as $extDir) {
            self::appendAllowedCandidates(
                self::collectSingleExtensionFiles($extDir, $fileName),
                $activeProfile,
                $seen,
                $collected
            );
        }
        self::appendAllowedCandidates(
            self::collectTierModuleFiles($basePath, $activeProfile, $fileName),
            $activeProfile,
            $seen,
            $collected
        );
        if ($apcuKey !== null) {
            apcu_store($apcuKey, $collected, 300);
        }

        return $collected;
    }

    /**
     * @param list<string>        $candidates
     * @param array<string, bool> $seen
     * @param list<string>        $collected
     */
    private static function appendAllowedCandidates(
        array $candidates,
        ?string $activeProfile,
        array &$seen,
        array &$collected,
    ): void {
        foreach ($candidates as $candidate) {
            $norm = str_replace('\\', '/', $candidate);
            $allowed = !isset($seen[$norm])
                && ModuleDiRegistry::isModuleAllowedForProfile(dirname($candidate), $activeProfile);
            if ($allowed) {
                $seen[$norm] = true;
                $collected[] = $candidate;
            }
        }
    }

    /** @return list<string>|null */
    private static function fetchApcuFileList(?string $apcuKey): ?array
    {
        if ($apcuKey === null) {
            return null;
        }
        $hit = false;
        $cached = apcu_fetch($apcuKey, $hit);

        /** @var list<string>|null */
        return ($hit && is_array($cached)) ? $cached : null;
    }

    /** @param list<string> $extDirs */
    private static function buildExtensionApcuKey(
        string $basePath,
        ?string $activeProfile,
        string $fileName,
        array $extDirs,
    ): ?string {
        $enabled = PHP_SAPI !== 'cli'
            && function_exists('apcu_fetch')
            && function_exists('apcu_store')
            && (function_exists('apcu_enabled')
                ? apcu_enabled()
                : filter_var((string) ini_get('apc.enabled'), FILTER_VALIDATE_BOOLEAN));
        if (!$enabled) {
            return null;
        }
        $extRoot = rtrim(str_replace('\\', '/', $basePath), '/') . '/extensions';
        $mtimes = [is_dir($extRoot) ? (int) filemtime($extRoot) : 0];
        foreach ($extDirs as $dir) {
            $mtimes[] = is_dir($dir) ? (int) filemtime($dir) : 0;
        }
        $raw = implode('|', [$basePath, (string) $activeProfile, $fileName, implode(',', $mtimes)]);

        return 'ammonly:ext_cfg:v1:' . hash('sha256', $raw);
    }

    /**
     * Collects core `src/Modules` and `src/Plugins` configuration files (`di.php`, `*ServiceProvider.php`).
     *
     * @return list<string>
     */
    public static function collectCoreConfigFiles(string $basePath, string $filenamePattern): array
    {
        $root = rtrim(str_replace('\\', '/', $basePath), '/');
        $found = [];
        foreach (self::CORE_CONFIG_SUBPATHS as $subPath) {
            foreach (self::resolvePatternNonSymlinkFiles($root . $subPath . $filenamePattern) as $file) {
                $found[$file] = true;
            }
        }
        $files = array_keys($found);
        natsort($files);

        return array_values($files);
    }

    /**
     * Collects module-level config files inside extension tier module roots and `extensions/<slug>/overlay/Modules`.
     *
     * @return list<string>
     */
    public static function collectModuleOnlyFiles(
        string $basePath,
        ?string $activeProfile,
        string $filenamePattern,
    ): array {
        $roots = TierRegistry::extensionTierModuleDirs($basePath, $activeProfile);
        foreach (ExtensionClassOverlayAutoloader::mergeOrderedExtensionDirs($basePath) as $extDir) {
            $overlayModules = $extDir . '/overlay/Modules';
            if (!is_link($overlayModules) && is_dir($overlayModules)) {
                $roots[] = $overlayModules;
            }
        }

        return self::globConfigFilesInModuleRoots(array_values(array_unique($roots)), $filenamePattern);
    }

    /**
     * @param list<string> $moduleRoots
     * @return list<string>
     */
    private static function globConfigFilesInModuleRoots(array $moduleRoots, string $filenamePattern): array
    {
        $found = [];
        foreach ($moduleRoots as $modRoot) {
            if (!is_link($modRoot)) {
                $found = [...$found, ...self::globNonSymlinkFiles($modRoot, $filenamePattern)];
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * @return list<string>
     */
    private static function globNonSymlinkFiles(string $modRoot, string $filenamePattern): array
    {
        $collected = [];
        foreach (['/*/*/*/Config/', '/*/*/Config/', '/*/Config/'] as $subPrefix) {
            foreach (self::resolvePatternNonSymlinkFiles($modRoot . $subPrefix . $filenamePattern) as $match) {
                $collected[] = $match;
            }
        }

        return $collected;
    }

    /**
     * @return list<string>
     */
    private static function collectSingleExtensionFiles(string $extDir, string $fileName): array
    {
        $patterns = [
            $extDir . '/Config/' . $fileName,
            $extDir . '/overlay/Config/' . $fileName,
            $extDir . '/overlay/Modules/*/*/*/Config/' . $fileName,
            $extDir . '/overlay/Modules/*/*/Config/' . $fileName,
            $extDir . '/overlay/Modules/*/Config/' . $fileName,
            ...(array_map(static fn(string $sub): string => $extDir . $sub . $fileName, self::CORE_CONFIG_SUBPATHS)),
            $extDir . '/Modules/*/*/*/Config/' . $fileName,
            $extDir . '/Modules/*/*/Config/' . $fileName,
            $extDir . '/Modules/*/Config/' . $fileName,
            $extDir . '/overlay/Plugins/*/*/Config/' . $fileName,
            $extDir . '/Plugins/*/*/Config/' . $fileName,
        ];
        $candidates = [];
        foreach ($patterns as $pattern) {
            foreach (self::resolvePatternNonSymlinkFiles($pattern) as $file) {
                $candidates[] = $file;
            }
        }

        return array_values(array_unique($candidates));
    }

    /** @return list<string> */
    private static function resolvePatternNonSymlinkFiles(string $pattern): array
    {
        $matches = [$pattern];
        if (str_contains($pattern, '*')) {
            $globbed = glob($pattern);
            $matches = is_array($globbed) ? $globbed : [];
            natsort($matches);
        }
        $valid = [];
        foreach ($matches as $candidate) {
            if (!is_link(dirname($candidate)) && !is_link($candidate) && is_file($candidate)) {
                $valid[] = $candidate;
            }
        }

        return $valid;
    }

    /**
     * @return list<string>
     */
    private static function collectTierModuleFiles(
        string $basePath,
        ?string $activeProfile,
        string $fileName,
    ): array {
        return self::globConfigFilesInModuleRoots(
            TierRegistry::extensionTierModuleDirs($basePath, $activeProfile),
            $fileName
        );
    }
}
