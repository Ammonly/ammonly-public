<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Theme\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure Domain Host-Only Set-Cookie header builder for UI preferences.
 *
 * Returns individual `Set-Cookie` header strings so callers always attach them via
 * `withAddedHeader('Set-Cookie', ...)` without overwriting existing session/CSRF cookies.
 */
final readonly class UiPreferenceCookieWriter
{
    /** Builds the tier-isolated cookie / storage key name: `ammonly_{tier}_{key}`. */
    public static function cookieName(string $baseKey, string $tier = UiPreferencesContract::DEFAULT_TIER): string
    {
        $safeTier = UiPreferencesContract::resolveTierName($tier);
        $suffix = match ($baseKey) {
            'theme', 'ui_theme' => UiPreferencesContract::COOKIE_THEME,
            'theme_mode'        => UiPreferencesContract::COOKIE_THEME_MODE,
            'device', 'ui_mode' => UiPreferencesContract::COOKIE_DEVICE,
            'font_size'         => UiPreferencesContract::COOKIE_FONT_SIZE,
            'locale', 'lang'    => UiPreferencesContract::COOKIE_LOCALE,
            'cookie_consent'    => UiPreferencesContract::COOKIE_CONSENT,
            default             => UiPreferencesContract::COOKIE_THEME,
        };

        return "ammonly_{$safeTier}_{$suffix}";
    }

    /** Builds an OWASP ASVS 5.0 compliant Host-Only Set-Cookie header (no Domain attribute). */
    public static function buildSetCookieHeader(
        string $name,
        string $value,
        bool $isSecure = false,
        int $maxAge = UiPreferencesContract::COOKIE_TTL_SECONDS,
        ?string $tier = null
    ): string {
        $isPrefixed = preg_match('/^ammonly_([a-z][a-z0-9_-]{1,23})_/', $name, $m) === 1
            && UiPreferencesContract::isValidTier($m[1]);
        $resolvedName = $isPrefixed
            ? $name
            : self::cookieName($name, $tier ?? UiPreferencesContract::DEFAULT_TIER);
        $sec = $isSecure ? '; Secure' : '';

        return sprintf('%s=%s; Path=/; Max-Age=%d; SameSite=Lax%s', $resolvedName, rawurlencode($value), $maxAge, $sec);
    }

    /** Builds a Host-Only Set-Cookie clearing header. */
    public static function buildClearCookieHeader(string $rawCookieName, bool $isSecure = false): string
    {
        $sec = $isSecure ? '; Secure' : '';

        return sprintf(
            '%s=; Path=/; Max-Age=0; Expires=Thu, 01 Jan 1970 00:00:00 GMT; SameSite=Lax%s',
            $rawCookieName,
            $sec
        );
    }

    /**
     * Collects validated query-override `Set-Cookie` headers (`theme`, `device`).
     *
     * @param array<string, mixed> $queryParams
     * @return list<string>
     */
    public static function collectQueryOverrideCookieHeaders(
        array $queryParams,
        string $resolvedTier,
        bool $isSecure
    ): array {
        $headers = [];
        $theme = $queryParams['theme'] ?? ($queryParams['ui_theme'] ?? null);
        if (UiPreferencesContract::isValidTheme($theme, $resolvedTier)) {
            $headers[] = self::buildSetCookieHeader(
                UiPreferencesContract::COOKIE_THEME,
                (string) $theme,
                $isSecure,
                tier: $resolvedTier
            );
        }

        $device = $queryParams['device'] ?? ($queryParams['ui_mode'] ?? null);
        if (UiPreferencesContract::isValidDevice($device)) {
            $headers[] = self::buildSetCookieHeader(
                UiPreferencesContract::COOKIE_DEVICE,
                (string) $device,
                $isSecure,
                tier: $resolvedTier
            );
        }

        return $headers;
    }

    /**
     * Collects all five tier-scoped preference `Set-Cookie` headers.
     *
     * @param array<string, string> $prefs
     * @return list<string>
     */
    public static function collectAllPreferenceCookieHeaders(
        array $prefs,
        string $resolvedTier,
        bool $isSecure
    ): array {
        $cookies = [
            UiPreferencesContract::COOKIE_DEVICE     => UiPreferencesContract::resolveDevice($prefs['ui_mode'] ?? null),
            UiPreferencesContract::COOKIE_THEME      => UiPreferencesContract::resolveThemeForTier(
                $resolvedTier,
                $prefs['theme'] ?? null
            ),
            UiPreferencesContract::COOKIE_THEME_MODE => UiPreferencesContract::resolveThemeMode(
                $prefs['theme_mode'] ?? null
            ),
            UiPreferencesContract::COOKIE_FONT_SIZE  => UiPreferencesContract::resolveFontSize(
                $prefs['font_size'] ?? null
            ),
            UiPreferencesContract::COOKIE_LOCALE     => UiPreferencesContract::resolveLocale(
                [],
                $prefs['locale'] ?? null
            ),
        ];

        $headers = [];
        foreach ($cookies as $baseKey => $val) {
            $headers[] = self::buildSetCookieHeader($baseKey, $val, $isSecure, tier: $resolvedTier);
        }

        return $headers;
    }
}
