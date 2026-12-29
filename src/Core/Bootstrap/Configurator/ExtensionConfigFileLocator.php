<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Discovers extension configuration files (`di.php`, `routes.php`, `*ServiceProvider.php`) across
 * package-level and overlay module directories while enforcing symlink rejection, tier/profile scoping,
 * and deterministic `release` < `<slug>` < `custom` cascade ordering.
 *
 * @package App\Core\Bootstrap\Configurator
 */
final readonly class ExtensionConfigFileLocator
{
    /**
     * Collects package-level (`Config/<file>`, `overlay/Config/<file>`) and module-level config files across
     * all discovered extensions in `release` -> `<slug>` -> `custom` precedence order, filtered by `$activeProfile`.
     *
     * @return list<string>
     */
    public static function collectExtensionFiles(
        string $basePath,
        ?string $activeProfile,
        string $fileName,
    ): array {
        $collected = [];
        $seen = [];

        foreach (ExtensionClassOverlayAutoloader::mergeOrderedExtensionDirs($basePath) as $extDir) {
            foreach (self::collectSingleExtensionFiles($extDir, $fileName) as $candidate) {
                $norm = str_replace('\\', '/', $candidate);
                if (isset($seen[$norm])) {
                    continue;
                }
                if (!ModuleDiRegistry::isModuleAllowedForProfile(dirname($candidate), $activeProfile)) {
                    continue;
                }
                $seen[$norm] = true;
                $collected[] = $candidate;
            }
        }

        foreach (self::collectTierModuleFiles($basePath, $activeProfile, $fileName) as $tierModFile) {
            $norm = str_replace('\\', '/', $tierModFile);
            if (isset($seen[$norm])) {
                continue;
            }
            if (!ModuleDiRegistry::isModuleAllowedForProfile(dirname($tierModFile), $activeProfile)) {
                continue;
            }
            $seen[$norm] = true;
            $collected[] = $tierModFile;
        }

        return $collected;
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
            if (is_link($modRoot)) {
                continue;
            }
            $found = [...$found, ...self::globNonSymlinkFiles($modRoot, $filenamePattern)];
        }

        return array_values(array_unique($found));
    }

    /**
     * @return list<string>
     */
    private static function globNonSymlinkFiles(string $modRoot, string $filenamePattern): array
    {
        $collected = [];
        foreach ([
            '/*/*/*/Config/' . $filenamePattern,
            '/*/*/Config/' . $filenamePattern,
            '/*/Config/' . $filenamePattern,
        ] as $subPattern) {
            $matches = glob($modRoot . $subPattern) ?: [];
            natsort($matches);
            foreach ($matches as $match) {
                if (!is_link(dirname($match)) && !is_link($match) && is_file($match)) {
                    $collected[] = $match;
                }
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
            $extDir . '/src/Modules/*/*/*/Config/' . $fileName,
            $extDir . '/src/Modules/*/*/Config/' . $fileName,
            $extDir . '/src/Modules/*/Config/' . $fileName,
            $extDir . '/Modules/*/*/*/Config/' . $fileName,
            $extDir . '/Modules/*/*/Config/' . $fileName,
            $extDir . '/Modules/*/Config/' . $fileName,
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
