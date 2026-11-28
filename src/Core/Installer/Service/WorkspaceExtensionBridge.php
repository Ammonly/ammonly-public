<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Bootstrap\Dispatcher\ModuleRouteDispatcherInterface;
use App\Core\DataExchange\Domain\Contract\ExternalMigrationPluginInterface;
use Exception;
use PDO;

/**
 * Generic bridge connecting core runtime and installer lifecycle hooks to optional extensions in `extensions/*`.
 *
 * Keeps core source files 100% vendor-neutral without hardcoded repository URLs or private extension namespaces.
 */
final class WorkspaceExtensionBridge
{
    private const string EXTENSIONS_SUBDIR = '/extensions';
    private const string AUTOLOAD_FILENAME = '/autoload.php';
    private const string MANIFEST_FILENAME = '/extension.php';
    private const string RUNNER_CLASS_KEY = 'runner_class';
    private const string CONFIG_FILE_KEY = 'config_file';
    private const string CLI_SCRIPT_KEY = 'cli_script';
    private const string AUTO_OVERLAY_KEY = 'auto_overlay';

    /** @var list<class-string> */
    private static array $registeredRunners = [];

    private static bool $allowDefaultDiscovery = true;

    public static function getExtensionsRoot(string $rootDir): string
    {
        return rtrim($rootDir, '/\\') . self::EXTENSIONS_SUBDIR;
    }

    public static function reset(bool $allowDefaultDiscovery = true): void
    {
        self::$registeredRunners = [];
        self::$allowDefaultDiscovery = $allowDefaultDiscovery;
    }

