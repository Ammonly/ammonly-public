<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use Yiisoft\Validator\Rule\In;
use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Regex;
use Yiisoft\Validator\Rule\Required;

/**
 * Data Transfer Object for Login Requests.
 *
 * Encapsulates login credentials and strict zero-tolerance validation for all 5 pre-login UI preferences.
 *
 * @package App\Modules\Workspace\Start\Users\Application\DTO
 */
final class LoginRequestDto
{
    #[MapField('email', 'login', 'username')]
    #[Required(message: 'Email input cannot be empty')]
    #[Length(min: 3, max: 128, lessThanMinMessage: 'Email input cannot be empty')]
    public string $email = '';

    #[Required(message: 'Password input cannot be empty')]
    #[Length(min: 1, max: 256, lessThanMinMessage: 'Password input cannot be empty')]
    public string $password = '';

    #[MapField('login', 'email', 'username')]
    public string $login = '';

    #[In(UiPreferencesContract::ALLOWED_THEMES, strict: true, message: 'Invalid UI theme selection.')]
    public string $uiTheme = UiPreferencesContract::DEFAULT_THEME;

    #[In(UiPreferencesContract::ALLOWED_THEME_MODES, strict: true, message: 'Invalid UI theme mode selection.')]
    public string $themeMode = UiPreferencesContract::DEFAULT_THEME_MODE;

    #[In(UiPreferencesContract::ALLOWED_DEVICES, strict: true, message: 'Invalid UI device mode selection.')]
    public string $uiMode = UiPreferencesContract::DEFAULT_DEVICE;

    #[In(UiPreferencesContract::ALLOWED_FONT_SIZES, strict: true, message: 'Invalid UI font size selection.')]
    public string $fontSize = UiPreferencesContract::DEFAULT_FONT_SIZE;

    #[Regex(pattern: '/^([a-z]{2})?$/', message: 'Invalid locale format.')]
    public string $locale = '';

    /** @param array<string, string> $preferences Optional pre-login UI preference overrides. */
    public function __construct(
        #[MapField('email', 'login', 'username')]
        string $email = '',
        #[MapField('login', 'email', 'username')]
        string $login = '',
        string $username = '',
        string $password = '',
        array $preferences = [],
    ) {
        $identifier = $email !== '' ? $email : $login;
        if ($identifier === '') {
            $identifier = $username;
        }
        $resolvedEmail = trim($identifier);
        $this->email = $resolvedEmail;
        $this->login = $resolvedEmail;
        $this->password = $password;

        $uiTheme = $preferences['uiTheme'] ?? $preferences['ui_theme'] ?? '';
        $uiMode = $preferences['uiMode'] ?? $preferences['ui_mode'] ?? '';
        $themeMode = $preferences['themeMode'] ?? $preferences['theme_mode'] ?? '';
        $fontSize = $preferences['fontSize'] ?? $preferences['font_size'] ?? '';
        $this->uiTheme = $uiTheme !== '' ? $uiTheme : UiPreferencesContract::DEFAULT_THEME;
        $this->uiMode = $uiMode !== '' ? $uiMode : UiPreferencesContract::DEFAULT_DEVICE;
        $this->themeMode = $themeMode !== '' ? $themeMode : UiPreferencesContract::DEFAULT_THEME_MODE;
        $this->fontSize = $fontSize !== '' ? $fontSize : UiPreferencesContract::DEFAULT_FONT_SIZE;
        $this->locale = $preferences['locale'] ?? '';
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'ui_theme'   => $this->uiTheme,
            'ui_mode'    => $this->uiMode,
            'theme_mode' => $this->themeMode,
            'font_size'  => $this->fontSize,
            default      => null,
        };
    }

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'ui_theme'   => $this->uiTheme = (string) $value,
            'ui_mode'    => $this->uiMode = (string) $value,
            'theme_mode' => $this->themeMode = (string) $value,
            'font_size'  => $this->fontSize = (string) $value,
            default      => null,
        };
    }

    public function __isset(string $name): bool
    {
        return in_array($name, ['ui_theme', 'ui_mode', 'theme_mode', 'font_size'], true);
    }
}
