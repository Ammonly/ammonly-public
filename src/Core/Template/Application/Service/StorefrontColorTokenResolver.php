<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Normalizes storefront color tokens (`#rgb`, `#rrggbb`, `#rrggbbaa`, or Tabler swatch names from `UIType 6005`)
 * and compiles a CSP-safe external CSS custom-properties sheet eliminating client-side FOUC.
 *
 * @package App\Core\Template\Application\Service
 */
final readonly class StorefrontColorTokenResolver
{
    /** @var array<string, string> Tabler swatch names emitted by `UIType 6005` (`color_picker`). */
    private const array TABLER_SWATCH_MAP = [
        'primary'   => '#206bc4',
        'blue'      => '#206bc4',
        'success'   => '#2fb344',
        'green'     => '#2fb344',
        'warning'   => '#f59f00',
        'orange'    => '#f59f00',
        'danger'    => '#d63939',
        'red'       => '#d63939',
        'info'      => '#4299e1',
        'cyan'      => '#17a2b8',
        'indigo'    => '#4263eb',
        'purple'    => '#ae3ec9',
        'pink'      => '#d6336c',
        'teal'      => '#0ca678',
        'secondary' => '#6c757d',
        'gray'      => '#6c757d',
    ];

    /** @var array<string, string> Native default primary colors per preset (only override when customized). */
    private const array PRESET_NATIVE_PRIMARY = [
        'orbital-pro'       => '#0284c7',
        'atelier-editorial' => '#9a5b32',
        'pulse-bento'       => '#047857',
    ];

    /**
     * Normalizes a hex string or Tabler swatch key into a canonical lowercase 6-digit `#rrggbb` string.
     */
    public static function normalizeHexColor(mixed $raw): ?string
    {
        $clean = is_string($raw) ? strtolower(trim($raw)) : '';
        if ($clean === '') {
            return null;
        }
        if (isset(self::TABLER_SWATCH_MAP[$clean])) {
            return self::TABLER_SWATCH_MAP[$clean];
        }

        $result = null;
        if (preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/', $clean, $m) === 1) {
            $hex = $m[1];
            $result = strlen($hex) === 3
                ? ('#' . $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2])
                : ('#' . substr($hex, 0, 6));
        }

        return $result;
    }

    /**
     * Computes WCAG 2.x relative luminance (`0.0` black .. `1.0` white) for a canonical hex color.
     */
    public static function computeRelativeLuminance(string $hex): float
    {
        [$r, $g, $b] = self::hexToRgb($hex);

        return 0.2126 * self::channelLuminance($r)
            + 0.7152 * self::channelLuminance($g)
            + 0.0722 * self::channelLuminance($b);
    }

    /**
     * Computes accessible text foreground (`#ffffff` or `#090d16`) using WCAG 2.x relative luminance.
     */
    public static function resolveContrastForeground(string $hex): string
    {
        $lum = self::computeRelativeLuminance($hex);
        $contrastWhite = 1.05 / ($lum + 0.05);
        $contrastDark = ($lum + 0.05) / 0.058;

        return $contrastWhite >= $contrastDark ? '#ffffff' : '#090d16';
    }

    /**
     * Darkens (`$factor < 1.0`) or lightens (`$factor > 1.0`) a canonical `#rrggbb` color.
     */
    public static function adjustBrightness(string $hex, float $factor): string
    {
        [$r, $g, $b] = self::hexToRgb($hex);
        $clamp = static fn(int $c): int => max(0, min(255, (int) round($c * $factor)));

        return sprintf('#%02x%02x%02x', $clamp($r), $clamp($g), $clamp($b));
    }

    /**
     * Converts a canonical `#rrggbb` color into a safe `rgba(r, g, b, alpha)` CSS functional value.
     */
    public static function toRgba(string $hex, float $alpha): string
    {
        [$r, $g, $b] = self::hexToRgb($hex);
        $clampedAlpha = max(0.0, min(1.0, $alpha));

        return sprintf('rgba(%d, %d, %d, %.2f)', $r, $g, $b, $clampedAlpha);
    }

    /**
     * Compiles a strictly sanitized external CSS token sheet for the active storefront theme.
     *
     * @param array<string, mixed> $styleConfig
     */
    public static function buildThemeTokensCss(int $themeId, array $styleConfig): string
    {
        $safeId = max(0, $themeId);
        $preset = strtolower(trim((string) ($styleConfig['preset'] ?? '')));
        $nativePrimary = self::PRESET_NATIVE_PRIMARY[$preset] ?? '';
        $primary = self::normalizeHexColor($styleConfig['color_primary'] ?? null);
        $accent = self::normalizeHexColor($styleConfig['color_accent'] ?? null);
        $primaryDark = self::normalizeHexColor($styleConfig['color_primary_dark'] ?? null);
        $isCustomPrimary = $primary !== null && $primary !== $nativePrimary;
        $compiledStyle = StorefrontStyleTokenCompiler::compileStyleRules($safeId, $styleConfig);

        $decls = self::collectStorefrontColorDecls($isCustomPrimary ? $primary : null, $accent, $primaryDark);
        $decls = array_merge($decls, $compiledStyle['rootDecls']);
        if ($decls === [] && $compiledStyle['extraCss'] === '') {
            return "/* Ammonly Storefront Theme Tokens (preset defaults) */\n";
        }

        $sel = ":root[data-shop-theme-id=\"{$safeId}\"]";
        $css = $decls !== [] ? ($sel . '{' . implode(';', $decls) . ";}\n") : '';
        $baseSel = $sel . ':not([data-theme="wcag"])';
        if ($isCustomPrimary) {
            $css .= $baseSel . ' body.shop-body-light,' . $baseSel . ' body.shop-body-auto{'
                . '--shop-color-primary:var(--shop-custom-primary);'
                . '--shop-color-primary-hover:var(--shop-custom-primary-hover);'
                . '--shop-color-primary-fg:var(--shop-custom-primary-fg);'
                . '--shop-color-primary-soft:var(--shop-custom-primary-soft);'
                . "--shop-accent-azure:var(--shop-custom-primary);}\n";
        }
        if ($isCustomPrimary || $primaryDark !== null) {
            $darkBody = '--shop-color-primary:var(--shop-custom-primary-dark);'
                . '--shop-color-primary-hover:var(--shop-custom-primary-dark-hover);'
                . '--shop-color-primary-fg:var(--shop-custom-primary-dark-fg);'
                . '--shop-accent-azure:var(--shop-custom-primary-dark);';
            $css .= $baseSel . " body.shop-body-dark{{$darkBody}}\n"
                . "@media (prefers-color-scheme:dark){{$baseSel} body.shop-body-auto{{$darkBody}}}\n";
        }
        if ($isCustomPrimary) {
            $css .= StorefrontStyleTokenCompiler::buildPrimaryButtonSelector($baseSel)
                . '{--shop-btn-bg:var(--shop-color-primary);'
                . '--shop-btn-border:var(--shop-color-primary);--shop-btn-fg:var(--shop-color-primary-fg);'
                . '--shop-btn-bg-hover:var(--shop-color-primary-hover);'
                . "--shop-btn-border-hover:var(--shop-color-primary-hover);}\n";
        }

        return $css . $compiledStyle['extraCss'];
    }

    /** @return list<string> */
    private static function collectStorefrontColorDecls(
        ?string $primary,
        ?string $accent,
        ?string $primaryDark
    ): array {
        $decls = [];
        if ($primary !== null) {
            $decls[] = "--shop-custom-primary:{$primary}";
            $decls[] = '--shop-custom-primary-hover:' . self::adjustBrightness($primary, 0.86);
            $decls[] = '--shop-custom-primary-fg:' . self::resolveContrastForeground($primary);
            $decls[] = '--shop-custom-primary-soft:' . self::toRgba($primary, 0.12);
            $decls[] = '--shop-custom-primary-ring:' . self::toRgba($primary, 0.28);
        }
        if ($primaryDark !== null) {
            $decls[] = "--shop-custom-primary-dark:{$primaryDark}";
            $decls[] = '--shop-custom-primary-dark-hover:' . self::adjustBrightness($primaryDark, 1.12);
            $decls[] = '--shop-custom-primary-dark-fg:' . self::resolveContrastForeground($primaryDark);
        } elseif ($primary !== null) {
            $decls[] = "--shop-custom-primary-dark:color-mix(in oklch,{$primary} 72%,#ffffff)";
            $decls[] = "--shop-custom-primary-dark-hover:color-mix(in oklch,{$primary} 82%,#ffffff)";
            $decls[] = '--shop-custom-primary-dark-fg:#0b0f17';
        }
        if ($accent !== null) {
            $decls[] = "--shop-custom-accent:{$accent}";
            $decls[] = '--shop-custom-accent-soft:' . self::toRgba($accent, 0.14);
        }

        return $decls;
    }

    /** @var array<string, string> Non-default corner radius overrides (`rounded` = `10px` is in `ammonly.min.css`). */
    private const array CORNER_STYLE_RADII = [
        'sharp' => '4px',
        'pill'  => '16px',
    ];

    /**
     * Checks whether a tier shell template declares any non-default CSS token overrides.
     *
     * @param array<string, mixed> $styleConfig
     */
    public static function hasCustomTierShellTokens(array $styleConfig, string $themeSlug = 'tabler'): bool
    {
        if (strtolower(trim($themeSlug)) === 'wcag') {
            return false;
        }

        return self::collectShellTokenDeclarations($styleConfig) !== [];
    }

    /**
     * Compiles a CSP-safe external CSS token sheet for any tier shell template (`panel`, `helpdesk`, `crm`, `shop`),
     * including standard color/header/sidebar/body/corner overrides and imported theme `params` custom properties.
     *
     * @param array<string, mixed> $styleConfig
     */
    public static function buildTierShellTokensCss(int $templateId, array $styleConfig): string
    {
        $safeId = max(0, $templateId);
        $decls = self::collectShellTokenDeclarations($styleConfig);
        if ($decls === []) {
            return "/* Ammonly Tier Shell Theme Tokens (defaults) */\n";
        }

        $headerBg = self::normalizeHexColor($styleConfig['color_header_bg'] ?? null);
        $sidebarBg = self::normalizeHexColor($styleConfig['color_sidebar_bg'] ?? null);
        $bodyBg = self::normalizeHexColor($styleConfig['color_body_bg'] ?? null);
        $sel = ":root[data-shell-template-id=\"{$safeId}\"]:not([data-theme=\"wcag\"])";
        $css = $sel . '{' . implode(';', $decls) . ";}\n";
        if ($headerBg !== null) {
            $css .= $sel . ' header.navbar,' . $sel . " .page-header-topbar{background-color:var(--ammonly-header-bg);"
                . "color:var(--ammonly-header-fg);}\n";
        }
        if ($sidebarBg !== null) {
            $css .= $sel . " aside.navbar-vertical{background-color:var(--ammonly-sidebar-bg);"
                . "color:var(--ammonly-sidebar-fg);}\n";
        }
        if ($bodyBg !== null) {
            $css .= $sel . " body{background-color:var(--ammonly-body-bg);}\n";
        }

        return $css . self::buildThemeTokensCss($safeId, $styleConfig);
    }

    /**
     * @param array<string, mixed> $styleConfig
     * @return list<string>
     */
    private static function collectShellTokenDeclarations(array $styleConfig): array
    {
        $decls = self::collectPrimaryAndSurfaceDecls($styleConfig);
        $corner = strtolower(trim((string) ($styleConfig['corner_style'] ?? '')));
        if (isset(self::CORNER_STYLE_RADII[$corner])) {
            $decls[] = '--am-shell-radius:' . self::CORNER_STYLE_RADII[$corner];
        }
        foreach ($styleConfig as $rawKey => $rawVal) {
            if (!is_string($rawKey) || preg_match('/^[\w-]{2,48}$/', $rawKey) !== 1) {
                continue;
            }
            $hexVal = self::normalizeHexColor($rawVal);
            if ($hexVal !== null) {
                $kebab = strtolower(str_replace('_', '-', $rawKey));
                $decls[] = "--theme-param-{$kebab}:{$hexVal}";
            }
        }

        return $decls;
    }

    /**
     * @param array<string, mixed> $styleConfig
     * @return list<string>
     */
    private static function collectPrimaryAndSurfaceDecls(array $styleConfig): array
    {
        $decls = [];
        $primary = self::normalizeHexColor($styleConfig['color_primary'] ?? null);
        if ($primary !== null) {
            [$r, $g, $b] = self::hexToRgb($primary);
            $rgb = "{$r}, {$g}, {$b}";
            $hover = self::adjustBrightness($primary, 0.88);
            $fg = self::resolveContrastForeground($primary);
            $decls = array_merge($decls, [
                "--tblr-primary:{$primary}", "--tblr-primary-rgb:{$rgb}",
                "--bs-primary:{$primary}", "--bs-primary-rgb:{$rgb}",
                "--ammonly-shell-primary:{$primary}", "--ammonly-shell-primary-hover:{$hover}",
                "--ammonly-shell-primary-fg:{$fg}", "--am-tier-accent:{$primary}",
                "--am-tier-accent-hover:{$hover}", "--am-tier-accent-rgb:{$rgb}",
            ]);
        }
        $accent = self::normalizeHexColor($styleConfig['color_accent'] ?? null);
        if ($accent !== null) {
            $decls[] = "--ammonly-shell-accent:{$accent}";
        }
        $headerBg = self::normalizeHexColor($styleConfig['color_header_bg'] ?? null);
        if ($headerBg !== null) {
            $decls[] = "--ammonly-header-bg:{$headerBg}";
            $decls[] = '--ammonly-header-fg:' . self::resolveContrastForeground($headerBg);
        }
        $sidebarBg = self::normalizeHexColor($styleConfig['color_sidebar_bg'] ?? null);
        if ($sidebarBg !== null) {
            $decls[] = "--ammonly-sidebar-bg:{$sidebarBg}";
            $decls[] = '--ammonly-sidebar-fg:' . self::resolveContrastForeground($sidebarBg);
        }
        $bodyBg = self::normalizeHexColor($styleConfig['color_body_bg'] ?? null);
        if ($bodyBg !== null) {
            $decls[] = "--ammonly-body-bg:{$bodyBg}";
        }

        return $decls;
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function hexToRgb(string $hex): array
    {
        $norm = self::normalizeHexColor($hex) ?? '#0284c7';

        return [
            (int) hexdec(substr($norm, 1, 2)),
            (int) hexdec(substr($norm, 3, 2)),
            (int) hexdec(substr($norm, 5, 2)),
        ];
    }

    private static function channelLuminance(int $channel): float
    {
        $srgb = $channel / 255.0;

        return $srgb <= 0.03928 ? ($srgb / 12.92) : (($srgb + 0.055) / 1.055) ** 2.4;
    }
}
