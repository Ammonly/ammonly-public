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
    private const string PATH_THEMES_TABLER = '/resources/themes/tabler';

    /** @var array<string, array<string, string>> */
    private static array $moduleViewDirsCache = [];

    /** @var array<string, array<string, string>> */
    private static array $templateDirsCache = [];

    public static function resetMemoryState(): void
    {
        self::$moduleViewDirsCache = [];
        self::$templateDirsCache = [];
    }

    public static function createEnvironment(
        string $basePath,
        Profile $activeProfile,
        AppTier $activeTier,
        bool $appDebug,
        ?SessionInterface $session = null,
    ): TwigEnvironment {
        RuntimeMemoryRegistry::register(self::class);
        $tierPathResolver = new TierStoragePathResolver();
        $importedTemplatesDir = $tierPathResolver->getImportedTemplatesPath($basePath, $activeTier);

        $templatePaths = [
            ...($activeProfile->hasViews() ? [$activeProfile->viewsPath] : []),
            $basePath . self::PATH_THEMES_TABLER . '/views',
            $basePath . self::PATH_THEMES_TABLER,
            $basePath . self::PATH_RESOURCES_TEMPLATES,
            ...(glob($basePath . '/extensions/*/resources/templates', GLOB_ONLYDIR) ?: []),
        ];

        $themeContext = new ThemeContext(session: $session);
        $loader = new ThemeAwareFilesystemLoader(
            $templatePaths,
            null,
            $themeContext,
            $basePath . '/resources/themes',
            $importedTemplatesDir
        );
        if ($activeProfile->hasViews()) {
            $loader->addPath($activeProfile->viewsPath, 'profile');
        }
        $loader->addPath($basePath . self::PATH_THEMES_TABLER, 'tabler');
        foreach (['wcag', 'themes'] as $themeDir) {
            $tRel = $themeDir === 'themes' ? '/resources/themes' : '/resources/themes/' . $themeDir;
            $tPath = $basePath . $tRel;
            if (is_dir($tPath)) {
                $loader->addPath($tPath, $themeDir);
            }
        }
        if (is_dir($importedTemplatesDir)) {
            $loader->addPath($importedTemplatesDir, 'tier_templates');
        }
        $loader->addPath($basePath . self::PATH_RESOURCES_TEMPLATES, 'templates');
        $loader->addPath($basePath . self::PATH_RESOURCES_TEMPLATES, 'app');

        self::registerModuleViewPaths($loader, $basePath);
        self::registerTemplateDirPaths($loader, $basePath);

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

        return $twig;
    }

    private static function registerModuleViewPaths(FilesystemLoader $loader, string $basePath): void
    {
        if (!isset(self::$moduleViewDirsCache[$basePath])) {
            $dirs = array_unique([
                ...(glob($basePath . '/src/Modules/*/*/Resources/views', GLOB_ONLYDIR) ?: []),
                ...(glob($basePath . '/src/Modules/*/Resources/views', GLOB_ONLYDIR) ?: []),
                ...(glob($basePath . '/extensions/*/src/Modules/*/*/Resources/views', GLOB_ONLYDIR) ?: []),
            ]);
            $resolved = [];
            foreach ($dirs as $vDir) {
                $parts = explode('/', str_replace('\\', '/', $vDir));
                $resolved[$vDir] = $parts[count($parts) - 3];
            }
            self::$moduleViewDirsCache[$basePath] = $resolved;
        }

        foreach (self::$moduleViewDirsCache[$basePath] as $vDir => $modName) {
            $loader->addPath($vDir, $modName);
            $loader->addPath($vDir, strtolower($modName));
        }
    }

    private static function registerTemplateDirPaths(FilesystemLoader $loader, string $basePath): void
    {
        if (!isset(self::$templateDirsCache[$basePath])) {
            $tDirs = glob($basePath . self::PATH_RESOURCES_TEMPLATES . '/*', GLOB_ONLYDIR) ?: [];
            $resolvedT = [];
            foreach ($tDirs as $tDir) {
                $resolvedT[$tDir] = ucfirst(basename($tDir));
            }
            self::$templateDirsCache[$basePath] = $resolvedT;
        }

        foreach (self::$templateDirsCache[$basePath] as $tDir => $namespace) {
            $loader->addPath($tDir, $namespace);
        }
    }
}
