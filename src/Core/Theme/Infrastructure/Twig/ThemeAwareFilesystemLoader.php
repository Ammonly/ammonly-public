<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Theme\Infrastructure\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Theme\ThemeContextInterface;
use Twig\Error\LoaderError;
use Twig\Loader\FilesystemLoader;

/**
 * Theme-Aware Cascading Filesystem Loader for Twig.
 *
 * Intercepts template resolution and checks for theme-specific overrides
 * before falling back to default theme templates.
 *
 * @package App\Core\Theme\Infrastructure\Twig
 */
class ThemeAwareFilesystemLoader extends FilesystemLoader
{
    /**
     * Cache for resolved template file paths.
     *
     * @var array<string, string>
     */
    private array $resolvedCache = [];
    private ?string $shellSlugOverride = null;

    /**
     * ThemeAwareFilesystemLoader constructor.
     *
     * @param string|array<int, string> $paths Base template paths.
     * @param string|null $rootPath Root filesystem path.
     * @param ThemeContextInterface $themeContext Active theme context.
     * @param string $themesBasePath Absolute path to resources/themes directory.
     * @param string $importedTemplatesBasePath Absolute path to imported tier templates directory.
     * @param list<string> $extensionThemesBasePaths Ordered extension theme roots (`custom` -> `<slug>` -> `release`).
     * @param string|list<string> $coreTemplatesBasePath Core-only directory or ordered directories for `@core`.
     */
    public function __construct(
        string|array $paths = [],
        ?string $rootPath = null,
        private readonly ThemeContextInterface $themeContext = new \App\Core\Theme\ThemeContext(),
        private readonly string $themesBasePath = '',
        private readonly string $importedTemplatesBasePath = '',
        private readonly array $extensionThemesBasePaths = [],
        private readonly string|array $coreTemplatesBasePath = '',
    ) {
        parent::__construct($paths, $rootPath);
        $corePaths = [];
        if (is_array($this->coreTemplatesBasePath)) {
            $corePaths = $this->coreTemplatesBasePath;
        } elseif ($this->coreTemplatesBasePath !== '') {
            $corePaths = [$this->coreTemplatesBasePath];
        }
        foreach ($corePaths as $corePath) {
            if ($corePath !== '' && !is_link($corePath) && is_dir($corePath)) {
                $this->addPath($corePath, 'core');
            }
        }
    }

    public function getThemeContext(): ThemeContextInterface
    {
        return $this->themeContext;
    }

    public function getShellSlugOverride(): ?string
    {
        return $this->shellSlugOverride;
    }

    public function setShellSlugOverride(?string $slug): void
    {
        $clean = $slug !== null ? strtolower(trim($slug)) : '';
        if (str_starts_with($clean, 'imported_')) {
            $clean = substr($clean, 9);
        }
        $normalized = ($clean !== '' && $this->isSafeThemeSegment($clean)) ? $clean : null;
        if ($this->shellSlugOverride !== $normalized) {
            $this->shellSlugOverride = $normalized;
            $this->resolvedCache = [];
            $this->cache = [];
            $this->errorCache = [];
        }
    }

    public function getCacheKey(string $name): string
    {
        $path = $this->findTemplate($name);
        if ($path === null) {
            return '';
        }

        return ($this->shellSlugOverride ?? $this->themeContext->getActiveTheme())
            . ':' . $this->themeContext->getActiveVersion()
            . ':' . $path;
    }

    /**
     * Finds the template with cascading theme override priority.
     *
     * @param string $name Template logical path.
     * @param bool $throw Whether to throw exception on missing template.
     * @return string|null Resolved template path.
     */
    protected function findTemplate(string $name, bool $throw = true): ?string
    {
        if ($this->hasPathTraversal($name)) {
            if ($throw) {
                throw new LoaderError(
                    sprintf('Looks like you try to load a template outside configured directories (%s).', $name)
                );
            }

            return null;
        }
        if (str_starts_with($name, '@core/')) {
            return parent::findTemplate($name, $throw);
        }
        $direct = str_starts_with($name, '@tier_templates/')
            ? $this->resolveDirectImportedNamespace($name)
            : null;

        return $direct ?? $this->resolveThemeOverridePath($name) ?? parent::findTemplate($name, $throw);
    }

    private function resolveDirectImportedNamespace(string $name): ?string
    {
        if ($this->importedTemplatesBasePath === '') {
            return null;
        }
        $rel = substr($name, strlen('@tier_templates/'));
        $realBase = !is_link($this->importedTemplatesBasePath) ? realpath($this->importedTemplatesBasePath) : false;
        if ($realBase === false || $rel === '') {
            return null;
        }
        $basePrefix = rtrim($realBase, '/\\') . DIRECTORY_SEPARATOR;
        $candidate = $this->importedTemplatesBasePath . '/' . $rel;
        $realCandidate = !is_link($candidate) ? realpath($candidate) : false;

        return (
            $realCandidate !== false
            && str_starts_with($realCandidate, $basePrefix)
            && is_file($realCandidate)
            && is_readable($realCandidate)
        ) ? $realCandidate : null;
    }

