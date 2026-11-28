<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Theme;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Theme\Domain\Contract\UiPreferencesContract;

/**
 * Theme Context Manager Contract.
 *
 * Defines methods to query and switch the active presentation theme, color mode, device version, and font size.
 *
 * @package App\Core\Theme
 */
interface ThemeContextInterface
{
    public const string THEME_WCAG = 'wcag';
    public const string THEME_TABLER = 'tabler';

    public const array SUPPORTED_THEMES = UiPreferencesContract::ALLOWED_THEMES;

    public const string VERSION_DESKTOP = 'desktop';
    public const string VERSION_TABLET = 'tablet';
    public const string VERSION_MOBILE = 'mobile';

    public const array SUPPORTED_VERSIONS = UiPreferencesContract::ALLOWED_DEVICES;

    public const string MODE_LIGHT = 'light';
    public const string MODE_DARK = 'dark';

    public const array SUPPORTED_MODES = UiPreferencesContract::ALLOWED_THEME_MODES;

    public const string FONT_SMALL = 'small';
    public const string FONT_NORMAL = 'normal';
    public const string FONT_LARGE = 'large';

    public const array SUPPORTED_FONT_SIZES = UiPreferencesContract::ALLOWED_FONT_SIZES;

    /**
     * Gets the currently active presentation theme identifier ('tabler', 'wcag').
     */
    public function getActiveTheme(): string;

    /**
     * Sets the active presentation theme identifier.
     */
    public function setActiveTheme(string $theme): void;

    /**
     * Gets the currently active theme version / device mode ('desktop', 'tablet', 'mobile').
     */
    public function getActiveVersion(): string;

    /**
     * Sets the active theme version ('desktop', 'tablet', 'mobile').
     */
    public function setActiveVersion(string $version): void;

    /**
     * Gets the currently active color scheme / contrast mode ('light', 'dark').
     */
    public function getActiveThemeMode(): string;

    /**
     * Sets the active color scheme / contrast mode ('light', 'dark').
     */
    public function setActiveThemeMode(string $mode): void;

    /**
     * Gets the currently active font size scale ('small', 'normal', 'large').
     */
    public function getActiveFontSize(): string;

    /**
     * Sets the active font size scale ('small', 'normal', 'large').
     */
    public function setActiveFontSize(string $size): void;

    /**
     * Checks whether the current context is running mobile touch mode.
     */
    public function isMobile(): bool;

    /**
     * Checks whether the current context is running tablet touch mode.
     */
    public function isTablet(): bool;
}
