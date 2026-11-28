<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Theme\Domain\Contract;

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Tier\Domain\Model\AppTier;
use BackedEnum;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Central contract and strict OWASP ASVS 5.0 tier-isolated whitelist validator for UI preferences.
 */
final class UiPreferencesContract implements ResettableCacheInterface
{
    public const array ALLOWED_TIERS = ['panel', 'helpdesk', 'crm', 'shop'];
    public const array ALLOWED_THEMES = ['tabler', 'wcag'];
    public const array ALLOWED_THEME_MODES = ['light', 'dark'];
    public const array ALLOWED_DEVICES = ['desktop', 'tablet', 'mobile'];
    public const array ALLOWED_FONT_SIZES = ['small', 'normal', 'large'];
    public const array ALLOWED_LOCALES = ['pl', 'en'];
    public const array ALLOWED_COOKIE_CONSENTS = ['essential', 'functional', 'all'];

    public const string DEFAULT_TIER = 'panel';
    public const string DEFAULT_THEME = 'tabler';
    public const string DEFAULT_THEME_MODE = 'light';
    public const string DEFAULT_DEVICE = 'desktop';
    public const string DEFAULT_FONT_SIZE = 'normal';
    public const string DEFAULT_LOCALE = 'pl';
    public const string SESSION_THEME = 'app_theme';
    public const string SESSION_THEME_MODE = 'app_theme_mode';
    public const string SESSION_DEVICE = 'user_ui_mode';
    public const string SESSION_FONT_SIZE = 'app_font_size';
    public const string SESSION_LOCALE = 'app_locale';
    public const string COOKIE_THEME = 'ui_theme';
    public const string COOKIE_THEME_MODE = 'theme_mode';
    public const string COOKIE_DEVICE = 'ui_mode';
    public const string COOKIE_FONT_SIZE = 'font_size';
    public const string COOKIE_LOCALE = 'locale';
    public const string COOKIE_CONSENT = 'cookie_consent';
    public const int COOKIE_TTL_SECONDS = 31536000;

    /** @var array<string, list<string>> */
    private static array $dynamicTierThemes = [];
    /** @var (callable(string): bool)|null Optional host trust verifier override for tests. */
    private static mixed $hostTrustVerifier = null;

    public static function resetMemoryState(): void
    {
        self::$dynamicTierThemes = [];
        self::$hostTrustVerifier = null;
    }
    /** @param (callable(string): bool)|null $verifier */
    public static function setHostTrustVerifier(?callable $verifier): void
    {
        RuntimeMemoryRegistry::register(self::class);
        self::$hostTrustVerifier = $verifier;
    }
    /** @param list<string> $themeSlugs */
    public static function registerTierAllowedThemes(AppTier|string $tier, array $themeSlugs): void
    {
        RuntimeMemoryRegistry::register(self::class);
        $valid = self::ALLOWED_THEMES;
        foreach ($themeSlugs as $slug) {
            $clean = strtolower(trim($slug));
            if (preg_match('/\A[a-z0-9_-]{2,64}\z/', $clean) === 1) {
                $valid[] = $clean;
            }
        }
        self::$dynamicTierThemes[self::resolveTierName($tier)] = array_values(array_unique($valid));
    }
    /** @return list<string> */
    public static function getAllowedThemesForTier(AppTier|string|null $tier = null): array
    {
        if ($tier === null) {
            return self::ALLOWED_THEMES;
        }
        return self::$dynamicTierThemes[self::resolveTierName($tier)] ?? self::ALLOWED_THEMES;
    }
    public static function isValidTier(mixed $v): bool
    {
        return is_string($v) && in_array($v, self::ALLOWED_TIERS, true);
    }
    public static function isValidThemeMode(mixed $v): bool
    {
        return is_string($v) && in_array($v, self::ALLOWED_THEME_MODES, true);
    }
    public static function isValidDevice(mixed $v): bool
    {
        return is_string($v) && in_array($v, self::ALLOWED_DEVICES, true);
    }
    public static function isValidFontSize(mixed $v): bool
    {
        return is_string($v) && in_array($v, self::ALLOWED_FONT_SIZES, true);
    }
    public static function isValidCookieConsent(mixed $v): bool
    {
        return is_string($v) && in_array($v, self::ALLOWED_COOKIE_CONSENTS, true);
    }
    public static function isValidTheme(mixed $value, AppTier|string|null $tier = null): bool
    {
        return is_string($value) && in_array($value, self::getAllowedThemesForTier($tier), true);
    }
    /** @param list<string> $allowedLocales */
    public static function isValidLocale(mixed $value, array $allowedLocales = self::ALLOWED_LOCALES): bool
    {
        return is_string($value)
            && preg_match('/^[a-z]{2}$/', $value) === 1
            && ($allowedLocales === [] || in_array($value, $allowedLocales, true));
    }

