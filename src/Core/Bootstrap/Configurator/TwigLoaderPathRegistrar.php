<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Configurator;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Profile\Domain\Model\Profile;
use App\Core\Theme\Infrastructure\Twig\ThemeAwareFilesystemLoader;
use App\Core\Theme\ThemeContext;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use Twig\Environment as TwigEnvironment;
use Twig\Loader\FilesystemLoader;
use Yiisoft\Session\SessionInterface;

/**
 * Initializes the tier-aware Twig `Environment` and registers core, theme, module, and imported
 * tier-template (`storage/tiers/{tier}/templates`) namespaces with bounded path discovery caches.
 *
 * @package App\Core\Bootstrap\Configurator
 */
final class TwigLoaderPathRegistrar implements ResettableCacheInterface
{
    private const string PATH_RESOURCES_TEMPLATES = '/resources/templates';
    private const string PATH_RESOURCES_THEMES = '/resources/themes';
    private const string PATH_THEMES_TABLER = '/resources/themes/tabler';
    private const string PATH_THEMES_WCAG = '/resources/themes/wcag';
    private const string SUBPATH_VIEWS = '/views';
    private const string SUBPATH_OVERLAY = '/overlay';
    private const string SUBPATH_PROFILES = '/profiles/';
    private const string GLOB_MODULE_VIEWS_3 = '/*/*/*/Resources/views';
    private const string GLOB_MODULE_VIEWS_2 = '/*/*/Resources/views';
    private const string GLOB_MODULE_VIEWS_1 = '/*/Resources/views';

    /** @var array<string, array<string, string>> */
    private static array $moduleViewDirsCache = [];

    /** @var array<string, array<string, list<string>>> */
    private static array $pluginViewDirsCache = [];

    /** @var array<string, array<string, string>> */
    private static array $templateDirsCache = [];

    public static function resetMemoryState(): void
    {
        self::$moduleViewDirsCache = [];
        self::$pluginViewDirsCache = [];
        self::$templateDirsCache = [];
    }

    public static function createEnvironment(
        string $basePath,
        Profile $activeProfile,
        AppTier $activeTier,
        bool $appDebug,
        ?SessionInterface $session = null,
        ?\App\Core\Engine\Application\Registry\UiTypeRegistry $uiTypeRegistry = null,
    ): TwigEnvironment {
        RuntimeMemoryRegistry::register(self::class);
        $tierPathResolver = new TierStoragePathResolver();
        $importedTemplatesDir = $tierPathResolver->getImportedTemplatesPath($basePath, $activeTier);
        $customTemplatesDir = $tierPathResolver->getCustomTemplatesPath($basePath, $activeTier);
        $hasCustomTemplates = !is_link($customTemplatesDir) && is_dir($customTemplatesDir);
        $orderedExtDirs = ExtensionClassOverlayAutoloader::orderedExtensionDirs($basePath);
        [$extTemplatePaths, $extThemesRoots] = self::collectExtensionTemplateAndThemeRoots(
            $orderedExtDirs,
            $activeProfile->name
        );

        $templatePaths = [
            ...($hasCustomTemplates ? [$customTemplatesDir] : []),
            ...$extTemplatePaths,
            ...($activeProfile->hasViews() ? [$activeProfile->viewsPath] : []),
            $basePath . self::PATH_THEMES_TABLER . self::SUBPATH_VIEWS,
            $basePath . self::PATH_THEMES_TABLER,
            $basePath . self::PATH_RESOURCES_TEMPLATES,
        ];

        $themeContext = new ThemeContext(session: $session);
        $loader = new ThemeAwareFilesystemLoader(
            $templatePaths,
            null,
            $themeContext,
            $basePath . self::PATH_RESOURCES_THEMES,
            $importedTemplatesDir,
            $extThemesRoots,
            [
                $basePath . self::PATH_RESOURCES_TEMPLATES,
                $basePath . self::PATH_THEMES_TABLER . self::SUBPATH_VIEWS,
                $basePath . self::PATH_THEMES_TABLER,
            ]
        );
        if ($activeProfile->hasViews()) {
            $loader->addPath($activeProfile->viewsPath, 'profile');
        }
        self::registerExtensionNamespacePaths($loader, $orderedExtDirs);
        $loader->addPath($basePath . self::PATH_THEMES_TABLER, 'tabler');
        foreach (['wcag' => self::PATH_THEMES_WCAG, 'themes' => self::PATH_RESOURCES_THEMES] as $ns => $tRel) {
            if (is_dir($basePath . $tRel)) {
                $loader->addPath($basePath . $tRel, $ns);
            }
        }
        if (is_dir($importedTemplatesDir)) {
            $loader->addPath($importedTemplatesDir, 'tier_templates');
        }
        if ($hasCustomTemplates) {
            $loader->addPath($customTemplatesDir, 'templates');
            $loader->addPath($customTemplatesDir, 'app');
        }
        $loader->addPath($basePath . self::PATH_RESOURCES_TEMPLATES, 'templates');
        $loader->addPath($basePath . self::PATH_RESOURCES_TEMPLATES, 'app');

        self::registerModuleViewPaths($loader, $basePath, $orderedExtDirs);
        self::registerPluginViewPaths($loader, $basePath, $orderedExtDirs);
        self::registerTemplateDirPaths($loader, $basePath, $orderedExtDirs);

        $twigCachePath = $tierPathResolver->getTwigCachePath($basePath, profile: $activeProfile->name);
        try {
            SafeDirectory::ensure($twigCachePath, 0755);
            $useTwigCache = $twigCachePath;
        } catch (\Exception) {
            $useTwigCache = false;
        }

        $twig = new TwigEnvironment($loader, [
            'cache' => $useTwigCache,
            'debug' => $appDebug,
            'auto_reload' => $appDebug,
        ]);
        $twig->addExtension(new \App\Core\Translation\Presentation\Twig\LocaleCollateTwigExtension());
        $twig->addExtension(new \App\Core\Template\Infrastructure\Twig\FlagTwigExtension());
        $twig->addExtension(new \App\Core\Template\Infrastructure\Twig\UiValueNormalizerTwigExtension());
        $twig->addExtension(new \App\Core\Template\Infrastructure\Twig\CountryTwigExtension());
        $twig->addExtension(new \App\Core\Engine\Presentation\Twig\TwigSurfaceNavigationExtension());
        $twig->addExtension(new \App\Core\Engine\Presentation\Twig\TwigUiTypeExtension($uiTypeRegistry));

        return $twig;
    }

