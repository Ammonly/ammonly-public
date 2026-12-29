<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;

/**
 * Validated request DTO for saving session-bound storefront preferences (locale, theme mode, UI theme).
 *
 * @package App\Modules\Cms\Start\Settings\Application\DTO
 */
final class CmsPrivacyPreferencesDto
{
    #[Length(min: 2, max: 10, skipOnEmpty: true, lessThanMinMessage: 'Locale must be at least 2 characters.')]
    public string $locale = '';

    #[In(['light', 'dark'], skipOnEmpty: true, message: 'Theme mode must be light or dark.')]
    public string $themeMode = '';

    #[In(['tabler', 'wcag'], skipOnEmpty: true, message: 'Unsupported storefront UI theme.')]
    public string $uiTheme = '';

    public function __construct(
        string $locale = '',
        string $themeMode = '',
        string $uiTheme = ''
    ) {
        $this->locale = self::cleanLocale($locale);
        $this->themeMode = self::cleanOption($themeMode);
        $this->uiTheme = self::cleanOption($uiTheme);
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'locale', 'lang'          => $this->locale,
            'theme_mode', 'themeMode' => $this->themeMode,
            'ui_theme', 'uiTheme'     => $this->uiTheme,
            default                   => null,
        };
    }

    public function __set(string $name, mixed $value): void
    {
        $str = is_string($value) ? $value : '__invalid__';
        match ($name) {
            'locale', 'lang'          => $this->locale = self::cleanLocale($str),
            'theme_mode', 'themeMode' => $this->themeMode = self::cleanOption($str),
            'ui_theme', 'uiTheme'     => $this->uiTheme = self::cleanOption($str),
            default                   => null,
        };
    }

    public function __isset(string $name): bool
    {
        return in_array($name, ['locale', 'lang', 'theme_mode', 'themeMode', 'ui_theme', 'uiTheme'], true);
    }

    private static function cleanLocale(string $raw): string
    {
        $clean = strtolower(trim($raw));
        if ($clean === '') {
            return '';
        }
        if ($clean === '__invalid__') {
            return '__invalid__';
        }
        $parts = preg_split('/[-_]/', $clean) ?: [];

        return trim($parts[0] ?? '');
    }

    private static function cleanOption(string $raw): string
    {
        return strtolower(trim($raw));
    }
}
