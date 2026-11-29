<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Service\WorkspaceExtensionBridge;
use Composer\Autoload\ClassLoader;

/**
 * Modular Autoload Repairer.
 *
 * Dynamically repairs stale Composer classmap entries resulting from modular DDD domain
 * reorganizations and registers PSR-4 domain path prefixes defined in composer.json.
 *
 * @package App\Core\Bootstrap\Configurator
 */
final class ModularAutoloadRepairer
{
    private const string MODULES_DIR_PATH = '/src/Modules/';

    private static bool $repaired = false;

    /**
     * Repairs registered Composer autoloader classmaps and registers module PSR-4 roots.
     *
     * @param string $basePath Base application filesystem path.
     */
    public static function repair(string $basePath): void
    {
        WorkspaceExtensionBridge::ensureAutoloaded($basePath);

        if (self::$repaired) {
            return;
        }

        $loaders = ClassLoader::getRegisteredLoaders();
        $loader = array_first($loaders);
        if (!$loader instanceof ClassLoader) {
            return;
        }

        self::repairClassMap($loader, $basePath);
        self::registerComposerPsr4($loader, $basePath);
        self::$repaired = true;
    }

    /**
     * Replaces stale classmap paths pointing to old unsegmented module paths or workspace extensions.
     *
     * @param ClassLoader $loader Active Composer class loader.
     */
    private static function repairClassMap(ClassLoader $loader, string $basePath): void
    {
        $updates = [];
        $extSrcDirs = self::discoverExtensionSrcDirs($basePath);

        foreach ($loader->getClassMap() as $class => $path) {
            if (file_exists($path)) {
                continue;
            }
            $repaired = self::resolveRepairedClassPath($class, $path, $extSrcDirs);
            if ($repaired !== null) {
                $updates[$class] = $repaired;
            }
        }

        if ($updates !== []) {
            $loader->addClassMap($updates);
        }
    }

    /**
     * @return list<string>
     */
    private static function discoverExtensionSrcDirs(string $basePath): array
    {
        $dirs = [];
        foreach (WorkspaceExtensionBridge::discoverExtensions($basePath) as $desc) {
            $extBase = rtrim($desc['dir'], '/\\');
            foreach (['/src/', '/overlay/src/'] as $subPath) {
                $srcCandidate = $extBase . $subPath;
                if (is_dir($srcCandidate)) {
                    $dirs[] = $srcCandidate;
                }
            }
            foreach (glob($extBase . '/tiers/*/src', GLOB_ONLYDIR) ?: [] as $tierSrc) {
                $dirs[] = rtrim($tierSrc, '/\\') . '/';
            }
        }

        return $dirs;
    }

    /**
     * @param list<string> $extSrcDirs
     */
    private static function resolveRepairedClassPath(string $class, string $path, array $extSrcDirs): ?string
    {
        if (str_starts_with($class, 'App\\')) {
            $relClassPath = str_replace('\\', '/', substr($class, 4)) . '.php';
            foreach ($extSrcDirs as $extSrc) {
                $cand = $extSrc . $relClassPath;
                if (is_file($cand)) {
                    return $cand;
                }
            }
        }

        if (!str_contains($path, self::MODULES_DIR_PATH) && !str_contains($path, '\\src\\Modules\\')) {
            return null;
        }

        $adminPath = str_replace(self::MODULES_DIR_PATH, '/src/Modules/Admin/', $path);
        $userPath = str_replace(self::MODULES_DIR_PATH, '/src/Modules/User/', $path);

        return match (true) {
            file_exists($adminPath) => $adminPath,
            file_exists($userPath)  => $userPath,
            default                 => null,
        };
    }

    /**
     * Dynamically registers PSR-4 module mappings from composer.json.
     *
     * @param ClassLoader $loader   Active Composer class loader.
     * @param string      $basePath Application root directory.
     */
    private static function registerComposerPsr4(ClassLoader $loader, string $basePath): void
    {
        $composerJsonFile = $basePath . '/composer.json';
        if (!file_exists($composerJsonFile)) {
            return;
        }

        $content = (string) file_get_contents($composerJsonFile);
        $config = json_decode($content, true);

        if (isset($config['autoload']['psr-4']) && is_array($config['autoload']['psr-4'])) {
            foreach ($config['autoload']['psr-4'] as $prefix => $path) {
                if (is_string($prefix) && is_string($path)) {
                    $loader->addPsr4($prefix, [$basePath . '/' . rtrim($path, '/')], true);
                }
            }
        }
    }

    /**
     * Resets internal repair flag (primarily for unit tests).
     */
    public static function reset(): void
    {
        self::$repaired = false;
    }
}
