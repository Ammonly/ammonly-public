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

    /**
     * ThemeAwareFilesystemLoader constructor.
     *
     * @param string|array<int, string> $paths Base template paths.
     * @param string|null $rootPath Root filesystem path.
     * @param ThemeContextInterface $themeContext Active theme context.
     * @param string $themesBasePath Absolute path to resources/themes directory.
     * @param string $importedTemplatesBasePath Absolute path to imported tier templates directory.
     * @param list<string> $extensionThemesBasePaths Ordered extension theme roots (`custom` -> `<slug>` -> `release`).
     */
    public function __construct(
        string|array $paths = [],
        ?string $rootPath = null,
        private readonly ThemeContextInterface $themeContext = new \App\Core\Theme\ThemeContext(),
        private readonly string $themesBasePath = '',
        private readonly string $importedTemplatesBasePath = '',
        private readonly array $extensionThemesBasePaths = [],
    ) {
        parent::__construct($paths, $rootPath);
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

        return $this->resolveThemeOverridePath($name) ?? parent::findTemplate($name, $throw);
    }

    private function resolveThemeOverridePath(string $name): ?string
    {
        $activeTheme = $this->themeContext->getActiveTheme();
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
        if ($version !== '') {
            $candidates[] = $baseDir . '/' . $theme . '/' . $version . '/views/' . $rel;
            $candidates[] = $baseDir . '/' . $theme . '/' . $version . '/' . $rel;
        }
        $candidates[] = $baseDir . '/' . $theme . '/views/' . $rel;
        $candidates[] = $baseDir . '/' . $theme . '/layouts/' . $rel;
        $candidates[] = $baseDir . '/' . $theme . '/' . $rel;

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
