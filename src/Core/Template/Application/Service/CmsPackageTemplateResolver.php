<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ExtensionClassOverlayAutoloader;
use App\Core\Security\Path\SafeStoragePathResolver;

/**
 * Physical CMS Package Override Resolver.
 *
 * Separates Physical Template Package (`package_code`: `template_cms_pro`, `template_cms_atelier`,
 * `template_cms_bento`, or custom packages) from Database Template Style records (`#1080` `view_templates`).
 * Resolves `cms/themes/{package_slug}/{relative}` overrides when present on disk, falling back to `cms/{relative}`.
 *
 * @package App\Core\Template\Application\Service
 */
final readonly class CmsPackageTemplateResolver
{
    private const string SAFE_PACKAGE_SLUG_PATTERN = '/^[a-z0-9_-]{2,64}$/i';
    private const string SAFE_REL_TWIG_PATTERN = '/^[a-z0-9_\/-]+\.twig$/i';

    /** @var array<string, string> Preset -> physical theme directory fallback when `package_code` is custom. */
    private const array PRESET_THEME_FALLBACK = [
        'orbital-pro'       => 'cms_pro',
        'atelier-editorial' => 'cms_atelier',
        'pulse-bento'       => 'cms_bento',
        'wcag-aaa'          => 'cms_wcag',
    ];

    private const string CMS_THEMES_REL = '/resources/templates/cms/themes';
    private string $themesRoot;
    private string $projectRoot;

    public function __construct(?string $templatesBasePath = null, ?string $projectRoot = null)
    {
        $defaultProjectRoot = dirname(__DIR__, 5);
        $this->projectRoot = $projectRoot ?? ($templatesBasePath === null ? $defaultProjectRoot : '');
        $base = $templatesBasePath ?? $defaultProjectRoot . '/resources/templates';
        $this->themesRoot = rtrim($base, '/\\') . '/cms/themes';
    }

    /**
     * Normalizes a `package_code` (e.g. `template_cms_atelier`) or style `preset` into a physical theme slug.
     */
    public static function normalizeThemeSlug(?string $packageCode, ?string $preset = null): ?string
    {
        $raw = strtolower(trim((string) $packageCode));
        foreach (['template_', 'imported_'] as $prefix) {
            if (str_starts_with($raw, $prefix)) {
                $raw = substr($raw, strlen($prefix));
                break;
            }
        }
        if ($raw !== '' && $raw !== 'custom' && $raw !== 'layout_tabler'
            && preg_match(self::SAFE_PACKAGE_SLUG_PATTERN, $raw) === 1
        ) {
            return $raw;
        }

        $cleanPreset = strtolower(trim((string) $preset));

        return self::PRESET_THEME_FALLBACK[$cleanPreset] ?? null;
    }

    /**
     * Resolves a logical CMS Twig path (e.g. `partials/hero.twig` or `cms/home.twig`) against the active
     * physical package directory (`cms/themes/{slug}/...`), inheriting unmodified partials from the parent theme
     * before falling back to the base `cms/...` template.
     */
    public function resolve(
        string $logicalTwigPath,
        ?string $packageCode = null,
        ?string $preset = null,
        ?string $parentPackageCode = null,
    ): string {
        $relative = $this->normalizeCmsRelativeTwigPath($logicalTwigPath);
        if ($relative === null) {
            return ltrim(trim($logicalTwigPath), '/');
        }

        $fallback = 'cms/' . $relative;
        $slug = self::normalizeThemeSlug($packageCode, $preset);
        $resolved = $slug !== null ? $this->findThemeOverridePath($slug . '/' . $relative) : null;
        if ($resolved === null) {
            $parentSlug = self::normalizeThemeSlug($parentPackageCode, null)
                ?? (self::PRESET_THEME_FALLBACK[strtolower(trim((string) $preset))] ?? null);
            if ($parentSlug !== null && $parentSlug !== $slug) {
                $resolved = $this->findThemeOverridePath($parentSlug . '/' . $relative);
            }
        }

        return $resolved ?? $fallback;
    }

    /**
     * Resolves an optional sandboxed `theme.css` stylesheet inside the active custom theme directory.
     */
    public function resolveCustomStylesheetPath(?string $packageCode = null, ?string $preset = null): ?string
    {
        $slug = self::normalizeThemeSlug($packageCode, $preset);
        if ($slug === null || in_array($slug, self::PRESET_THEME_FALLBACK, true)) {
            return null;
        }

        foreach ($this->collectThemeRoots() as $rootDir) {
            if (!is_link($rootDir) && is_dir($rootDir)) {
                $safeCss = SafeStoragePathResolver::resolve($rootDir, $slug . '/theme.css');
                if ($safeCss !== null && !is_link($safeCss) && is_file($safeCss) && is_readable($safeCss)) {
                    return $safeCss;
                }
            }
        }

        return null;
    }

    private function findThemeOverridePath(string $candidateRel): ?string
    {
        foreach ($this->collectThemeRoots() as $rootDir) {
            if (!is_link($rootDir) && is_dir($rootDir)) {
                $safeFile = SafeStoragePathResolver::resolve($rootDir, $candidateRel);
                if ($safeFile !== null && is_file($safeFile) && is_readable($safeFile)) {
                    return 'cms/themes/' . $candidateRel;
                }
            }
        }

        return null;
    }

    /** @return list<string> */
    private function collectThemeRoots(): array
    {
        $roots = [];
        if ($this->projectRoot !== '') {
            $roots[] = rtrim($this->projectRoot, '/\\') . '/storage/tiers/cms/custom_templates/cms/themes';
            foreach (ExtensionClassOverlayAutoloader::orderedExtensionDirs($this->projectRoot) as $extDir) {
                $roots[] = $extDir . self::CMS_THEMES_REL;
                $roots[] = $extDir . '/overlay' . self::CMS_THEMES_REL;
            }
        }
        $roots[] = $this->themesRoot;

        return $roots;
    }

    private function normalizeCmsRelativeTwigPath(string $rawPath): ?string
    {
        $trimmed = ltrim(trim($rawPath), '/');
        if (
            $trimmed === ''
            || str_contains($trimmed, '..')
            || str_contains($trimmed, '//')
            || str_contains($trimmed, '\\')
            || preg_match(self::SAFE_REL_TWIG_PATTERN, $trimmed) !== 1
        ) {
            return null;
        }

        if (str_starts_with($trimmed, 'cms/themes/')) {
            return null;
        }

        return str_starts_with($trimmed, 'cms/') ? substr($trimmed, 4) : $trimmed;
    }
}
