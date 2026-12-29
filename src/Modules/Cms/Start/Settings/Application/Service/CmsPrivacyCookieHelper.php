<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Pure HTTP cookie and masking utilities for Shop Guest & Customer privacy flows.
 *
 * @package App\Modules\Cms\Start\Settings\Application\Service
 */
final readonly class CmsPrivacyCookieHelper
{
    public const string COOKIE_CONSENT = 'ammonly_shop_cookie_consent';
    public const string COOKIE_CONSENT_TIER = 'cookie_consent_shop';
    public const string COOKIE_THEME_MODE = 'ammonly_shop_theme_mode';
    public const string COOKIE_THEME_MODE_TIER = 'theme_mode_shop';
    public const string COOKIE_UI_THEME_TIER = 'ui_theme_shop';
    public const string COOKIE_LOCALE = 'shop_locale';
    public const string COOKIE_LOCALE_TIER = 'locale_shop';
    public const string COOKIE_CURRENCY = 'ammonly_currency';
    public const string COOKIE_COUNTRY = 'shop_country';
    public const string COOKIE_CART = 'ammonly_cart_id';

    private const array OPTIONAL_PREF_COOKIES = [
        self::COOKIE_LOCALE,
        self::COOKIE_LOCALE_TIER,
        'ammonly_shop_locale',
        'ammonly_locale',
        'shop_lang',
        self::COOKIE_CURRENCY,
        'shop_currency',
        'currency_shop',
        self::COOKIE_COUNTRY,
        'country_shop',
        self::COOKIE_THEME_MODE,
        self::COOKIE_THEME_MODE_TIER,
        'theme_mode',
        self::COOKIE_UI_THEME_TIER,
        'ui_theme',
    ];

    /**
     * Parses structured consent from request cookies (`ammonly_shop_cookie_consent` or `cookie_consent_shop`).
     *
     * @return array{
     *     essential: bool,
     *     functional: bool,
     *     analytics: bool,
     *     marketing: bool,
     *     mode: string,
     *     decided: bool,
     *     updated_at: ?string
     * }|null
     */
    public static function parseConsentCookie(ServerRequestInterface $request): ?array
    {
        $cookies = $request->getCookieParams();
        $rawPrimary = $cookies[self::COOKIE_CONSENT] ?? null;
        if (is_string($rawPrimary) && trim($rawPrimary) !== '') {
            $parsed = self::decodeConsentString(trim($rawPrimary));
            if ($parsed !== null) {
                return $parsed;
            }
        }

        $rawTier = $cookies[self::COOKIE_CONSENT_TIER] ?? null;
        if (is_string($rawTier) && trim($rawTier) !== '') {
            return self::decodeConsentString(trim($rawTier));
        }

        return null;
    }

    /**
     * Masks sensitive identifiers (session ID, cart token) before HTML/JSON exposure.
     */
    public static function maskToken(?string $token): ?string
    {
        $clean = trim((string) $token);
        if ($clean === '') {
            return null;
        }
        $len = strlen($clean);
        if ($len <= 8) {
            return substr($clean, 0, 2) . '••••';
        }

        return substr($clean, 0, 6) . '••••' . substr($clean, -4);
    }

    /**
     * @return list<string>
     */
    public static function buildConsentCookies(
        ServerRequestInterface $request,
        array $consent,
        int $ttlSeconds
    ): array {
        $payload = json_encode([
            'essential'  => true,
            'functional' => (bool) ($consent['functional'] ?? false),
            'analytics'  => (bool) ($consent['analytics'] ?? false),
            'marketing'  => (bool) ($consent['marketing'] ?? false),
            'mode'       => (string) ($consent['mode'] ?? 'essential'),
            'updated_at' => (string) ($consent['updated_at'] ?? ''),
        ], JSON_THROW_ON_ERROR);

        return [
            self::buildSetCookie($request, self::COOKIE_CONSENT, $payload, $ttlSeconds, true),
            self::buildSetCookie(
                $request,
                self::COOKIE_CONSENT_TIER,
                (string) ($consent['mode'] ?? 'essential'),
                $ttlSeconds,
                true
            ),
        ];
    }

    /**
     * @return list<string>
     */
    public static function buildPreferenceCookies(
        ServerRequestInterface $request,
        string $locale,
        string $themeMode,
        string $uiTheme,
        int $ttlSeconds
    ): array {
        return [
            self::buildSetCookie($request, self::COOKIE_LOCALE, $locale, $ttlSeconds, true),
            self::buildSetCookie($request, self::COOKIE_LOCALE_TIER, $locale, $ttlSeconds, true),
            self::buildSetCookie($request, self::COOKIE_THEME_MODE, $themeMode, $ttlSeconds, true),
            self::buildSetCookie($request, self::COOKIE_THEME_MODE_TIER, $themeMode, $ttlSeconds, true),
            self::buildSetCookie($request, self::COOKIE_UI_THEME_TIER, $uiTheme, $ttlSeconds, true),
        ];
    }

    /**
     * @return list<string>
     */
    public static function buildExpiredPreferenceCookies(ServerRequestInterface $request): array
    {
        $headers = [];
        foreach (self::OPTIONAL_PREF_COOKIES as $name) {
            $headers[] = self::buildExpiredCookie($request, $name, true);
        }

        return $headers;
    }

    /**
     * @return list<string>
     */
    public static function buildExpiredConsentCookies(ServerRequestInterface $request): array
    {
        return [
            self::buildExpiredCookie($request, self::COOKIE_CONSENT, true),
            self::buildExpiredCookie($request, self::COOKIE_CONSENT_TIER, true),
        ];
    }

    /**
     * Returns a request clone without cookies belonging to the cleared privacy scopes.
     *
     * @param list<string> $clearedScopes
     */
    public static function stripClearedCookies(
        ServerRequestInterface $request,
        array $clearedScopes
    ): ServerRequestInterface {
        $toRemove = [];
        if (in_array('consent', $clearedScopes, true)) {
            $toRemove[] = self::COOKIE_CONSENT;
            $toRemove[] = self::COOKIE_CONSENT_TIER;
        }
        if (in_array('preferences', $clearedScopes, true)) {
            $toRemove = array_merge($toRemove, self::OPTIONAL_PREF_COOKIES);
        }
        if (in_array('cart', $clearedScopes, true)) {
            $toRemove[] = self::COOKIE_CART;
        }

        if ($toRemove === []) {
            return $request;
        }

        return $request->withCookieParams(
            array_diff_key($request->getCookieParams(), array_flip($toRemove))
        );
    }

    public static function buildSetCookie(
        ServerRequestInterface $request,
        string $name,
        string $value,
        int $maxAge,
        bool $httpOnly = true
    ): string {
        $secureFlag = self::isHttpsRequest($request) ? '; Secure' : '';
        $httpOnlyFlag = $httpOnly ? '; HttpOnly' : '';

        return sprintf(
            '%s=%s; Path=/; Max-Age=%d; SameSite=Lax%s%s',
            $name,
            rawurlencode($value),
            max(1, $maxAge),
            $httpOnlyFlag,
            $secureFlag
        );
    }

    public static function buildExpiredCookie(
        ServerRequestInterface $request,
        string $name,
        bool $httpOnly = true
    ): string {
        $secureFlag = self::isHttpsRequest($request) ? '; Secure' : '';
        $httpOnlyFlag = $httpOnly ? '; HttpOnly' : '';

        return sprintf(
            '%s=; Path=/; Max-Age=0; Expires=Thu, 01 Jan 1970 00:00:00 GMT; SameSite=Lax%s%s',
            $name,
            $httpOnlyFlag,
            $secureFlag
        );
    }

    public static function isHttpsRequest(ServerRequestInterface $request): bool
    {
        return \App\Core\Security\Http\ClientIpResolver::isHttps($request);
    }

    /**
     * Emits preference cookies synced from query parameters only when functional cookies are not denied.
     */
    public static function applySynchronizedPreferenceCookies(
        ServerRequestInterface $request,
        ResponseInterface $response
    ): ResponseInterface {
        if ($request->getAttribute('storefront_deny_pref_cookies') === true) {
            return $response;
        }

        $cookieLocale = $request->getAttribute('storefront_set_locale_cookie');
        if (
            is_string($cookieLocale)
            && $cookieLocale !== ''
            && !self::responseHasCookie($response, self::COOKIE_LOCALE)
        ) {
            $response = $response->withAddedHeader(
                'Set-Cookie',
                self::buildSetCookie($request, self::COOKIE_LOCALE, $cookieLocale, 31536000, true)
            );
        }

        $map = [
            'storefront_set_theme_cookie'    => self::COOKIE_THEME_MODE_TIER,
            'storefront_set_ui_theme_cookie' => self::COOKIE_UI_THEME_TIER,
            'storefront_set_currency_cookie' => self::COOKIE_CURRENCY,
            'storefront_set_country_cookie'  => self::COOKIE_COUNTRY,
        ];
        foreach ($map as $attr => $cookieName) {
            $val = $request->getAttribute($attr);
            if (is_string($val) && $val !== '') {
                $response = $response->withAddedHeader(
                    'Set-Cookie',
                    self::buildSetCookie($request, $cookieName, $val, 31536000, true)
                );
            }
        }

        return $response;
    }

    /**
     * @return array{
     *     essential: bool,
     *     functional: bool,
     *     analytics: bool,
     *     marketing: bool,
     *     mode: string,
     *     decided: bool,
     *     updated_at: ?string
     * }|null
     */
    private static function decodeConsentString(string $raw): ?array
    {
        $lower = strtolower($raw);
        if (in_array($lower, ['essential', 'functional', 'all', 'custom'], true)) {
            return self::decodePresetString($lower);
        }

        if (str_starts_with($raw, '{')) {
            return self::decodeJsonConsent($raw);
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodePresetString(string $lower): array
    {
        $isAll = $lower === 'all';
        $isFunc = $isAll || $lower === 'functional';

        return [
            'essential'  => true,
            'functional' => $isFunc,
            'analytics'  => $isAll,
            'marketing'  => $isAll,
            'mode'       => $lower === 'custom' ? 'functional' : $lower,
            'decided'    => true,
            'updated_at' => null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function decodeJsonConsent(string $raw): ?array
    {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        $func = (bool) ($decoded['functional'] ?? false);
        $ana = (bool) ($decoded['analytics'] ?? false);
        $mkt = (bool) ($decoded['marketing'] ?? false);
        $updated = is_string($decoded['updated_at'] ?? null) ? $decoded['updated_at'] : null;

        return [
            'essential'  => true,
            'functional' => $func,
            'analytics'  => $ana,
            'marketing'  => $mkt,
            'mode'       => self::resolveConsentMode($func, $ana, $mkt),
            'decided'    => true,
            'updated_at' => $updated,
        ];
    }

    private static function resolveConsentMode(bool $func, bool $ana, bool $mkt): string
    {
        if ($func && $ana && $mkt) {
            return 'all';
        }

        return ($func || $ana || $mkt) ? 'functional' : 'essential';
    }

    private static function responseHasCookie(ResponseInterface $response, string $cookieName): bool
    {
        $prefix = $cookieName . '=';
        foreach ($response->getHeader('Set-Cookie') as $headerLine) {
            if (str_starts_with(trim($headerLine), $prefix)) {
                return true;
            }
        }

        return false;
    }
}
