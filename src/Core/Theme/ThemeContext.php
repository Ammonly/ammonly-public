<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Theme;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Theme\Application\Http\UiPreferencesHttpAdapter;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Session\SessionInterface;

/**
 * Request-aware implementation of ThemeContextInterface.
 *
 * Holds and resolves the active theme, color mode, device version, and font size for the current request lifecycle,
 * inspecting active session, cookies, or default settings using strict zero-tolerance validation.
 *
 * @package App\Core\Theme
 */
final class ThemeContext implements ThemeContextInterface
{
    private string $activeTheme = self::THEME_TABLER;
    private string $activeVersion = self::VERSION_DESKTOP;
    private string $activeThemeMode = self::MODE_LIGHT;
    private string $activeFontSize = self::FONT_NORMAL;

    public function __construct(
        string $defaultTheme = self::THEME_TABLER,
        string $defaultVersion = self::VERSION_DESKTOP,
        private readonly ?SessionInterface $session = null,
        string $defaultThemeMode = self::MODE_LIGHT,
        string $defaultFontSize = self::FONT_NORMAL,
        private readonly ?ServerRequestInterface $request = null,
    ) {
        $this->setActiveTheme($defaultTheme);
        $this->setActiveVersion($defaultVersion);
        $this->setActiveThemeMode($defaultThemeMode);
        $this->setActiveFontSize($defaultFontSize);
    }

    /**
     * {@inheritdoc}
     */
    public function getActiveTheme(): string
    {
        $tier = UiPreferencesHttpAdapter::resolveTier($this->request, $this->session);
        $query = $this->request?->getQueryParams() ?? [];
        $cookies = $this->request?->getCookieParams() ?? [];
        $queryTheme = $query['theme'] ?? ($query['ui_theme'] ?? null);
        $sessionTheme = $this->session?->get(UiPreferencesContract::SESSION_THEME);
        $cookieTheme = UiPreferencesContract::readTierCookie($cookies, UiPreferencesContract::COOKIE_THEME, $tier);

        return UiPreferencesContract::resolveTheme(
            $queryTheme,
            $sessionTheme,
            $cookieTheme,
            $this->activeTheme,
        );
    }

    /**
     * {@inheritdoc}
     */
    public function setActiveTheme(string $theme): void
    {
        $this->activeTheme = UiPreferencesContract::isValidTheme($theme)
            ? $theme
            : self::THEME_TABLER;
    }

    /**
     * {@inheritdoc}
     */
    public function getActiveVersion(): string
    {
        $tier = UiPreferencesHttpAdapter::resolveTier($this->request, $this->session);
        $query = $this->request?->getQueryParams() ?? [];
        $cookies = $this->request?->getCookieParams() ?? [];
        $queryVersion = $query['device'] ?? ($query['ui_mode'] ?? null);
        $sessionVersion = $this->session?->get(UiPreferencesContract::SESSION_DEVICE);
        $cookieVersion = UiPreferencesContract::readTierCookie($cookies, UiPreferencesContract::COOKIE_DEVICE, $tier);

        return UiPreferencesContract::resolveDevice(
            $queryVersion,
            $sessionVersion,
            $cookieVersion,
            $this->activeVersion,
        );
    }

    /**
     * {@inheritdoc}
     */
    public function setActiveVersion(string $version): void
    {
        $this->activeVersion = UiPreferencesContract::isValidDevice($version)
            ? $version
            : self::VERSION_DESKTOP;
    }

    /**
     * {@inheritdoc}
     */
    public function getActiveThemeMode(): string
    {
        $tier = UiPreferencesHttpAdapter::resolveTier($this->request, $this->session);
        $query = $this->request?->getQueryParams() ?? [];
        $cookies = $this->request?->getCookieParams() ?? [];
        $queryMode = $query['theme_mode'] ?? null;
        $sessionMode = $this->session?->get(UiPreferencesContract::SESSION_THEME_MODE);
        $cookieMode = UiPreferencesContract::readTierCookie($cookies, UiPreferencesContract::COOKIE_THEME_MODE, $tier);

        return UiPreferencesContract::resolveThemeMode(
            $queryMode,
            $sessionMode,
            $cookieMode,
            $this->activeThemeMode,
        );
    }

    /**
     * {@inheritdoc}
     */
    public function setActiveThemeMode(string $mode): void
    {
        $this->activeThemeMode = UiPreferencesContract::isValidThemeMode($mode)
            ? $mode
            : self::MODE_LIGHT;
    }

    /**
     * {@inheritdoc}
     */
    public function getActiveFontSize(): string
    {
        $tier = UiPreferencesHttpAdapter::resolveTier($this->request, $this->session);
        $query = $this->request?->getQueryParams() ?? [];
        $cookies = $this->request?->getCookieParams() ?? [];
        $queryFont = $query['font_size'] ?? null;
        $sessionFont = $this->session?->get(UiPreferencesContract::SESSION_FONT_SIZE);
        $cookieFont = UiPreferencesContract::readTierCookie($cookies, UiPreferencesContract::COOKIE_FONT_SIZE, $tier);

        return UiPreferencesContract::resolveFontSize(
            $queryFont,
            $sessionFont,
            $cookieFont,
            $this->activeFontSize,
        );
    }

    /**
     * {@inheritdoc}
     */
    public function setActiveFontSize(string $size): void
    {
        $this->activeFontSize = UiPreferencesContract::isValidFontSize($size)
            ? $size
            : self::FONT_NORMAL;
    }

    /**
     * {@inheritdoc}
     */
    public function isMobile(): bool
    {
        return $this->getActiveVersion() === self::VERSION_MOBILE;
    }

    /**
     * {@inheritdoc}
     */
    public function isTablet(): bool
    {
        return $this->getActiveVersion() === self::VERSION_TABLET;
    }
}
