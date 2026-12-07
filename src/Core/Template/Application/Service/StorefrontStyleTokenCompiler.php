<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/** Sanitizes extended Storefront Theme Studio `style_config` keys and compiles CSP-safe CSS rules. */
final readonly class StorefrontStyleTokenCompiler
{
    /** @var array<string, string> */
    public const array CONTAINER_WIDTHS = [
        'standard' => '1200px', 'wide' => '1360px', 'full' => '1520px',
        'container-lg' => '1200px', 'container-fluid' => '1520px',
    ];
    /** @var list<string> */
    public const array CANONICAL_CONTAINER_SIZES = ['standard', 'wide', 'full'];
    /** @var array<string, array<string, string>> */
    public const array RADIUS_SCALES = [
        'sharp' => [
            '--shop-radius-sm' => '2px', '--shop-radius-md' => '2px', '--shop-radius-lg' => '4px',
            '--shop-radius-xl' => '6px', '--shop-btn-radius' => '2px', '--shop-radius-card' => '4px',
        ],
        'soft' => [
            '--shop-radius-sm' => '6px', '--shop-radius-md' => '8px', '--shop-radius-lg' => '12px',
            '--shop-radius-xl' => '16px', '--shop-btn-radius' => '8px', '--shop-radius-card' => '12px',
        ],
        'rounded' => [
            '--shop-radius-sm' => '8px', '--shop-radius-md' => '12px', '--shop-radius-lg' => '16px',
            '--shop-radius-xl' => '22px', '--shop-btn-radius' => '12px', '--shop-radius-card' => '16px',
        ],
        'pill' => [
            '--shop-radius-sm' => '12px', '--shop-radius-md' => '16px', '--shop-radius-lg' => '22px',
            '--shop-radius-xl' => '28px', '--shop-btn-radius' => '9999px', '--shop-radius-card' => '22px',
        ],
    ];

    private const string SPACE_1_5_REM = '1.5rem';
    /** @var array<string, array<string, string>> */
    public const array DENSITY_SCALES = [
        'compact' => [
            '--shop-density-scale' => '0.82', '--shop-space-3' => '0.625rem', '--shop-space-4' => '0.8125rem',
            '--shop-space-5' => '1rem', '--shop-space-6' => '1.25rem', '--shop-space-7' => self::SPACE_1_5_REM,
            '--shop-space-8' => '2rem', '--shop-space-9' => '2.5rem',
            '--shop-btn-h' => '2.25rem', '--shop-btn-px' => '0.875rem',
        ],
        'comfortable' => [
            '--shop-density-scale' => '1', '--shop-space-4' => '1rem',
            '--shop-space-6' => self::SPACE_1_5_REM, '--shop-space-7' => '2rem',
        ],
        'spacious' => [
            '--shop-density-scale' => '1.18', '--shop-space-3' => '0.875rem', '--shop-space-4' => '1.1875rem',
            '--shop-space-5' => self::SPACE_1_5_REM, '--shop-space-6' => '1.875rem', '--shop-space-7' => '2.5rem',
            '--shop-space-8' => '3rem', '--shop-space-9' => '3.75rem',
            '--shop-btn-h' => '2.75rem', '--shop-btn-px' => self::SPACE_1_5_REM,
        ],
    ];

    /** @var array<string, string> Local self-hosted font stacks (zero external CDNs). */
    public const array FONT_STACKS = [
        'sans'    => "'Roboto',system-ui,-apple-system,\"Segoe UI\",\"Helvetica Neue\",Arial,sans-serif",
        'display' => "'Plus Jakarta Sans','Roboto',system-ui,-apple-system,sans-serif",
        'serif'   => "'Cormorant Garamond',Georgia,\"Times New Roman\",serif",
        'system'  => "system-ui,-apple-system,\"Segoe UI\",\"Helvetica Neue\",Arial,sans-serif",
        'mono'    => "ui-monospace,\"SFMono-Regular\",Menlo,Consolas,\"Liberation Mono\",monospace",
    ];
    /** @var list<string> */
    public const array BUTTON_STYLES = ['solid', 'outline', 'pill'];
    /** @var list<string> */
    public const array DEFAULT_CHROME_OPTIONS = ['inherited', 'card', 'editorial_box', 'bento_tile', 'wcag_frame'];
    /** @var list<string> */
    public const array HOME_SECTION_KEYS = [
        'hero', 'pillars', 'quick_categories', 'merchandising_tabs',
        'categories', 'services', 'brands', 'articles', 'newsletter',
    ];
    /** @var array<string, string> */
    public const array PREVIEW_QUERY_MAP = [
        'preview_primary' => 'color_primary', 'preview_accent' => 'color_accent',
        'preview_primary_dark' => 'color_primary_dark', 'preview_canvas' => 'color_canvas',
        'preview_surface' => 'color_surface', 'preview_font_heading' => 'font_heading',
        'preview_font_body' => 'font_body', 'preview_radius' => 'radius_scale',
        'preview_density' => 'density', 'preview_btn_style' => 'button_style',
        'preview_container' => 'container_size', 'preset' => 'preset',
    ];
    /** @var array<string, list<string>> */
    private const array ENUM_WHITELIST = [
        'theme_mode' => ['light', 'dark', 'auto'], 'button_style' => self::BUTTON_STYLES,
        'container_size' => ['standard', 'wide', 'full', 'container-xl', 'container-lg', 'container-fluid'],
        'radius_scale' => ['sharp', 'soft', 'rounded', 'pill'], 'density' => ['compact', 'comfortable', 'spacious'],
        'font_heading' => ['sans', 'display', 'serif', 'system', 'mono'],
        'font_body' => ['sans', 'display', 'serif', 'system', 'mono'],
        'default_chrome' => self::DEFAULT_CHROME_OPTIONS,
        'hero_variant'   => [
            'clean_commerce', 'orbital_3d', 'editorial_lookbook', 'bento_mosaic', 'wcag_clean', 'default',
        ],
        'card_variant'   => [
            'clean_commerce', 'glass_tech', 'minimal_gallery', 'bento_tile', 'wcag_accessible', 'default',
        ],
        'footer_variant' => ['columns_card', 'editorial_minimal', 'bento_grid', 'wcag_structured', 'default'],
    ];

    private const array COLOR_KEYS = [
        'color_primary', 'color_accent', 'color_primary_dark', 'color_canvas', 'color_surface',
    ];
    private const array BOOLEAN_STYLE_KEYS = [
        'show_topbar', 'show_header', 'show_hero', 'show_footer', 'show_search',
        'show_language_switcher', 'show_cart', 'show_account', 'show_wishlist',
        'show_mobile_bottom_nav', 'show_breadcrumbs', 'show_sidebar', 'show_prev_next',
        'show_catalog_cta', 'show_filters', 'show_toolbar', 'show_product_grid',
        'show_view_switcher', 'show_stepper', 'enable_shell_sidebars',
    ];
    private const string FAVICON_PATH_PATTERN = '/^\/[\w.\/-]{1,245}\.(?:ico|png|svg|webp)$/i';
    private const array PRIMARY_BTN_CLASSES = [
        '.shop-btn--primary', '.btn-shop-primary', '.btn-primary-glow', '.btn-quick-add', '.btn-quick-add-compact',
    ];

    /** Validates a local relative favicon path, rejecting external/protocol-relative URLs and traversal. */
    public static function sanitizeFaviconUrl(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $clean = trim($raw);
        if (
            $clean === ''
            || str_starts_with($clean, '//')
            || str_contains($clean, '..')
            || str_contains($clean, '\\')
            || preg_match(self::FAVICON_PATH_PATTERN, $clean) !== 1
        ) {
            return null;
        }

        return $clean;
    }

    /** @return list<array{key: string, visible: bool}> */
    public static function normalizeHomeSectionsOrder(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $seen = [];
        $out = [];
        foreach ($raw as $entry) {
            $parsed = self::parseSectionEntry($entry);
            if ($parsed === null || isset($seen[$parsed['key']])) {
                continue;
            }
            $seen[$parsed['key']] = true;
            $out[] = $parsed;
        }

        return $out;
    }

    /** @param array<string, mixed> $decoded @return array<string, mixed> */
    public static function sanitizeStyleConfig(array $decoded): array
    {
        $decoded = self::sanitizeColorEntries($decoded);
        $decoded = self::sanitizeEnumEntries($decoded);
        $decoded = self::sanitizeBooleanEntries($decoded);
        if (array_key_exists('favicon_url', $decoded)) {
            $safeFav = self::sanitizeFaviconUrl($decoded['favicon_url']);
            if ($safeFav !== null) {
                $decoded['favicon_url'] = $safeFav;
            } else {
                unset($decoded['favicon_url']);
            }
        }
        if (array_key_exists('home_sections_order', $decoded)) {
            $normSections = self::normalizeHomeSectionsOrder($decoded['home_sections_order']);
            if ($normSections !== []) {
                $decoded['home_sections_order'] = $normSections;
            } else {
                unset($decoded['home_sections_order']);
            }
        }

        return $decoded;
    }

    /** @param array<string, mixed> $styleConfig @return array{rootDecls: list<string>, extraCss: string} */
    public static function compileStyleRules(int $safeId, array $styleConfig): array
    {
        $rootDecls = [];
        $bodyDecls = [];
        $extraCss = '';
        $nonWcag = ":root[data-shop-theme-id=\"{$safeId}\"]:not([data-theme=\"wcag\"])";

        $container = self::normEnum($styleConfig['container_size'] ?? null);
        if (isset(self::CONTAINER_WIDTHS[$container])) {
            $decl = '--shop-container-max:' . self::CONTAINER_WIDTHS[$container];
            $rootDecls[] = $decl;
            $bodyDecls[] = $decl;
        }
        foreach (self::RADIUS_SCALES[self::normEnum($styleConfig['radius_scale'] ?? null)] ?? [] as $prop => $val) {
            $bodyDecls[] = "{$prop}:{$val}";
        }
        foreach (self::DENSITY_SCALES[self::normEnum($styleConfig['density'] ?? null)] ?? [] as $prop => $val) {
            $bodyDecls[] = "{$prop}:{$val}";
        }
        $fontDecls = self::collectFontDeclarations($styleConfig);
        $rootDecls = array_merge($rootDecls, $fontDecls);
        $bodyDecls = array_merge($bodyDecls, $fontDecls);

        $btnStyle = self::normEnum($styleConfig['button_style'] ?? null);
        if ($btnStyle === 'pill') {
            $bodyDecls[] = '--shop-btn-radius:9999px';
        }
        if ($bodyDecls !== []) {
            $extraCss .= $nonWcag . ',' . $nonWcag . ' body{' . implode(';', $bodyDecls) . ";}\n";
        }
        if ($btnStyle === 'outline') {
            $extraCss .= self::compileOutlineButtonRule($nonWcag);
        }

        $surfaceRules = self::compileSurfaceRules($nonWcag, $styleConfig);

        return [
            'rootDecls' => array_merge($rootDecls, $surfaceRules['rootDecls']),
            'extraCss'  => $extraCss . $surfaceRules['css'],
        ];
    }

    /**
     * Builds comma-separated primary button selectors with zero `parent :is(...)` syntax.
     */
    public static function buildPrimaryButtonSelector(string $scopePrefix): string
    {
        $parts = [];
        foreach (self::PRIMARY_BTN_CLASSES as $cls) {
            $parts[] = $scopePrefix . ' ' . $cls;
        }

        return implode(',', $parts);
    }

    /** @return array{key: string, visible: bool}|null */
    private static function parseSectionEntry(mixed $entry): ?array
    {
        $key = '';
        $visible = true;
        if (is_string($entry)) {
            $key = strtolower(trim($entry));
        } elseif (is_array($entry) && is_string($entry['key'] ?? null)) {
            $key = strtolower(trim($entry['key']));
            $visible = !array_key_exists('visible', $entry) || (bool) $entry['visible'];
        }

        return ($key !== '' && in_array($key, self::HOME_SECTION_KEYS, true))
            ? ['key' => $key, 'visible' => $visible]
            : null;
    }

    /** @param array<string, mixed> $decoded @return array<string, mixed> */
    private static function sanitizeColorEntries(array $decoded): array
    {
        foreach (self::COLOR_KEYS as $colorKey) {
            if (array_key_exists($colorKey, $decoded)) {
                $norm = StorefrontColorTokenResolver::normalizeHexColor($decoded[$colorKey]);
                if ($norm !== null) {
                    $decoded[$colorKey] = $norm;
                } else {
                    unset($decoded[$colorKey]);
                }
            }
        }
        return $decoded;
    }

    /** @param array<string, mixed> $decoded @return array<string, mixed> */
    private static function sanitizeEnumEntries(array $decoded): array
    {
        foreach (self::ENUM_WHITELIST as $key => $allowed) {
            if (array_key_exists($key, $decoded)) {
                $val = self::normEnum($decoded[$key]);
                if ($val !== '' && in_array($val, $allowed, true)) {
                    $decoded[$key] = $val;
                } else {
                    unset($decoded[$key]);
                }
            }
        }
        return $decoded;
    }

    /** @param array<string, mixed> $decoded @return array<string, mixed> */
    private static function sanitizeBooleanEntries(array $decoded): array
    {
        foreach (self::BOOLEAN_STYLE_KEYS as $key) {
            if (array_key_exists($key, $decoded)) {
                $parsed = self::parseStrictBool($decoded[$key]);
                if ($parsed !== null) {
                    $decoded[$key] = $parsed;
                } else {
                    unset($decoded[$key]);
                }
            }
        }
        return $decoded;
    }

    private static function parseStrictBool(mixed $val): ?bool
    {
        if (is_bool($val) || $val === 1 || $val === 0) {
            return is_bool($val) ? $val : ($val === 1);
        }
        $norm = is_string($val) ? strtolower(trim($val)) : '';
        if (in_array($norm, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        return in_array($norm, ['0', 'false', 'no', 'off'], true) ? false : null;
    }

    /** @param array<string, mixed> $styleConfig @return list<string> */
    private static function collectFontDeclarations(array $styleConfig): array
    {
        $decls = [];
        $headKey = self::normEnum($styleConfig['font_heading'] ?? null);
        if (isset(self::FONT_STACKS[$headKey])) {
            $stack = self::FONT_STACKS[$headKey];
            $decls[] = "--shop-font-heading:{$stack}";
            $decls[] = "--shop-font-display:{$stack}";
        }
        $bodyKey = self::normEnum($styleConfig['font_body'] ?? null);
        if (isset(self::FONT_STACKS[$bodyKey])) {
            $stack = self::FONT_STACKS[$bodyKey];
            $decls[] = "--shop-font-body:{$stack}";
            $decls[] = "--shop-font-sans:{$stack}";
        }

        return $decls;
    }

    /** @param array<string, mixed> $styleConfig @return array{rootDecls: list<string>, css: string} */
    private static function compileSurfaceRules(string $nonWcag, array $styleConfig): array
    {
        $rootDecls = [];
        $buckets = ['light' => [], 'dark' => []];
        $canvas = StorefrontColorTokenResolver::normalizeHexColor($styleConfig['color_canvas'] ?? null);
        if ($canvas !== null) {
            $rootDecls[] = "--shop-custom-canvas:{$canvas}";
            $mode = StorefrontColorTokenResolver::computeRelativeLuminance($canvas) >= 0.35 ? 'light' : 'dark';
            $buckets[$mode] = array_merge(
                $buckets[$mode],
                ["--shop-bg-canvas:{$canvas}", "--shop-bg-base:{$canvas}", "--tblr-body-bg:{$canvas}"]
            );
        }
        $surface = StorefrontColorTokenResolver::normalizeHexColor($styleConfig['color_surface'] ?? null);
        if ($surface !== null) {
            $rootDecls[] = "--shop-custom-surface:{$surface}";
            $mode = StorefrontColorTokenResolver::computeRelativeLuminance($surface) >= 0.35 ? 'light' : 'dark';
            $buckets[$mode] = array_merge($buckets[$mode], [
                "--shop-bg-surface:{$surface}", "--shop-surface:{$surface}",
                "--shop-bg-surface-solid:{$surface}", "--tblr-bg-surface:{$surface}",
            ]);
        }
        $css = '';
        if ($buckets['light'] !== []) {
            $joined = implode(';', $buckets['light']);
            $css .= $nonWcag . ' body.shop-body-light,' . $nonWcag . " body.shop-body-auto{{$joined};}\n";
        }
        if ($buckets['dark'] !== []) {
            $joined = implode(';', $buckets['dark']);
            $css .= $nonWcag . " body.shop-body-dark{{$joined};}\n"
                . "@media (prefers-color-scheme:dark){{$nonWcag} body.shop-body-auto{{$joined};}}\n";
        }

        return ['rootDecls' => $rootDecls, 'css' => $css];
    }

    private static function compileOutlineButtonRule(string $nonWcag): string
    {
        return self::buildPrimaryButtonSelector($nonWcag)
            . '{--shop-btn-bg:transparent;--shop-btn-fg:var(--shop-color-primary);'
            . '--shop-btn-border:var(--shop-color-primary);--shop-btn-bw:1.5px;'
            . '--shop-btn-bg-hover:var(--shop-color-primary);'
            . '--shop-btn-fg-hover:var(--shop-color-primary-fg);'
            . "--shop-btn-border-hover:var(--shop-color-primary);}\n";
    }

    public static function resolveContainerCssClass(?string $containerSize): string
    {
        return match (self::normEnum($containerSize)) {
            'container-fluid', 'fluid' => 'container-fluid',
            'container-lg'             => 'container-lg',
            default                    => 'container-xl',
        };
    }

    private static function normEnum(mixed $raw): string
    {
        return is_string($raw) ? strtolower(trim($raw)) : '';
    }
}
