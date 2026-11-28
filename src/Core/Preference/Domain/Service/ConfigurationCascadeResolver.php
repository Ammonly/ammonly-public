<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Preference\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Preference\Domain\Model\PreferenceScope;
use App\Core\Preference\Domain\Repository\UserPreferenceRepositoryInterface;
use App\Core\Settings\Domain\Repository\SettingsRepositoryInterface;

/**
 * Multi-layer Configuration Cascade Resolver.
 *
 * Implements the resolution hierarchy:
 * 1. User + Device + Entity Scope
 * 2. User + Device + Module Scope
 * 3. User + Module Scope (Cross-Device)
 * 4. User Global Scope
 * 5. System Settings Repository Level
 * 6. Hardcoded Fallback Default
 *
 * @package App\Core\Preference\Domain\Service
 */
final readonly class ConfigurationCascadeResolver implements ConfigurationCascadeResolverInterface
{
    /**
     * Explicit allowlist of non-sensitive UI/regional preference keys allowed to cascade to system settings.
     * Prevents arbitrary global secret disclosure (e.g. smtp_pass, api_key, jwt_secret).
     */
    public const array ALLOWED_PREFERENCE_KEYS = [
        'theme',
        'ui_theme',
        'theme_mode',
        'ui_mode',
        'device',
        'device_version',
        'locale',
        'language',
        'timezone',
        'density',
        'font_size',
        'date_format',
        'time_format',
        'datetime_format',
        'number_format',
        'currency',
        'items_per_page',
        'per_page',
        'sidebar_collapsed',
        'tabs_mode',
        'filter.tabs_mode',
    ];

    /**
     * ConfigurationCascadeResolver constructor.
     *
     * @param UserPreferenceRepositoryInterface $userPreferences User preferences persistence.
     * @param SettingsRepositoryInterface|null  $systemSettings  Optional system settings repository.
     */
    public function __construct(
        private UserPreferenceRepositoryInterface $userPreferences,
        private ?SettingsRepositoryInterface $systemSettings = null,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function resolve(PreferenceScope $scope, string $key, mixed $fallbackDefault = null): mixed
    {
        $userLevelValue = $this->resolveUserLevel($scope, $key);
        if ($userLevelValue !== null) {
            return $userLevelValue;
        }

        $systemLevelValue = $this->resolveSystemLevel($scope, $key);
        if ($systemLevelValue !== null) {
            return $systemLevelValue;
        }

        return $fallbackDefault;
    }

    /**
     * Resolves value from user preference scopes (Device+Entity -> Device+Module -> Module -> Global).
     *
     * @param PreferenceScope $scope Scope coordinates.
     * @param string          $key   Preference key.
     * @return mixed Found value or null.
     */
    private function resolveUserLevel(PreferenceScope $scope, string $key): mixed
    {
        $deviceVal = $this->resolveDeviceScopedValue($scope, $key);
        if ($deviceVal !== null) {
            return $deviceVal;
        }

        return $this->resolveStandardScopedValue($scope, $key);
    }

    /**
     * Resolves device-specific preference scopes.
     */
    private function resolveDeviceScopedValue(PreferenceScope $scope, string $key): mixed
    {
        if ($scope->deviceFingerprint !== null && $scope->entityType !== null && $scope->entityId !== null) {
            $val = $this->userPreferences->findValue($scope, $key);
            if ($val !== null) {
                return $val;
            }
        }

        if ($scope->deviceFingerprint !== null && $scope->moduleName !== null) {
            $moduleDeviceScope = PreferenceScope::forModule(
                $scope->userId,
                $scope->moduleName,
                $scope->deviceFingerprint
            );
            return $this->userPreferences->findValue($moduleDeviceScope, $key);
        }

        return null;
    }

    /**
     * Resolves standard user-level module and global scopes.
     */
    private function resolveStandardScopedValue(PreferenceScope $scope, string $key): mixed
    {
        if ($scope->moduleName !== null) {
            $moduleScope = PreferenceScope::forModule($scope->userId, $scope->moduleName);
            $val = $this->userPreferences->findValue($moduleScope, $key);
            if ($val !== null) {
                return $val;
            }
        }

        $userGlobalScope = PreferenceScope::forUser($scope->userId);
        $globalVal = $this->userPreferences->findValue($userGlobalScope, $key);
        if ($globalVal !== null) {
            return $globalVal;
        }

        return $this->resolveModuleFallbackValue($scope, $key);
    }

    /**
     * Resolves module fallback from all user module preferences.
     */
    private function resolveModuleFallbackValue(PreferenceScope $scope, string $key): mixed
    {
        if ($scope->moduleName !== null) {
            $allModulePrefs = $this->userPreferences->findAllByUser($scope->userId, $scope->moduleName);
            if (array_key_exists($key, $allModulePrefs) && $allModulePrefs[$key] !== null) {
                return $allModulePrefs[$key];
            }
        }

        return null;
    }

    /**
     * Resolves value from system-level settings.
     *
     * @param PreferenceScope $scope Scope coordinates.
     * @param string          $key   Preference key.
     * @return mixed Found system setting or null.
     */
    private function resolveSystemLevel(PreferenceScope $scope, string $key): mixed
    {
        if ($this->systemSettings === null || !in_array($key, self::ALLOWED_PREFERENCE_KEYS, true)) {
            return null;
        }

        if ($scope->moduleName !== null && preg_match('/\A[a-z0-9_]{1,64}\z/', $scope->moduleName) === 1) {
            $moduleKey = "{$scope->moduleName}.{$key}";
            $modVal = $this->systemSettings->get($moduleKey);
            if ($modVal !== '') {
                return $modVal;
            }
        }

        $globalVal = $this->systemSettings->get($key);
        return $globalVal !== '' ? $globalVal : null;
    }
}