    public static function resolveTierName(mixed ...$candidates): string
    {
        foreach ($candidates as $candidate) {
            $val = $candidate instanceof BackedEnum ? $candidate->value : $candidate;
            if (is_string($val) && self::isValidTier($val)) {
                return $val;
            }
        }
        return self::DEFAULT_TIER;
    }

    /** Resolves canonical tier slug ('panel'|'helpdesk'|'crm'|'shop') from request, URI, or trusted host. */
    public static function resolveTier(
        ?ServerRequestInterface $request = null,
        ?SessionInterface $session = null
    ): string {
        unset($session);
        $prof = defined('AMMONLY_APP_PROFILE') ? strtolower(trim((string) AMMONLY_APP_PROFILE)) : '';
        return self::resolveTierFromAttributes($request)
            ?? self::resolveTierFromUriAndHost($request)
            ?? (self::isValidTier($prof) ? $prof : null)
            ?? self::DEFAULT_TIER;
    }

    private static function resolveTierFromAttributes(?ServerRequestInterface $request): ?string
    {
        $attrVal = ($a = $request?->getAttribute('tier')) instanceof BackedEnum ? $a->value : $a;
        if (is_string($attrVal) && self::isValidTier($attrVal)) {
            return $attrVal;
        }
        $cleanBase = is_string($b = $request?->getAttribute('base_path')) ? strtolower(trim($b, '/')) : '';
        return self::isValidTier($cleanBase) ? $cleanBase : null;
    }

    private static function resolveTierFromUriAndHost(?ServerRequestInterface $request): ?string
    {
        $rawPath = $request !== null ? $request->getUri()->getPath() : (string) ($_SERVER['REQUEST_URI'] ?? '');
        $pathTier = self::extractTierFromPath(\App\Shared\Http\SafeUriParser::extractPath($rawPath, ''));
        if ($pathTier !== null) {
            return $pathTier;
        }
        $ipResolver = ClientIpResolver::fromEnvironment();
        $rawHost = $request !== null ? $ipResolver->resolveHost($request) : $ipResolver->resolveServerHost($_SERVER);
        return ($rawHost !== '' && self::isHostTrusted($rawHost)) ? self::extractTierFromHost($rawHost) : null;
    }

    private static function isHostTrusted(string $host): bool
    {
        if (self::$hostTrustVerifier !== null) {
            return (bool) (self::$hostTrustVerifier)($host);
        }
        return (new \App\Shared\Infrastructure\Security\TrustedDomainService())->isHostTrusted($host);
    }

    /** Builds the tier-isolated cookie / storage key name: `ammonly_{tier}_{key}`. */
    public static function cookieName(string $baseKey, string $tier = self::DEFAULT_TIER): string
    {
        return UiPreferenceCookieWriter::cookieName($baseKey, $tier);
    }

    /** @param array<string, mixed> $cookies */
    public static function readTierCookie(array $cookies, string $baseKey, string $tier = self::DEFAULT_TIER): ?string
    {
        $val = $cookies[self::cookieName($baseKey, $tier)] ?? null;
        return is_string($val) ? $val : null;
    }

    public static function resolveThemeForTier(AppTier|string $tier, mixed ...$candidates): string
    {
        $allowed = self::getAllowedThemesForTier($tier);
        return self::resolveFromWhitelist($allowed, $allowed[0] ?? self::DEFAULT_THEME, $candidates);
    }

    public static function resolveTheme(mixed ...$candidates): string
    {
        if (isset($candidates[0]) && $candidates[0] instanceof AppTier) {
            $tier = array_shift($candidates);
            return self::resolveThemeForTier($tier, ...$candidates);
        }
        return self::resolveFromWhitelist(self::ALLOWED_THEMES, self::DEFAULT_THEME, $candidates);
    }

