<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Bootstrap\Configurator\ExtensionClassOverlayAutoloader;
use App\Core\Bootstrap\Dispatcher\ModuleRouteDispatcherInterface;
use App\Core\DataExchange\Domain\Contract\ExternalMigrationPluginInterface;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Contract\DomainActionHandlerInterface;
use App\Core\Engine\Domain\Contract\RecordLifecycleHookInterface;
use App\Core\Engine\Domain\Contract\RecordStateLockPolicyInterface;
use App\Core\Grid\Widget\WidgetRendererInterface;
use Exception;
use PDO;
use Symfony\Component\Console\Command\Command;

/**
 * Generic bridge connecting core runtime and installer lifecycle hooks to optional extensions in `extensions/*`.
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
        ExtensionClassOverlayAutoloader::resetMemoryState();
    }

    /**
     * @return list<array{
     *     dir: string, runner_class: string, config_file: string, cli_script: string, auto_overlay: bool
     * }>
     * @phpstan-impure
     */
    public static function discoverExtensions(string $rootDir): array
    {
        ExtensionClassOverlayAutoloader::register($rootDir);
        $descriptors = [];
        foreach (ExtensionClassOverlayAutoloader::orderedExtensionDirs($rootDir) as $extDir) {
            $descriptor = self::loadSingleExtensionDirectory($extDir);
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

    public static function resolveCliProvisionerScript(string $rootDir): ?string
    {
        foreach (self::discoverExtensions($rootDir) as $desc) {
            if ($desc[self::CLI_SCRIPT_KEY] !== '' && is_file($desc[self::CLI_SCRIPT_KEY])) {
                return $desc[self::CLI_SCRIPT_KEY];
            }
        }
        return null;
    }

    /** @return array<string, mixed> */
    public static function loadConfig(string $rootDir): array
    {
        $merged = [];
        foreach (array_reverse(self::discoverExtensions($rootDir)) as $desc) {
            $cfgFile = $desc[self::CONFIG_FILE_KEY];
            if ($cfgFile !== '' && is_file($cfgFile) && is_array($loaded = require $cfgFile)) {
                $merged = array_replace_recursive($merged, $loaded);
            }
        }
        return $merged;
    }

    /** @return list<Command> */
    public static function getConsoleCommands(): array
    {
        /** @var list<Command> */
        return self::collectTypedHookItems('getConsoleCommands', Command::class, null, false);
    }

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

    /** @return list<ModuleRouteDispatcherInterface> */
    public static function getRouteDispatchers(BootstrapRouteDispatcher $d): array {
        /** @var list<ModuleRouteDispatcherInterface> */
        return self::collectTypedHookItems('getRouteDispatchers', ModuleRouteDispatcherInterface::class, null, false,
            $d);
    }
    /** @return list<WidgetRendererInterface> */
    public static function getWidgetRenderers(PDO $pdo, string $tablePrefix): array {
        /** @var list<WidgetRendererInterface> */
        return self::collectTypedHookItems('getWidgetRenderers', WidgetRendererInterface::class, null, false,
            $pdo, $tablePrefix);
    }
    /** @return list<RecordLifecycleHookInterface> */
    public static function getRecordLifecycleHooks(PDO $pdo, string $tablePrefix): array {
        /** @var list<RecordLifecycleHookInterface> */
        return self::collectTypedHookItems('getRecordLifecycleHooks', RecordLifecycleHookInterface::class, null, false,
            $pdo, $tablePrefix);
    }
    /** @return list<DomainActionHandlerInterface> */
    public static function getDomainActionHandlers(
        ?PDO $pdo, string $tablePrefix, ?UniversalCrudServiceInterface $crud = null, ?PermissionGuard $guard = null,
    ): array {
        /** @var list<DomainActionHandlerInterface> */
        return self::collectTypedHookItems('getDomainActionHandlers', DomainActionHandlerInterface::class, null, false,
            $pdo, $tablePrefix, $crud, $guard);
    }

    /** @return list<RecordStateLockPolicyInterface> */
    public static function getRecordStateLockPolicies(?PDO $pdo = null, string $tablePrefix = ''): array
    {
        /** @var list<RecordStateLockPolicyInterface> */
        return self::collectTypedHookItems(
            'getRecordStateLockPolicies',
            RecordStateLockPolicyInterface::class,
            null,
            true,
            $pdo,
            $tablePrefix
        );
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>|null
     */
    public static function renderPdfTemplate(
        object $template,
        string $moduleName,
        int $recordId,
        array $context,
        ?PDO $pdo = null,
        ?string $tablePrefix = null,
    ): ?array {
        self::ensureDefaultDiscoveredIfEmpty();
        foreach (self::$registeredRunners as $runnerClass) {
            try {
                $callable = [$runnerClass, 'renderPdfTemplate'];
                if (is_callable($callable)) {
                    $res = $callable($template, $moduleName, $recordId, $context, $pdo, $tablePrefix);
                    if (is_array($res) && isset($res['body_html']) && is_string($res['body_html'])) {
                        return $res;
                    }
                }
            } catch (Exception $e) {
                error_log('[WorkspaceExtensionBridge] renderPdfTemplate error: ' . $e->getMessage());
            }
        }

        return null;
    }

    public static function installOptionalModules(PDO $pdo, string $rootDir): void
    {
        self::invokeRunnerHook('installOptionalModules', $rootDir, $pdo, $rootDir);
    }
    public static function uninstallOptionalModules(PDO $pdo, string $rootDir): void
    {
        self::invokeRunnerHook('uninstallOptionalModules', $rootDir, $pdo, $rootDir);
    }
    private static function ensureDefaultDiscoveredIfEmpty(): void
    {
        if (self::$registeredRunners === [] && self::$allowDefaultDiscovery) {
            self::discoverExtensions(dirname(__DIR__, 4));
        }
    }

    /** @param array<string, mixed> $options */
    public static function runPostInstall(
        PDO $pdo, string $rootDir, string $profile, string $prefix, array $options = []
    ): void {
        self::invokeRunnerHook('runForTier', $rootDir, $pdo, $rootDir, $profile, $prefix, $options);
    }

    public static function hasAutoOverlayExtensions(string $rootDir): bool
    {
        foreach (self::discoverExtensions($rootDir) as $desc) {
            if ($desc[self::AUTO_OVERLAY_KEY]) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $options */
    public static function runOverlayForTier(
        PDO $pdo, string $rootDir, string $profile, string $prefix, array $options = []
    ): void {
        self::invokeRunnerHook('installOverlayForTier', $rootDir, $pdo, $rootDir, $profile, $prefix, $options);
    }

    /** @return list<mixed> */
    public static function getAnalyticalReports(
        string $rootDir, string $tierName = '', string $tablePrefix = '',
    ): array {
        return self::collectHookItems('getAnalyticalReports', $rootDir, false, $rootDir, $tierName, $tablePrefix);
    }

    /** @return list<ExternalMigrationPluginInterface> */
    public static function getMigrationSourcePlugins(PDO $targetPdo, string $rootDir): array
    {
        /** @var list<ExternalMigrationPluginInterface> */
        return self::collectTypedHookItems(
            'getMigrationSourcePlugins',
            ExternalMigrationPluginInterface::class,
            $rootDir,
            false,
            $targetPdo,
            $rootDir
        );
    }

    /**
     * @param class-string $interfaceClass
     * @return list<object>
     */
    private static function collectTypedHookItems(
        string $method, string $interfaceClass, ?string $rootDir, bool $failClosed = false, mixed ...$args,
    ): array {
        if ($rootDir === null) {
            self::ensureDefaultDiscoveredIfEmpty();
        }
        $items = self::collectHookItems($method, $rootDir, $failClosed, ...$args);

        return array_values(array_filter(
            $items,
            static fn(mixed $item): bool => is_object($item) && is_a($item, $interfaceClass)
        ));
    }

    /** @return list<mixed> */
    private static function collectHookItems(
        string $method, ?string $rootDir, bool $failClosed = false, mixed ...$args,
    ): array {
        if ($rootDir !== null) {
            self::discoverExtensions($rootDir);
        }
        $collected = [];
        foreach (self::$registeredRunners as $runnerClass) {
            try {
                $callable = [$runnerClass, $method];
                if (is_callable($callable)) {
                    $res = $callable(...$args);
                    if (is_array($res)) {
                        $collected = [...$collected, ...array_values($res)];
                    }
                }
            } catch (Exception $e) {
                error_log(sprintf('[WorkspaceExtensionBridge] Hook %s error: %s', $method, $e->getMessage()));
                if ($failClosed) {
                    throw $e;
                }
            }
        }

        return $collected;
    }

    /**
     * @return array{
     *     dir: string, runner_class: string, config_file: string, cli_script: string, auto_overlay: bool
     * }|null
     */
    private static function loadSingleExtensionDirectory(string $dir): ?array
    {
        $autoload = $dir . self::AUTOLOAD_FILENAME;
        $manifest = $dir . self::MANIFEST_FILENAME;
        $isZeroConfig = self::isActiveZeroConfigOverlayDir($dir);
        if (!is_dir($dir) || (!is_file($autoload) && !is_file($manifest) && !$isZeroConfig)) {
            return null;
        }
        if (is_file($autoload)) {
            require_once $autoload;
        }
        $parsed = self::parseManifestFile($manifest, $isZeroConfig);
        self::registerRunnerIfPresent($parsed[self::RUNNER_CLASS_KEY]);

        return ['dir' => $dir, ...$parsed];
    }

    private static function isActiveZeroConfigOverlayDir(string $dir): bool
    {
        $slug = basename($dir);
        if (
            $slug !== ExtensionClassOverlayAutoloader::SLUG_CUSTOM
            && $slug !== ExtensionClassOverlayAutoloader::SLUG_RELEASE
        ) {
            return false;
        }
        foreach (['/overlay', '/src', '/resources', '/Config', '/Modules', '/public'] as $sub) {
            if (!is_link($dir . $sub) && is_dir($dir . $sub)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{runner_class: string, config_file: string, cli_script: string, auto_overlay: bool} */
    private static function parseManifestFile(string $manifest, bool $defaultAutoOverlay = false): array
    {
        $raw = is_file($manifest) ? include $manifest : null;
        if (!is_array($raw)) {
            return [
                self::RUNNER_CLASS_KEY => '', self::CONFIG_FILE_KEY => '',
                self::CLI_SCRIPT_KEY => '', self::AUTO_OVERLAY_KEY => $defaultAutoOverlay,
            ];
        }
        $str = static fn(string $k): string => is_string($raw[$k] ?? null) ? $raw[$k] : '';

        return [
            self::RUNNER_CLASS_KEY => $str(self::RUNNER_CLASS_KEY),
            self::CONFIG_FILE_KEY => $str(self::CONFIG_FILE_KEY),
            self::CLI_SCRIPT_KEY => $str(self::CLI_SCRIPT_KEY),
            self::AUTO_OVERLAY_KEY => (bool) ($raw[self::AUTO_OVERLAY_KEY] ?? $defaultAutoOverlay),
        ];
    }

    private static function registerRunnerIfPresent(string $runnerClass): void
    {
        $valid = $runnerClass !== ''
            && class_exists($runnerClass)
            && !in_array($runnerClass, self::$registeredRunners, true);
        if ($valid) {
            self::$registeredRunners[] = $runnerClass;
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
                error_log(sprintf('[WorkspaceExtensionBridge] Hook %s error: %s', $method, $e->getMessage()));
            }
        }
    }
}