    private function resolveThemeOverridePath(string $name): ?string
    {
        $rawTheme = $this->shellSlugOverride ?? $this->themeContext->getActiveTheme();
        $activeTheme = str_starts_with($rawTheme, 'imported_') ? substr($rawTheme, 9) : $rawTheme;
        $activeVersion = $this->themeContext->getActiveVersion();
        if (!$this->canUseThemeOverride($activeTheme, $activeVersion)) {
            return null;
        }

        $cacheKey = $activeTheme . ':' . $activeVersion . ':' . $name;
        if (isset($this->resolvedCache[$cacheKey])) {
            return $this->resolvedCache[$cacheKey];
        }

        $resolved = $this->findFirstReadableCandidate($activeTheme, $activeVersion, $name);
        if ($resolved !== null) {
            $this->resolvedCache[$cacheKey] = $resolved;
        }

        return $resolved;
    }

    private function canUseThemeOverride(string $activeTheme, string $activeVersion): bool
    {
        $hasAnyRoot = $this->extensionThemesBasePaths !== []
            || $this->importedTemplatesBasePath !== ''
            || ($activeTheme !== ThemeContextInterface::THEME_TABLER && $this->themesBasePath !== '');

        return $hasAnyRoot
            && $this->isSafeThemeSegment($activeTheme)
            && ($activeVersion === '' || $this->isSafeThemeSegment($activeVersion));
    }

    private function findFirstReadableCandidate(string $activeTheme, string $activeVersion, string $name): ?string
    {
        $coreThemeRoot = $activeTheme !== ThemeContextInterface::THEME_TABLER ? $this->themesBasePath : '';
        $roots = array_values(array_filter([
            ...$this->extensionThemesBasePaths,
            $this->importedTemplatesBasePath,
            $coreThemeRoot,
        ]));
        foreach ($roots as $baseDir) {
            $found = $this->resolveCandidateInSingleRoot($baseDir, $activeTheme, $activeVersion, $name);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    private function resolveCandidateInSingleRoot(
        string $baseDir,
        string $activeTheme,
        string $activeVersion,
        string $name,
    ): ?string {
        $realBase = !is_link($baseDir) ? realpath($baseDir) : false;
        if ($realBase === false) {
            return null;
        }
        $basePrefix = rtrim($realBase, '/\\') . DIRECTORY_SEPARATOR;
        foreach ($this->buildCandidatePaths($baseDir, $activeTheme, $activeVersion, $name) as $candidate) {
            $realCandidate = !is_link($candidate) ? realpath($candidate) : false;
            if (
                $realCandidate !== false
                && str_starts_with($realCandidate, $basePrefix)
                && is_file($realCandidate)
                && is_readable($realCandidate)
            ) {
                return $realCandidate;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function buildCandidatePaths(string $baseDir, string $theme, string $version, string $name): array
    {
        $rel = ltrim($name, '/');
        $candidates = [];
        if ($this->importedTemplatesBasePath !== '' && $baseDir === $this->importedTemplatesBasePath) {
            $mappedStems = match ($rel) {
                'layouts/admin_main.twig', 'cms/layout.twig' => ['index'],
                'layouts/popup_window.twig'                   => ['component'],
                'layouts/error.twig'                          => ['error'],
                'layouts/guest_auth.twig'                     => ['login', 'index'],
                default                                       => [],
            };
            foreach ($mappedStems as $stem) {
                $candidates[] = "{$baseDir}/{$theme}/{$stem}.twig";
            }
        }
        if ($version !== '') {
            $candidates[] = $baseDir . '/' . $theme . '/' . $version . '/views/' . $rel;
            $candidates[] = $baseDir . '/' . $theme . '/' . $version . '/' . $rel;
        }
        $candidates[] = $baseDir . '/' . $theme . '/views/' . $rel;
        $candidates[] = $baseDir . '/' . $theme . '/layouts/' . $rel;
        $candidates[] = $baseDir . '/' . $theme . '/' . $rel;
        if (str_starts_with($rel, 'cms/')) {
            $candidates[] = $baseDir . '/' . $theme . '/' . substr($rel, 4);
        } elseif (str_starts_with($rel, 'shop/')) {
            $candidates[] = $baseDir . '/' . $theme . '/' . substr($rel, 5);
        }

        return $candidates;
    }

    private function hasPathTraversal(string $value): bool
    {
        if (str_contains($value, "\0") || str_contains($value, '\\') || str_starts_with($value, '/')) {
            return true;
        }

        foreach (explode('/', $value) as $segment) {
            if ($segment === '..') {
                return true;
            }
        }

        return false;
    }

    private function isSafeThemeSegment(string $segment): bool
    {
        return preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $segment) === 1;
    }
}
