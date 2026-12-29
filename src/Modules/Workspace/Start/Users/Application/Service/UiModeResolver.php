<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * UI Mode Resolver.
 *
 * Resolves and sanitizes the user interface presentation mode strictly from PSR-7 request state
 * and session storage without reading ambient PHP superglobals.
 *
 * @package App\Modules\Workspace\Start\Users\Application\Service
 */
final class UiModeResolver
{
    public const string MODE_STANDARD = 'standard';
    public const string MODE_DESKTOP = 'desktop';
    public const string MODE_TABLET = 'tablet';
    public const string MODE_MOBILE = 'mobile';
    public const string COOKIE_NAME = 'ammonly_panel_ui_mode';
    public const string SESSION_KEY = 'user_ui_mode';
    private const int COOKIE_TTL = 2592000;
    private const string TABLET_REGEX = '/ipad|tablet|playbook|silk|(android(?!.*mobile))/i';
    private const string MOBILE_REGEX = '/iphone|ipod|blackberry|iemobile|opera mini|(android.*mobile)|mobile/i';

    /**
     * Sanitizes requested mode, guaranteeing a valid UI mode string.
     */
    public static function sanitize(string $mode): string
    {
        $normalized = strtolower(trim($mode));
        if ($normalized === self::MODE_MOBILE) {
            return self::MODE_MOBILE;
        }
        if ($normalized === self::MODE_TABLET) {
            return self::MODE_TABLET;
        }

        return self::MODE_DESKTOP;
    }

    /**
     * Detects if the client is visiting from a tablet device (e.g. iPad, Android Tablet).
     */
    public static function isTabletDevice(?ServerRequestInterface $request = null): bool
    {
        $ua = self::readHeader($request, 'User-Agent');
        if ($ua === null || $ua === '') {
            return false;
        }

        return (bool) preg_match(self::TABLET_REGEX, $ua);
    }

    /**
     * Detects if the current client is visiting from a mobile smartphone device.
     */
    public static function isMobileDevice(?ServerRequestInterface $request = null): bool
    {
        if (self::isTabletDevice($request)) {
            return false;
        }

        $secCh = self::readHeader($request, 'Sec-CH-UA-Mobile');
        if ($secCh === '?1') {
            return true;
        }

        $ua = self::readHeader($request, 'User-Agent');

        return $ua !== null && $ua !== '' && (bool) preg_match(self::MOBILE_REGEX, $ua);
    }

    /**
     * Resolves UI mode from PSR-7 request, cookies, session, or device auto-detection fallback.
     */
    public static function resolve(?ServerRequestInterface $request, ?SessionInterface $session): string
    {
        $candidate = self::extractCandidateFromRequest($request)
            ?? self::extractCandidateFromSession($session);

        if ($candidate !== null && $candidate !== '') {
            return self::sanitize($candidate);
        }

        return self::detectDeviceMode($request);
    }

    private static function detectDeviceMode(?ServerRequestInterface $request): string
    {
        if (self::isMobileDevice($request)) {
            return self::MODE_MOBILE;
        }

        return self::isTabletDevice($request) ? self::MODE_TABLET : self::MODE_DESKTOP;
    }

    private static function extractCandidateFromRequest(?ServerRequestInterface $request): ?string
    {
        if ($request === null) {
            return null;
        }

        $tier = UiPreferencesContract::resolveTier($request);
        $candidate = self::extractFromParams($request->getQueryParams());
        if ($candidate !== null) {
            return $candidate;
        }

        return UiPreferencesContract::readTierCookie(
            $request->getCookieParams(),
            UiPreferencesContract::COOKIE_DEVICE,
            $tier,
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function extractFromParams(array $params): ?string
    {
        foreach (['device', 'ui_mode', 'mode'] as $key) {
            if (isset($params[$key]) && is_string($params[$key]) && $params[$key] !== '') {
                return $params[$key];
            }
        }

        return null;
    }

    private static function extractCandidateFromSession(?SessionInterface $session): ?string
    {
        if ($session !== null && $session->has(self::SESSION_KEY)) {
            return (string) $session->get(self::SESSION_KEY);
        }

        return null;
    }

    private static function readHeader(?ServerRequestInterface $request, string $headerName): ?string
    {
        if ($request === null || !$request->hasHeader($headerName)) {
            return null;
        }

        $headerLine = $request->getHeaderLine($headerName);

        return $headerLine !== '' ? $headerLine : null;
    }

    /**
     * Creates Set-Cookie header value for the given UI mode.
     */
    public static function createCookieHeader(
        string $mode,
        string $tier = UiPreferencesContract::DEFAULT_TIER,
        bool $isSecure = false,
    ): string {
        $validMode = self::sanitize($mode);

        return UiPreferencesContract::buildSetCookieHeader(
            UiPreferencesContract::COOKIE_DEVICE,
            $validMode,
            $isSecure,
            self::COOKIE_TTL,
            $tier,
        );
    }
}