    /**
     * @param list<string> $orderedExtDirs
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function collectExtensionTemplateAndThemeRoots(array $orderedExtDirs, string $profileName): array
    {
        $templatePaths = [];
        $themeRoots = [];
        foreach (self::expandExtensionBases($orderedExtDirs) as $base) {
            if ($profileName !== '') {
                $profViews = $base . self::SUBPATH_PROFILES . $profileName . self::SUBPATH_VIEWS;
                self::appendRealDir($templatePaths, $profViews);
            }
            self::appendRealDir($templatePaths, $base . self::PATH_THEMES_TABLER . self::SUBPATH_VIEWS);
            self::appendRealDir($templatePaths, $base . self::PATH_THEMES_TABLER);
            self::appendRealDir($templatePaths, $base . self::PATH_RESOURCES_TEMPLATES);
            self::appendRealDir($themeRoots, $base . self::PATH_RESOURCES_THEMES);
            self::appendRealDir($themeRoots, $base . self::PATH_RESOURCES_TEMPLATES . '/cms/themes');
        }

        return [array_values(array_unique($templatePaths)), array_values(array_unique($themeRoots))];
    }

    /** @param list<string> $orderedExtDirs */
    private static function registerExtensionNamespacePaths(FilesystemLoader $loader, array $orderedExtDirs): void
    {
        $map = [
            'tabler'    => self::PATH_THEMES_TABLER,
            'wcag'      => self::PATH_THEMES_WCAG,
            'themes'    => self::PATH_RESOURCES_THEMES,
            'templates' => self::PATH_RESOURCES_TEMPLATES,
            'app'       => self::PATH_RESOURCES_TEMPLATES,
        ];
        foreach (self::expandExtensionBases($orderedExtDirs) as $base) {
            foreach ($map as $ns => $rel) {
                $dir = $base . $rel;
                if (!is_link($dir) && is_dir($dir)) {
                    $loader->addPath($dir, $ns);
                }
            }
        }
    }

    /**
     * @param list<string> $orderedExtDirs
     * @return list<string>
     */
    private static function expandExtensionBases(array $orderedExtDirs): array
    {
        $bases = [];
        foreach ($orderedExtDirs as $extDir) {
            $bases[] = $extDir;
            $bases[] = $extDir . self::SUBPATH_OVERLAY;
        }

        return $bases;
    }

    /** @param list<string> $list */
    private static function appendRealDir(array &$list, string $candidate): void
    {
        if (!is_link($candidate) && is_dir($candidate)) {
            $list[] = $candidate;
        }
    }

    /** @param list<string> $orderedExtDirs */
    private static function registerModuleViewPaths(
        FilesystemLoader $loader,
        string $basePath,
        array $orderedExtDirs,
    ): void {
        if (!isset(self::$moduleViewDirsCache[$basePath])) {
            self::$moduleViewDirsCache[$basePath] = self::discoverModuleViewMap($basePath, $orderedExtDirs);
        }

        foreach (self::$moduleViewDirsCache[$basePath] as $vDir => $modName) {
            $loader->addPath($vDir, $modName);
            $loader->addPath($vDir, strtolower($modName));
        }
    }

