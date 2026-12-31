<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Theme\Application\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Theme\Domain\Contract\UiPreferenceCookieWriter;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Http\SafeUriParser;
use BackedEnum;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * PSR-7 HTTP and Yii3 Session adapter for pure-domain `UiPreferencesContract`.
 *
 * Keeps `Domain/Contract/UiPreferencesContract` 100% decoupled from `Psr\*` and `Yiisoft\*`
 * framework contracts while resolving trusted-proxy tier claims, query overrides, sessions, and cookies.
 *
 * @package App\Core\Theme\Application\Http
 */
final readonly class UiPreferencesHttpAdapter
{
    public static function resolveTier(
        ?ServerRequestInterface $request = null,
        ?SessionInterface $session = null,
    ): string {
        unset($session);
        $cfgTier = AppTier::tryFromConfiguredProfile();
        $prof = $cfgTier !== null ? $cfgTier->value : '';

        return self::resolveTierFromAttributes($request)
            ?? self::resolveTierFromUriAndHost($request)
            ?? (UiPreferencesContract::isValidTier($prof) ? $prof : null)
            ?? UiPreferencesContract::DEFAULT_TIER;
    }

    /**
     * @param list<string> $allowedLocales
     * @return array{theme: string, theme_mode: string, ui_mode: string, font_size: string, locale: string}
     */
    public static function resolveGuestPreferences(
        ?ServerRequestInterface $request,
        ?SessionInterface $session,
        string $fallbackDevice = UiPreferencesContract::DEFAULT_DEVICE,
        array $allowedLocales = [],
    ): array {
        $tier = self::resolveTier($request, $session);
        $q = $request?->getQueryParams() ?? [];
        $c = $request?->getCookieParams() ?? [];
        $rc = static fn(string $k): ?string => UiPreferencesContract::readTierCookie($c, $k, $tier);
        $sg = static fn(string $k): mixed => $session?->get($k);
        $qLoc = $q['lang'] ?? ($q['locale'] ?? null);
        $rawSLoc = (string) ($sg(UiPreferencesContract::SESSION_LOCALE)
            ?? ($rc(UiPreferencesContract::COOKIE_LOCALE) ?? ''));
        $sLoc = ($rawSLoc === '' || UiPreferencesContract::isValidLocale($rawSLoc, $allowedLocales)) ? $rawSLoc : '';
        $qTh = $q['theme'] ?? ($q['ui_theme'] ?? null);
        $qDv = $q['device'] ?? ($q['ui_mode'] ?? null);

        return [
            'theme'      => UiPreferencesContract::resolveThemeForTier(
                $tier,
                $qTh,
                $sg(UiPreferencesContract::SESSION_THEME),
                $rc(UiPreferencesContract::COOKIE_THEME)
            ),
            'theme_mode' => UiPreferencesContract::resolveThemeMode(
                $q['theme_mode'] ?? null,
                $sg(UiPreferencesContract::SESSION_THEME_MODE),
                $rc(UiPreferencesContract::COOKIE_THEME_MODE)
            ),
            'ui_mode'    => UiPreferencesContract::resolveDevice(
                $qDv,
                $sg(UiPreferencesContract::SESSION_DEVICE),
                $rc(UiPreferencesContract::COOKIE_DEVICE),
                $fallbackDevice
            ),
            'font_size'  => UiPreferencesContract::resolveFontSize(
                $q['font_size'] ?? null,
                $sg(UiPreferencesContract::SESSION_FONT_SIZE),
                $rc(UiPreferencesContract::COOKIE_FONT_SIZE)
            ),
            'locale'     => UiPreferencesContract::isValidLocale($qLoc, $allowedLocales) ? (string) $qLoc : $sLoc,
        ];
    }

    /**
     * @param list<string> $allowedLocales
     * @return array{theme: string, theme_mode: string, ui_mode: string, font_size: string, locale: string}
     */
    public static function resolveSubmittedPreferences(
        ServerRequestInterface $request,
        ?SessionInterface $session,
        string $fallbackDevice = UiPreferencesContract::DEFAULT_DEVICE,
        array $allowedLocales = [],
    ): array {
        $tier = self::resolveTier($request, $session);
        $b = (array) $request->getParsedBody();
        $g = self::resolveGuestPreferences($request, $session, $fallbackDevice, $allowedLocales);
        $loc = $b['locale'] ?? null;

        return [
            'theme'      => UiPreferencesContract::resolveThemeForTier(
                $tier,
                $b['ui_theme'] ?? ($b['theme'] ?? null),
                $g['theme']
            ),
            'theme_mode' => UiPreferencesContract::resolveThemeMode($b['theme_mode'] ?? null, $g['theme_mode']),
            'ui_mode'    => UiPreferencesContract::resolveDevice(
                $b['ui_mode'] ?? ($b['device'] ?? null),
                $g['ui_mode']
            ),
            'font_size'  => UiPreferencesContract::resolveFontSize($b['font_size'] ?? null, $g['font_size']),
            'locale'     => UiPreferencesContract::isValidLocale($loc, $allowedLocales)
                ? (string) $loc
                : $g['locale'],
        ];
    }

    /** @param array<string, string> $prefs */
    public static function storeInSession(
        ?SessionInterface $session,
        array $prefs,
        AppTier|string|null $tier = null,
    ): void {
        if ($session === null) {
            return;
        }
        $raw = $prefs['theme'] ?? null;
        $th = $tier !== null
            ? UiPreferencesContract::resolveThemeForTier($tier, $raw)
            : UiPreferencesContract::resolveTheme($raw);
        $session->set(UiPreferencesContract::SESSION_THEME, $th);
        $session->set(
            UiPreferencesContract::SESSION_THEME_MODE,
            UiPreferencesContract::resolveThemeMode($prefs['theme_mode'] ?? null)
        );
        $session->set(
            UiPreferencesContract::SESSION_DEVICE,
            UiPreferencesContract::resolveDevice($prefs['ui_mode'] ?? null)
        );
        $session->set(
            UiPreferencesContract::SESSION_FONT_SIZE,
            UiPreferencesContract::resolveFontSize($prefs['font_size'] ?? null)
        );
        if (UiPreferencesContract::isValidLocale($prefs['locale'] ?? null, [])) {
            $session->set(UiPreferencesContract::SESSION_LOCALE, (string) $prefs['locale']);
        }
    }

    public static function persistQueryOverrides(?ServerRequestInterface $request, ?SessionInterface $session): void
    {
        if ($request === null || $session === null) {
            return;
        }
        $tier = self::resolveTier($request, $session);
        $q = $request->getQueryParams();
        $t = $q['theme'] ?? ($q['ui_theme'] ?? null);
        $d = $q['device'] ?? ($q['ui_mode'] ?? null);
        $m = $q['theme_mode'] ?? null;
        $f = $q['font_size'] ?? null;
        $map = [
            UiPreferencesContract::SESSION_THEME      => [UiPreferencesContract::isValidTheme($t, $tier), $t],
            UiPreferencesContract::SESSION_DEVICE     => [UiPreferencesContract::isValidDevice($d), $d],
            UiPreferencesContract::SESSION_THEME_MODE => [UiPreferencesContract::isValidThemeMode($m), $m],
            UiPreferencesContract::SESSION_FONT_SIZE  => [UiPreferencesContract::isValidFontSize($f), $f],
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
        ?string $tier = null,
    ): ResponseInterface {
        if ($request === null) {
            return $response;
        }
        $t = $tier !== null ? UiPreferencesContract::resolveTierName($tier) : self::resolveTier($request);
        $headers = UiPreferenceCookieWriter::collectQueryOverrideCookieHeaders(
            $request->getQueryParams(),
            $t,
            ClientIpResolver::isHttps($request)
        );
        foreach ($headers as $hdr) {
            $response = $response->withAddedHeader('Set-Cookie', $hdr);
        }

        return $response;
    }

    /** @param array<string, string> $prefs */
    public static function appendAllPreferenceCookies(
        ResponseInterface $response,
        array $prefs,
        bool $isSecure = false,
        string $tier = UiPreferencesContract::DEFAULT_TIER,
    ): ResponseInterface {
        $t = UiPreferencesContract::resolveTierName($tier);
        foreach (UiPreferenceCookieWriter::collectAllPreferenceCookieHeaders($prefs, $t, $isSecure) as $h) {
            $response = $response->withAddedHeader('Set-Cookie', $h);
        }

        return $response;
    }

    private static function resolveTierFromAttributes(?ServerRequestInterface $request): ?string
    {
        if ($request === null) {
            return null;
        }
        foreach (['tier', 'request_tier', 'app_tier', 'active_tier'] as $attrKey) {
            $a = $request->getAttribute($attrKey);
            $attrVal = ($a instanceof AppTier || $a instanceof BackedEnum) ? $a->value : $a;
            if (is_string($attrVal) && UiPreferencesContract::isValidTier($attrVal)) {
                return $attrVal;
            }
        }
        $cleanBase = is_string($b = $request->getAttribute('base_path')) ? strtolower(trim($b, '/')) : '';

        return UiPreferencesContract::isValidTier($cleanBase) ? $cleanBase : null;
    }

    private static function resolveTierFromUriAndHost(?ServerRequestInterface $request): ?string
    {
        $rawPath = $request !== null ? $request->getUri()->getPath() : (string) ($_SERVER['REQUEST_URI'] ?? '');
        $pathTier = UiPreferencesContract::extractTierFromPath(SafeUriParser::extractPath($rawPath, ''));
        if ($pathTier !== null) {
            return $pathTier;
        }
        $ipResolver = ClientIpResolver::fromEnvironment();
        $rawHost = $request !== null ? $ipResolver->resolveHost($request) : $ipResolver->resolveServerHost($_SERVER);

        return ($rawHost !== '' && UiPreferencesContract::isHostTrustedForTier($rawHost))
            ? AppTier::tryFromHost($rawHost)?->value
            : null;
    }
}