    public static function resolveThemeMode(mixed ...$candidates): string
    {
        return self::resolveFromWhitelist(self::ALLOWED_THEME_MODES, self::DEFAULT_THEME_MODE, $candidates);
    }
    public static function resolveDevice(mixed ...$candidates): string
    {
        return self::resolveFromWhitelist(self::ALLOWED_DEVICES, self::DEFAULT_DEVICE, $candidates);
    }
    public static function resolveFontSize(mixed ...$candidates): string
    {
        return self::resolveFromWhitelist(self::ALLOWED_FONT_SIZES, self::DEFAULT_FONT_SIZE, $candidates);
    }

    /** @param list<string> $allowedLocales */
    public static function resolveLocale(array $allowedLocales = self::ALLOWED_LOCALES, mixed ...$candidates): string
    {
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && self::isValidLocale($candidate, $allowedLocales)) {
                return $candidate;
            }
        }
        return self::DEFAULT_LOCALE;
    }

    public static function buildSetCookieHeader(
        string $name,
        string $value,
        bool $isSecure = false,
        int $maxAge = self::COOKIE_TTL_SECONDS,
        ?string $tier = null
    ): string {
        return UiPreferenceCookieWriter::buildSetCookieHeader($name, $value, $isSecure, $maxAge, $tier);
    }
    public static function buildClearCookieHeader(string $rawCookieName, bool $isSecure = false): string
    {
        return UiPreferenceCookieWriter::buildClearCookieHeader($rawCookieName, $isSecure);
    }

    /**
     * @param list<string> $allowedLocales
     * @return array{theme: string, theme_mode: string, ui_mode: string, font_size: string, locale: string}
     */
    public static function resolveGuestPreferences(
        ?ServerRequestInterface $request,
        ?SessionInterface $session,
        string $fallbackDevice = self::DEFAULT_DEVICE,
        array $allowedLocales = []
    ): array {
        $t = self::resolveTier($request, $session);
        $q = $request?->getQueryParams() ?? [];
        $c = $request?->getCookieParams() ?? [];
        $rc = static fn(string $k): ?string => self::readTierCookie($c, $k, $t);
        $sg = static fn(string $k): mixed => $session?->get($k);
        $qLoc = $q['lang'] ?? ($q['locale'] ?? null);
        $rawSLoc = (string) ($sg(self::SESSION_LOCALE) ?? ($rc(self::COOKIE_LOCALE) ?? ''));
        $sLoc = ($rawSLoc === '' || self::isValidLocale($rawSLoc, $allowedLocales)) ? $rawSLoc : '';
        $qTh = $q['theme'] ?? ($q['ui_theme'] ?? null);
        $qDv = $q['device'] ?? ($q['ui_mode'] ?? null);
        $qTm = $q['theme_mode'] ?? null;
        $qFs = $q['font_size'] ?? null;
        $fb = $fallbackDevice;
        return [
            'theme'      => self::resolveThemeForTier($t, $qTh, $sg(self::SESSION_THEME), $rc(self::COOKIE_THEME)),
            'theme_mode' => self::resolveThemeMode($qTm, $sg(self::SESSION_THEME_MODE), $rc(self::COOKIE_THEME_MODE)),
            'ui_mode'    => self::resolveDevice($qDv, $sg(self::SESSION_DEVICE), $rc(self::COOKIE_DEVICE), $fb),
            'font_size'  => self::resolveFontSize($qFs, $sg(self::SESSION_FONT_SIZE), $rc(self::COOKIE_FONT_SIZE)),
            'locale'     => self::isValidLocale($qLoc, $allowedLocales) ? (string) $qLoc : $sLoc,
        ];
    }

    /**
     * @param list<string> $allowedLocales
     * @return array{theme: string, theme_mode: string, ui_mode: string, font_size: string, locale: string}
     */
    public static function resolveSubmittedPreferences(
        ServerRequestInterface $request,
        ?SessionInterface $session,
        string $fallbackDevice = self::DEFAULT_DEVICE,
        array $allowedLocales = []
    ): array {
        $tier = self::resolveTier($request, $session);
        $b = (array) $request->getParsedBody();
        $g = self::resolveGuestPreferences($request, $session, $fallbackDevice, $allowedLocales);
        $loc = $b['locale'] ?? null;
        return [
            'theme'      => self::resolveThemeForTier($tier, $b['ui_theme'] ?? ($b['theme'] ?? null), $g['theme']),
            'theme_mode' => self::resolveThemeMode($b['theme_mode'] ?? null, $g['theme_mode']),
            'ui_mode'    => self::resolveDevice($b['ui_mode'] ?? ($b['device'] ?? null), $g['ui_mode']),
            'font_size'  => self::resolveFontSize($b['font_size'] ?? null, $g['font_size']),
            'locale'     => self::isValidLocale($loc, $allowedLocales) ? (string) $loc : $g['locale'],
        ];
    }

    /** @param array<string, string> $prefs */
    public static function storeInSession(
        ?SessionInterface $session,
        array $prefs,
        AppTier|string|null $tier = null
    ): void {
        if ($session === null) {
            return;
        }
        $raw = $prefs['theme'] ?? null;
        $th = $tier !== null ? self::resolveThemeForTier($tier, $raw) : self::resolveTheme($raw);
        $session->set(self::SESSION_THEME, $th);
        $session->set(self::SESSION_THEME_MODE, self::resolveThemeMode($prefs['theme_mode'] ?? null));
        $session->set(self::SESSION_DEVICE, self::resolveDevice($prefs['ui_mode'] ?? null));
        $session->set(self::SESSION_FONT_SIZE, self::resolveFontSize($prefs['font_size'] ?? null));
        if (self::isValidLocale($prefs['locale'] ?? null, [])) {
            $session->set(self::SESSION_LOCALE, (string) $prefs['locale']);
        }
    }

    public static function persistQueryOverrides(?ServerRequestInterface $request, ?SessionInterface $session): void
    {
        if ($request === null || $session === null) {
            return;
        }
        $tier = self::resolveTier($request, $session);
        $q = $request->getQueryParams();
        $map = [
            self::SESSION_THEME      => [self::isValidTheme($t = $q['theme'] ?? ($q['ui_theme'] ?? null), $tier), $t],
            self::SESSION_DEVICE     => [self::isValidDevice($d = $q['device'] ?? ($q['ui_mode'] ?? null)), $d],
            self::SESSION_THEME_MODE => [self::isValidThemeMode($m = $q['theme_mode'] ?? null), $m],
            self::SESSION_FONT_SIZE  => [self::isValidFontSize($f = $q['font_size'] ?? null), $f],
        ];
        foreach ($map as $sKey => [$ok, $val]) {
            if ($ok) {
                $session->set($sKey, (string) $val);
            }
        }
    }

    public static function appendQueryOverrideCookies(
        ResponseInterface $response,
        ?ServerRequestInterface $request,
        ?string $tier = null
    ): ResponseInterface {
        if ($request === null) {
            return $response;
        }
        $t = $tier !== null ? self::resolveTierName($tier) : self::resolveTier($request);
        $q = $request->getQueryParams();
        $sec = ClientIpResolver::isHttps($request);
        foreach (UiPreferenceCookieWriter::collectQueryOverrideCookieHeaders($q, $t, $sec) as $hdr) {
            $response = $response->withAddedHeader('Set-Cookie', $hdr);
        }
        return $response;
    }

    /** @param array<string, string> $prefs */
    public static function appendAllPreferenceCookies(
        ResponseInterface $response,
        array $prefs,
        bool $isSecure = false,
        string $tier = self::DEFAULT_TIER
    ): ResponseInterface {
        $t = self::resolveTierName($tier);
        foreach (UiPreferenceCookieWriter::collectAllPreferenceCookieHeaders($prefs, $t, $isSecure) as $h) {
            $response = $response->withAddedHeader('Set-Cookie', $h);
        }
        return $response;
    }

    /** @param list<string> $allowed @param array<int|string, mixed> $candidates */
    private static function resolveFromWhitelist(array $allowed, string $default, array $candidates): string
    {
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && in_array($candidate, $allowed, true)) {
                return $candidate;
            }
        }
        return $default;
    }
    private static function extractTierFromPath(string $path): ?string
    {
        $n = '/' . ltrim(strtolower($path), '/');
        $n = str_starts_with($n, '/api/v1/') ? '/' . substr($n, 8) : $n;
        $seg = explode('/', ltrim($n, '/'), 2)[0] ?? '';
        return self::isValidTier($seg) ? $seg : null;
    }
    private static function extractTierFromHost(string $host): ?string
    {
        $clean = strtolower(trim(explode(':', $host)[0]));
        foreach (self::ALLOWED_TIERS as $tier) {
            if (str_starts_with($clean, $tier . '.') || str_contains($clean, '.' . $tier . '.')) {
                return $tier;
            }
        }
        return null;
    }
}
