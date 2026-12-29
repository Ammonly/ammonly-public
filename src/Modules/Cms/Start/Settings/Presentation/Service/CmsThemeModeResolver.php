<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Application\Service\UserLoginTemplateSyncService;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Core\Theme\Infrastructure\Twig\ThemeAwareFilesystemLoader;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsPrivacyCookieHelper;
use PDO;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * Resolves active storefront visual theme mode ('dark' | 'light') and active language code
 * consistently across all Tier 4 Shop Web controllers and layout services.
 *
 * @package App\Modules\Cms\Start\Settings\Presentation\Service
 */
final readonly class CmsThemeModeResolver
{
    private const array SUPPORTED_LANGUAGES = UiPreferencesContract::ALLOWED_LOCALES;

    /**
     * Resolves active storefront theme mode ('dark' default cosmic mode, 'light' orbital daylight mode).
     */
    public static function resolveThemeMode(
        ServerRequestInterface $request,
        string $default = 'dark',
        ?SessionInterface $session = null
    ): string {
        $query = $request->getQueryParams();
        $attrMode = $request->getAttribute('storefront_theme_mode');
        $sessionMode = $session?->get(UiPreferencesContract::SESSION_THEME_MODE);
        $denyCookies = $request->getAttribute('storefront_deny_pref_cookies') === true;

        $cookieMode = null;
        if (!$denyCookies) {
            $cookies = $request->getCookieParams();
            $legacyCookie = is_string($cookies['ammonly_shop_theme_mode'] ?? null)
                ? $cookies['ammonly_shop_theme_mode']
                : null;
            $cookieMode = $legacyCookie
                ?? UiPreferencesContract::readTierCookie($cookies, 'theme_mode', 'cms');
        }

        $rawMode = $query['theme_mode'] ?? $attrMode ?? $sessionMode ?? $cookieMode ?? $default;

        return UiPreferencesContract::isValidThemeMode($rawMode) ? (string) $rawMode : $default;
    }

    /**
     * Merges resolved `theme_mode` and active master storefront theme keys into `style_config`.
     *
     * @param array<string, mixed> $baseConfig
     * @return array<string, mixed>
     */
    public static function enrichStyleConfig(
        ServerRequestInterface $request,
        array $baseConfig = [],
        ?SessionInterface $session = null
    ): array {
        $baseConfig = self::mergeStorefrontThemeContext($request, $baseConfig);
        $explicit = $baseConfig['theme_mode'] ?? null;
        if (is_string($explicit) && UiPreferencesContract::isValidThemeMode($explicit)) {
            $queryMode = $request->getQueryParams()['theme_mode'] ?? null;
            $attrMode = $request->getAttribute('storefront_theme_mode');
            $sessionMode = $session?->get(UiPreferencesContract::SESSION_THEME_MODE);
            if (
                !UiPreferencesContract::isValidThemeMode($queryMode)
                && !UiPreferencesContract::isValidThemeMode($attrMode)
                && !UiPreferencesContract::isValidThemeMode($sessionMode)
            ) {
                $baseConfig['preset'] = self::resolvePreset($request, $baseConfig);
                return $baseConfig;
            }
        }

        $baseConfig['theme_mode'] = self::resolveThemeMode($request, 'dark', $session);
        $baseConfig['preset'] = self::resolvePreset($request, $baseConfig);

        return $baseConfig;
    }

    /**
     * @param array<string, mixed> $baseConfig
     * @return array<string, mixed>
     */
    private static function mergeStorefrontThemeContext(ServerRequestInterface $request, array $baseConfig): array
    {
        $themeBase = $request->getAttribute('storefront_base_style');
        if (!is_array($themeBase) || $themeBase === []) {
            return $baseConfig;
        }
        $hasOverride = $request->getAttribute('storefront_theme_preview') === true
            || $request->getAttribute('storefront_theme_override') === true;
        if (!$hasOverride) {
            return array_merge($themeBase, $baseConfig);
        }

        $merged = array_merge($themeBase, $baseConfig);
        $isDistractionFree = ($baseConfig['header_variant'] ?? '') === 'minimal_checkout';
        $previewKeys = [
            'preset', 'hero_variant', 'card_variant', 'footer_variant',
            'color_primary', 'color_accent', 'font_family', 'theme_mode', 'show_topbar',
        ];
        foreach ($previewKeys as $key) {
            if (array_key_exists($key, $themeBase)) {
                $merged[$key] = $themeBase[$key];
            }
        }
        if (!$isDistractionFree) {
            if (isset($themeBase['header_variant'])) {
                $merged['header_variant'] = $themeBase['header_variant'];
            }
            if (array_key_exists('show_footer', $themeBase)) {
                $merged['show_footer'] = $themeBase['show_footer'];
            }
        }

        return $merged;
    }

    /**
     * Resolves active white-label industry preset ('clean-retail' | 'industrial-b2b' | 'luxury-minimal' | 'tech-dark').
     *
     * @param array<string, mixed> $baseConfig
     */
    public static function resolvePreset(
        ServerRequestInterface $request,
        array $baseConfig = [],
        string $default = 'clean-retail'
    ): string {
        $queryPreset = $request->getQueryParams()['preset'] ?? null;
        $attrPreset = $request->getAttribute('storefront_preset');
        $cfgPreset = $baseConfig['preset'] ?? null;
        foreach ([$queryPreset, $cfgPreset, $attrPreset] as $candidate) {
            if (is_string($candidate)) {
                $clean = strtolower(trim($candidate));
                if (in_array($clean, CmsConfigService::ALLOWED_PRESETS, true)) {
                    return $clean;
                }
            }
        }

        return in_array($default, CmsConfigService::ALLOWED_PRESETS, true) ? $default : 'clean-retail';
    }

    /**
     * Resolves active two-letter ISO language code against DB-configured languages or default locales.
     *
     * @param list<string>|null $allowedLanguages Active language codes resolved from DB, or null for default.
     */
    public static function resolveLanguageCode(
        ?ServerRequestInterface $request = null,
        string $default = 'pl',
        ?array $allowedLanguages = null
    ): string {
        $allowed = ($allowedLanguages !== null && $allowedLanguages !== [])
            ? array_values(array_map('strtolower', $allowedLanguages))
            : self::SUPPORTED_LANGUAGES;
        $query = $request !== null ? $request->getQueryParams() : [];
        $cookies = $request !== null ? $request->getCookieParams() : [];
        $raw = (string) (
            $query['lang']
            ?? $cookies['ammonly_cms_locale']
            ?? $cookies['ammonly_shop_locale']
            ?? $cookies['ammonly_shop_lang']
            ?? $cookies['ammonly_locale']
            ?? $cookies['app_locale']
            ?? $default
        );
        $short = strtolower(substr(trim($raw), 0, 2));

        return in_array($short, $allowed, true) ? $short : $default;
    }

    public static function resolvePreferredThemeCode(
        ServerRequestInterface $request,
        ?SessionInterface $session,
        bool $denyPrefCookies,
        ?int $customerId,
        ?PDO $pdo = null,
    ): ?string {
        $query = $request->getQueryParams();
        $queryVal = $query['theme'] ?? ($query['ui_theme'] ?? null);
        $sessVal = $session?->get(UiPreferencesContract::SESSION_THEME);
        $cookies = $request->getCookieParams();
        $cookieVal = !$denyPrefCookies
            ? UiPreferencesContract::readTierCookie($cookies, UiPreferencesContract::COOKIE_THEME, 'cms')
            : null;
        foreach ([$queryVal, $sessVal, $cookieVal] as $cand) {
            if (is_string($cand) && trim($cand) !== '' && strtolower(trim($cand)) !== 'tabler') {
                return strtolower(trim($cand));
            }
        }

        return ($customerId !== null && $customerId > 0)
            ? UserLoginTemplateSyncService::loadCmsCustomerTemplate($pdo, CmsTierContext::prefix(), $customerId)
            : null;
    }

    public static function resolveUiTheme(
        ServerRequestInterface $request,
        ?SessionInterface $session,
        bool $denyPrefCookies,
    ): string {
        $rawQuery = $request->getQueryParams()['ui_theme'] ?? null;
        $cleanQuery = is_string($rawQuery) ? strtolower(trim($rawQuery)) : '';
        $qTheme = in_array($cleanQuery, UiPreferencesContract::ALLOWED_THEMES, true) ? $cleanQuery : null;
        $sTheme = $session?->get(UiPreferencesContract::SESSION_THEME);
        $cookies = $request->getCookieParams();
        $cTheme = !$denyPrefCookies
            ? (UiPreferencesContract::readTierCookie($cookies, UiPreferencesContract::COOKIE_THEME, 'cms')
                ?? ($cookies[CmsPrivacyCookieHelper::COOKIE_UI_THEME_TIER] ?? null))
            : null;
        $norm = strtolower(trim((string) ($qTheme ?? $sTheme ?? $cTheme ?? UiPreferencesContract::DEFAULT_THEME)));

        return in_array($norm, UiPreferencesContract::ALLOWED_THEMES, true)
            ? $norm
            : UiPreferencesContract::DEFAULT_THEME;
    }

    /**
     * @param array<string, mixed> $activeTheme
     */
    public static function syncShopShellLoader(?TwigEnvironment $twig, array $activeTheme): void
    {
        $loader = $twig?->getLoader();
        if ($loader instanceof ThemeAwareFilesystemLoader) {
            $pkg = strtolower((string) ($activeTheme['package_code'] ?? ''));
            $slug = (string) ($activeTheme['theme_slug'] ?? '');
            $pkgResolver = \App\Core\Template\Application\Service\CmsPackageTemplateResolver::class;
            $resolvedSlug = $pkgResolver::normalizeThemeSlug($pkg, null) ?? $slug;
            $builtInPackages = [
                '', 'layout_tabler', 'template_cms_pro', 'template_cms_wcag',
                'template_cms_atelier', 'template_cms_bento',
            ];
            $shouldOverride = str_starts_with($pkg, 'imported_')
                || ($pkg !== '' && !in_array($pkg, $builtInPackages, true));
            $effectiveSlug = $resolvedSlug !== '' ? $resolvedSlug : $slug;
            $loader->setShellSlugOverride($shouldOverride ? $effectiveSlug : null);
        }
    }
}