    /**
     * @param list<string> $orderedExtDirs
     * @return array<string, string>
     */
    private static function discoverModuleViewMap(string $basePath, array $orderedExtDirs): array
    {
        $roots = [];
        foreach ($orderedExtDirs as $extDir) {
            $roots[] = $extDir . self::SUBPATH_OVERLAY . '/Modules';
            $roots[] = $extDir . '/src/Modules';
            $roots[] = $extDir . '/Modules';
        }
        $roots[] = $basePath . '/src/Modules';

        $dirs = [];
        foreach ($roots as $modRoot) {
            array_push(
                $dirs,
                ...(glob($modRoot . self::GLOB_MODULE_VIEWS_3, GLOB_ONLYDIR) ?: []),
                ...(glob($modRoot . self::GLOB_MODULE_VIEWS_2, GLOB_ONLYDIR) ?: []),
                ...(glob($modRoot . self::GLOB_MODULE_VIEWS_1, GLOB_ONLYDIR) ?: []),
            );
        }

        $resolved = [];
        foreach (array_unique($dirs) as $vDir) {
            if (!is_link($vDir)) {
                $parts = explode('/', str_replace('\\', '/', $vDir));
                $resolved[$vDir] = $parts[count($parts) - 3];
            }
        }

        return $resolved;
    }

    /** @param list<string> $orderedExtDirs */
    private static function registerTemplateDirPaths(
        FilesystemLoader $loader,
        string $basePath,
        array $orderedExtDirs,
    ): void {
        if (!isset(self::$templateDirsCache[$basePath])) {
            $tDirs = [];
            foreach (self::expandExtensionBases($orderedExtDirs) as $base) {
                array_push($tDirs, ...(glob($base . self::PATH_RESOURCES_TEMPLATES . '/*', GLOB_ONLYDIR) ?: []));
            }
            array_push($tDirs, ...(glob($basePath . self::PATH_RESOURCES_TEMPLATES . '/*', GLOB_ONLYDIR) ?: []));
            $resolvedT = [];
            foreach (array_unique($tDirs) as $tDir) {
                if (!is_link($tDir)) {
                    $resolvedT[$tDir] = ucfirst(basename($tDir));
                }
            }
            self::$templateDirsCache[$basePath] = $resolvedT;
        }

        foreach (self::$templateDirsCache[$basePath] as $tDir => $namespace) {
            $loader->addPath($tDir, $namespace);
        }
    }

    /** @param list<string> $orderedExtDirs */
    private static function registerPluginViewPaths(
        FilesystemLoader $loader,
        string $basePath,
        array $orderedExtDirs,
    ): void {
        if (!isset(self::$pluginViewDirsCache[$basePath])) {
            self::$pluginViewDirsCache[$basePath] = self::discoverPluginViewMap($basePath, $orderedExtDirs);
        }
        foreach (self::$pluginViewDirsCache[$basePath] as $ns => $dirs) {
            foreach ($dirs as $pDir) {
                $loader->addPath($pDir, $ns);
            }
        }
    }

    /**
     * @param list<string> $orderedExtDirs
     * @return array<string, list<string>>
     */
    private static function discoverPluginViewMap(string $basePath, array $orderedExtDirs): array
    {
        $roots = [];
        foreach ($orderedExtDirs as $extDir) {
            $roots[] = $extDir . self::SUBPATH_OVERLAY . '/Plugins';
            $roots[] = $extDir . '/src/Plugins';
            $roots[] = $extDir . '/Plugins';
        }
        $roots[] = $basePath . '/src/Plugins';

        $map = [];
        foreach ($roots as $plugRoot) {
            foreach (glob($plugRoot . '/*/*/Resources/views', GLOB_ONLYDIR) ?: [] as $vDir) {
                if (!is_link($vDir)) {
                    $snake = self::resolvePluginKeyFromViewDir($vDir);
                    self::appendPluginViewNamespaceDirs($map, $snake, $vDir, $basePath, $orderedExtDirs);
                }
            }
        }

        return $map;
    }

    private static function resolvePluginKeyFromViewDir(string $viewDir): string
    {
        $pluginDir = dirname($viewDir, 2);
        $pascal = basename($pluginDir);
        $snake = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $pascal));
        $manifestFile = $pluginDir . '/Config/plugin.php';
        if (!is_link($manifestFile) && is_file($manifestFile)) {
            $raw = (static fn(string $f): mixed => include $f)($manifestFile);
            if (is_array($raw) && is_string($raw['key'] ?? null) && trim($raw['key']) !== '') {
                return strtolower(trim($raw['key']));
            }
        }

        return $snake;
    }

    /**
     * @param array<string, list<string>> $map
     * @param list<string>                $orderedExtDirs
     */
    private static function appendPluginViewNamespaceDirs(
        array &$map,
        string $snakeKey,
        string $viewDir,
        string $basePath,
        array $orderedExtDirs,
    ): void {
        $namespaces = ['Plugin_' . $snakeKey, 'plugin_' . $snakeKey];
        if (!isset($map[$namespaces[0]])) {
            $overrideDirs = [];
            foreach (self::expandExtensionBases($orderedExtDirs) as $extBase) {
                self::appendRealDir($overrideDirs, $extBase . self::PATH_RESOURCES_TEMPLATES . '/plugins/' . $snakeKey);
            }
            self::appendRealDir($overrideDirs, $basePath . self::PATH_RESOURCES_TEMPLATES . '/plugins/' . $snakeKey);
            foreach ($namespaces as $ns) {
                $map[$ns] = $overrideDirs;
            }
        }
        foreach ($namespaces as $ns) {
            if (!in_array($viewDir, $map[$ns], true)) {
                $map[$ns][] = $viewDir;
            }
        }
    }
}