    /**
     * Discovers extension directories under `extensions/*`, loads `autoload.php` and `extension.php` manifests.
     *
     * @return list<array{
     *     dir: string,
     *     runner_class: string,
     *     config_file: string,
     *     cli_script: string,
     *     auto_overlay: bool
     * }>
     * @phpstan-impure
     */
    public static function discoverExtensions(string $rootDir): array
    {
        $extRoot = self::getExtensionsRoot($rootDir);
        if (!is_dir($extRoot)) {
            return [];
        }

        $entries = scandir($extRoot);
        if ($entries === false) {
            return [];
        }

        sort($entries);
        $descriptors = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }
            $dir = $extRoot . '/' . $entry;
            $descriptor = self::loadSingleExtensionDirectory($dir);
            if ($descriptor !== null) {
                $descriptors[] = $descriptor;
            }
        }

        return $descriptors;
    }

    /** @phpstan-impure */
    public static function ensureAutoloaded(string $rootDir): bool
    {
        return self::discoverExtensions($rootDir) !== [];
    }

    /**
     * Resolves optional standalone CLI provisioner script registered by a workspace extension.
     */
    public static function resolveCliProvisionerScript(string $rootDir): ?string
    {
        foreach (self::discoverExtensions($rootDir) as $desc) {
            $script = $desc[self::CLI_SCRIPT_KEY];
            if ($script !== '' && is_file($script)) {
                return $script;
            }
        }

        return null;
    }

    /**
     * Merges optional configuration arrays exported by discovered workspace extensions.
     *
     * @return array<string, mixed>
     */
    public static function loadConfig(string $rootDir): array
    {
        $merged = [];
        foreach (self::discoverExtensions($rootDir) as $desc) {
            $cfgFile = $desc[self::CONFIG_FILE_KEY];
            if ($cfgFile !== '' && is_file($cfgFile)) {
                $loaded = require $cfgFile;
                if (is_array($loaded)) {
                    $merged = array_replace_recursive($merged, $loaded);
                }
            }
        }

        return $merged;
    }

    /**
     * Returns additional Symfony Console commands registered by loaded workspace extensions.
     *
     * @return list<\Symfony\Component\Console\Command\Command>
     */
    public static function getConsoleCommands(): array
    {
        self::ensureDefaultDiscoveredIfEmpty();
        $commands = [];
        foreach (self::$registeredRunners as $runnerClass) {
            $callable = [$runnerClass, 'getConsoleCommands'];
            if (is_callable($callable)) {
                $res = $callable();
                if (is_array($res)) {
                    $commands = [...$commands, ...array_values($res)];
                }
            }
        }

        return $commands;
    }

    /**
     * Returns the first optional security fallback provider registered by a workspace extension, if any.
     */
    public static function getSecurityFallbackProvider(): ?object
    {
        self::ensureDefaultDiscoveredIfEmpty();
        foreach (self::$registeredRunners as $runnerClass) {
            $callable = [$runnerClass, 'getSecurityFallbackProvider'];
            if (is_callable($callable)) {
                $res = $callable();
                if (is_object($res)) {
                    return $res;
                }
            }
        }

        return null;
    }

    /**
     * Returns optional HTTP route dispatchers registered by loaded workspace extensions.
     *
     * @return list<ModuleRouteDispatcherInterface>
     */
    public static function getRouteDispatchers(BootstrapRouteDispatcher $dispatcher): array
    {
        self::ensureDefaultDiscoveredIfEmpty();
        $dispatchers = [];
        foreach (self::$registeredRunners as $runnerClass) {
            $callable = [$runnerClass, 'getRouteDispatchers'];
            if (!is_callable($callable)) {
                continue;
            }
            $res = $callable($dispatcher);
            if (!is_array($res)) {
                continue;
            }
            foreach ($res as $item) {
                if ($item instanceof ModuleRouteDispatcherInterface) {
                    $dispatchers[] = $item;
                }
            }
        }

        return $dispatchers;
    }

    public static function installOptionalModules(PDO $pdo, string $rootDir): void
    {
        self::invokeRunnerHook('installOptionalModules', $rootDir, $pdo, $rootDir);
    }

    public static function uninstallOptionalModules(PDO $pdo, string $rootDir): void
    {
        self::invokeRunnerHook('uninstallOptionalModules', $rootDir, $pdo, $rootDir);
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function runPostInstall(
        PDO $pdo,
        string $rootDir,
        string $profile,
        string $prefix,
        array $options = []
    ): void {
        self::invokeRunnerHook('runForTier', $rootDir, $pdo, $rootDir, $profile, $prefix, $options);
    }

    /**
     * Checks whether any discovered workspace extension opts into automatic production overlay installation.
     */
    public static function hasAutoOverlayExtensions(string $rootDir): bool
    {
        foreach (self::discoverExtensions($rootDir) as $desc) {
            if ($desc[self::AUTO_OVERLAY_KEY]) {
                return true;
            }
        }

        return false;
    }

    /**
     * Executes production overlay hooks registered by workspace extensions for a specific tier.
     *
     * @param array<string, mixed> $options
     */
    public static function runOverlayForTier(
        PDO $pdo,
        string $rootDir,
        string $profile,
        string $prefix,
        array $options = []
    ): void {
        self::invokeRunnerHook('installOverlayForTier', $rootDir, $pdo, $rootDir, $profile, $prefix, $options);
    }

    /**
     * Collects external data migration plugins registered by loaded workspace extensions.
     *
     * @return list<ExternalMigrationPluginInterface>
     */
    public static function getMigrationSourcePlugins(PDO $targetPdo, string $rootDir): array
    {
        self::discoverExtensions($rootDir);
        $plugins = [];
        foreach (self::$registeredRunners as $runnerClass) {
            try {
                $callable = [$runnerClass, 'getMigrationSourcePlugins'];
                if (!is_callable($callable)) {
                    continue;
                }
                $res = $callable($targetPdo, $rootDir);
                if (!is_array($res)) {
                    continue;
                }
                foreach ($res as $plugin) {
                    if ($plugin instanceof ExternalMigrationPluginInterface) {
                        $plugins[] = $plugin;
                    }
                }
            } catch (Exception $e) {
                error_log(
                    sprintf('[WorkspaceExtensionBridge] Migration plugin discovery error: %s', $e->getMessage())
                );
            }
        }

        return $plugins;
    }

    /**
     * @return array{
     *     dir: string,
     *     runner_class: string,
     *     config_file: string,
     *     cli_script: string,
     *     auto_overlay: bool
     * }|null
     */
    private static function loadSingleExtensionDirectory(string $dir): ?array
    {
        if (!is_dir($dir)) {
            return null;
        }

        $autoload = $dir . self::AUTOLOAD_FILENAME;
        $manifest = $dir . self::MANIFEST_FILENAME;
        if (!is_file($autoload) && !is_file($manifest)) {
            return null;
        }

        if (is_file($autoload)) {
            require_once $autoload;
        }

        $parsed = self::parseManifestFile($manifest);
        self::registerRunnerIfPresent($parsed[self::RUNNER_CLASS_KEY]);

        return ['dir' => $dir, ...$parsed];
    }

    /**
     * @return array{runner_class: string, config_file: string, cli_script: string, auto_overlay: bool}
     */
    private static function parseManifestFile(string $manifest): array
    {
        $raw = is_file($manifest) ? include $manifest : null;
        if (!is_array($raw)) {
            return [
                self::RUNNER_CLASS_KEY => '',
                self::CONFIG_FILE_KEY => '',
                self::CLI_SCRIPT_KEY => '',
                self::AUTO_OVERLAY_KEY => false,
            ];
        }

        return [
            self::RUNNER_CLASS_KEY => self::readStringKey($raw, self::RUNNER_CLASS_KEY),
            self::CONFIG_FILE_KEY => self::readStringKey($raw, self::CONFIG_FILE_KEY),
            self::CLI_SCRIPT_KEY => self::readStringKey($raw, self::CLI_SCRIPT_KEY),
            self::AUTO_OVERLAY_KEY => (bool) ($raw[self::AUTO_OVERLAY_KEY] ?? false),
        ];
    }

    /** @param array<mixed, mixed> $raw */
    private static function readStringKey(array $raw, string $key): string
    {
        return is_string($raw[$key] ?? null) ? $raw[$key] : '';
    }

    private static function registerRunnerIfPresent(string $runnerClass): void
    {
        if ($runnerClass === '' || !class_exists($runnerClass)) {
            return;
        }
        if (!in_array($runnerClass, self::$registeredRunners, true)) {
            self::$registeredRunners[] = $runnerClass;
        }
    }

    private static function ensureDefaultDiscoveredIfEmpty(): void
    {
        if (self::$registeredRunners === [] && self::$allowDefaultDiscovery) {
            self::discoverExtensions(dirname(__DIR__, 4));
        }
    }

    private static function invokeRunnerHook(string $method, string $rootDir, mixed ...$args): void
    {
        self::discoverExtensions($rootDir);
        foreach (self::$registeredRunners as $runnerClass) {
            try {
                $callable = [$runnerClass, $method];
                if (is_callable($callable)) {
                    $callable(...$args);
                }
            } catch (Exception $e) {
                error_log(sprintf('[WorkspaceExtensionBridge] Hook %s execution error: %s', $method, $e->getMessage()));
            }
        }
    }
}
