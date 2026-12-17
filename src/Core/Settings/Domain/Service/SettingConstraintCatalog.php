<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Domain\Contract\SettingOptionsProviderInterface;
use App\Core\Settings\Domain\Model\SettingValidationRule;
use DateTimeZone;

/**
 * Canonical catalog of setting categories, human labels, and validation constraints across all 4 tiers.
 *
 * Dropdown options resolve dynamically from `#87 currencies`, `#17 system_languages`,
 * `#19 system_picklists` (`SettingOptionsProviderInterface`), and `DateTimeZone::listIdentifiers()`,
 * falling back to declarative `config/engine/{setting_select_defaults,picklist_defaults}.php`.
 *
 * @package App\Core\Settings\Domain\Service
 */
final readonly class SettingConstraintCatalog
{
    public const string TYPE_BOOLEAN = 'boolean';
    public const string TYPE_INTEGER = 'integer';
    public const string TYPE_DECIMAL = 'decimal';
    public const string TYPE_SELECT  = 'select';
    public const string TYPE_STRING  = 'string';
    public const string TYPE_JSON    = 'json';
    private const string KEY_SHOP_DEFAULT_LOCALE = 'shop.default_locale';

    public function __construct(
        private ?SettingOptionsProviderInterface $optionsProvider = null,
    ) {
    }

    /**
     * Returns presentation metadata for a given category code.
     *
     * @return array{code: string, label: string, description: string, icon: string, color: string, order: int}
     */
    public function describeCategory(string $category): array
    {
        return SettingCategoryCatalog::describe($category);
    }

    /**
     * Builds a clean human-readable English title from a setting key or explicit DB name.
     */
    public function resolveHumanLabel(string $key, ?string $dbName = null): string
    {
        $trimmed = trim((string) $dbName);
        if ($trimmed !== '') {
            return $trimmed;
        }

        $words = preg_split('/\s+/', trim(str_replace(['.', '_', '-'], ' ', $key))) ?: [];
        $acronyms = [
            'id', 'ip', 'mfa', 'sql', 'sla', 'hd', 'crm', 'iban',
            'nip', 'krs', 'api', 'url', 'ui', 'doi', 'ai', 'llm', 'ttl',
        ];

        $formatted = array_map(
            static fn(string $w): string => in_array(strtolower($w), $acronyms, true) ? strtoupper($w) : ucfirst($w),
            $words
        );

        return implode(' ', $formatted);
    }

    /**
     * Resolves the strict validation rule and UI control metadata for a setting parameter.
     */
    public function resolveRule(
        string $key,
        string $valueType = self::TYPE_STRING,
        ?string $currentVal = null
    ): SettingValidationRule {
        return $this->resolveSelectRule($key, $currentVal)
            ?? $this->resolveSpecialKeyRule($key)
            ?? $this->resolveDefaultTypeRule(strtolower(trim($valueType)));
    }

    private function resolveSelectRule(string $key, ?string $currentVal): ?SettingValidationRule
    {
        $defaults = self::loadSelectDefaults();
        $staticSelects = is_array($defaults['static_select_options'] ?? null)
            ? $defaults['static_select_options']
            : [];

        $options = match ($key) {
            'default_theme_guest',
            'default_theme_authenticated',
            'record_sections_display_mode',
            'price_display_mode',
            'debug.log_driver'                 => $staticSelects[$key] ?? [],
            'default_currency'                 => $this->resolveCurrencyOptions($defaults),
            self::KEY_SHOP_DEFAULT_LOCALE      => $this->resolveLanguageOptions($defaults),
            'shop.newsletter_default_category' => $this->resolvePicklistOptions('newsletter_category'),
            'helpdesk_default_priority'        => $this->resolvePicklistOptions('ticket_priority'),
            'helpdesk_default_channel'         => $this->resolvePicklistOptions('ticket_channel'),
            'timezone'                         => $this->buildTimezoneOptions($currentVal),
            default                            => null,
        };

        if ($options === null) {
            return null;
        }

        $hasLiveCurrency = $key === 'default_currency' && $this->hasDynamicCurrencyOptions();
        $hasLiveLanguage = $key === self::KEY_SHOP_DEFAULT_LOCALE && $this->hasDynamicLanguageOptions();
        $pattern = match (true) {
            $key === 'default_currency' && !$hasLiveCurrency            => '^[A-Z]{3}$',
            $key === self::KEY_SHOP_DEFAULT_LOCALE && !$hasLiveLanguage => '^[a-z]{2}(?:-[A-Z]{2})?$',
            default                                                     => null,
        };
        $format = match (true) {
            $key === 'timezone'                                         => 'timezone',
            $key === 'default_currency' && !$hasLiveCurrency            => 'currency_code',
            $key === self::KEY_SHOP_DEFAULT_LOCALE && !$hasLiveLanguage => 'language_code',
            default                                                     => null,
        };

        return new SettingValidationRule(
            inputType: self::TYPE_SELECT,
            required: true,
            maxLength: 64,
            options: $options,
            pattern: $pattern,
            format: $format,
        );
    }

    private function hasDynamicCurrencyOptions(): bool
    {
        return $this->optionsProvider !== null && $this->optionsProvider->getCurrencyOptions() !== [];
    }

    private function hasDynamicLanguageOptions(): bool
    {
        return $this->optionsProvider !== null && $this->optionsProvider->getLanguageOptions() !== [];
    }

    /**
     * @param array<string, mixed> $defaults
     * @return list<array{value: string, label: string}>
     */
    private function resolveCurrencyOptions(array $defaults): array
    {
        if ($this->optionsProvider !== null) {
            $dynamic = $this->optionsProvider->getCurrencyOptions();
            if ($dynamic !== []) {
                return $dynamic;
            }
        }
        $fallback = $defaults['fallback_currencies'] ?? [];

        return is_array($fallback) ? $fallback : [];
    }

    /**
     * @param array<string, mixed> $defaults
     * @return list<array{value: string, label: string}>
     */
    private function resolveLanguageOptions(array $defaults): array
    {
        if ($this->optionsProvider !== null) {
            $dynamic = $this->optionsProvider->getLanguageOptions();
            if ($dynamic !== []) {
                return $dynamic;
            }
        }
        $fallback = $defaults['fallback_languages'] ?? [];

        return is_array($fallback) ? $fallback : [];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function resolvePicklistOptions(string $picklistName): array
    {
        if ($this->optionsProvider !== null) {
            $dynamic = $this->optionsProvider->getPicklistOptions($picklistName);
            if ($dynamic !== []) {
                return $dynamic;
            }
        }

        $picklists = self::loadPicklistDefaults()['picklists'][$picklistName] ?? [];
        if (!is_array($picklists)) {
            return [];
        }
        $out = [];
        foreach ($picklists as $val => $meta) {
            $label = is_array($meta) && isset($meta['label']) ? (string) $meta['label'] : (string) $val;
            $out[] = ['value' => (string) $val, 'label' => $label];
        }

        return $out;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function buildTimezoneOptions(?string $currentVal): array
    {
        $zones = DateTimeZone::listIdentifiers();
        $trimmed = trim((string) ($currentVal ?? ''));
        if ($trimmed !== '') {
            $zones = array_values(array_diff($zones, [$trimmed]));
            array_unshift($zones, $trimmed);
        }

        return array_map(static fn(string $tz): array => ['value' => $tz, 'label' => $tz], $zones);
    }

    private function resolveSpecialKeyRule(string $key): ?SettingValidationRule
    {
        $defaults = self::loadSelectDefaults();
        $intBounds = is_array($defaults['integer_bounds'] ?? null) ? $defaults['integer_bounds'] : [];
        if (isset($intBounds[$key]) && is_array($intBounds[$key])) {
            [$min, $max, $unit] = $intBounds[$key];

            return new SettingValidationRule(
                self::TYPE_INTEGER,
                true,
                (int) $min,
                (int) $max,
                16,
                [],
                null,
                is_string($unit) ? $unit : null
            );
        }

        $decimalKeys = is_array($defaults['decimal_price_keys'] ?? null) ? $defaults['decimal_price_keys'] : [];

        return match (true) {
            in_array($key, $decimalKeys, true) => new SettingValidationRule(
                inputType: self::TYPE_DECIMAL,
                required: true,
                min: 0,
                max: 999999,
                maxLength: 16,
                pattern: '^\d+(\.\d{1,2})?$',
            ),
            $key === 'default_landing_route' || $key === 'default_landing_route_hd' => new SettingValidationRule(
                inputType: self::TYPE_STRING,
                required: true,
                maxLength: 160,
                pattern: '^/(?!/|\\\\)[\w/-]*$',
                format: 'route',
            ),
            $key === 'debug.log_path' || str_starts_with($key, 'debug.log_path.') => new SettingValidationRule(
                inputType: self::TYPE_STRING,
                required: true,
                maxLength: 180,
                pattern: '^storage/logs(?:/[\w-]+)*$',
                format: 'log_path',
            ),
            $key === 'sla.default_schedule' => new SettingValidationRule(
                inputType: self::TYPE_STRING,
                required: true,
                maxLength: 64,
                pattern: '^[\w-]+$',
                format: 'sla_schedule',
            ),
            $key === 'sla.default_holiday_country' => new SettingValidationRule(
                inputType: self::TYPE_STRING,
                required: true,
                maxLength: 16,
                pattern: '^[A-Z]{2,12}$',
                format: 'country_code',
            ),
            $key === 'datagrid_allowed_limits' => new SettingValidationRule(
                inputType: self::TYPE_STRING,
                required: true,
                maxLength: 120,
                pattern: '^\d+(?:\s*,\s*\d+)*$',
                format: 'csv_integers',
            ),
            default => $this->resolveMerchantSpecialRule($key, $defaults),
        };
    }

    /** @param array<string, mixed> $defaults */
    private function resolveMerchantSpecialRule(string $key, array $defaults): ?SettingValidationRule
    {
        $slugKeys = is_array($defaults['slug_keys'] ?? null) ? $defaults['slug_keys'] : [];
        $merchantKeys = is_array($defaults['optional_merchant_keys'] ?? null)
            ? $defaults['optional_merchant_keys']
            : [];

        return match (true) {
            $key === 'shop.contact_email' => new SettingValidationRule(
                inputType: self::TYPE_STRING,
                required: false,
                maxLength: 160,
                format: 'email',
            ),
            $key === 'shop.bank_iban' => new SettingValidationRule(
                inputType: self::TYPE_STRING,
                required: false,
                maxLength: 42,
                pattern: '^[A-Z]{2}\d{2}[\dA-Z]{11,30}$',
                format: 'iban',
            ),
            in_array($key, $slugKeys, true) => new SettingValidationRule(
                inputType: self::TYPE_STRING,
                required: true,
                maxLength: 120,
                pattern: '^[a-z\d]+(?:-[a-z\d]+)*$',
                format: 'slug',
            ),
            in_array($key, $merchantKeys, true) => new SettingValidationRule(
                inputType: self::TYPE_STRING,
                required: false,
                maxLength: 255,
            ),
            str_starts_with($key, 'app_name') => new SettingValidationRule(
                inputType: self::TYPE_STRING,
                required: true,
                maxLength: 120,
            ),
            default => null,
        };
    }

    private function resolveDefaultTypeRule(string $normType): SettingValidationRule
    {
        return match ($normType) {
            self::TYPE_BOOLEAN => new SettingValidationRule(self::TYPE_BOOLEAN, true, 0, 1, 5),
            self::TYPE_INTEGER => new SettingValidationRule(self::TYPE_INTEGER, true, 0, 2147483647, 16),
            self::TYPE_JSON    => new SettingValidationRule(self::TYPE_JSON, true, null, null, 4096),
            default            => new SettingValidationRule(self::TYPE_STRING, true, null, null, 1024),
        };
    }

    /** @return array<string, mixed> */
    private static function loadSelectDefaults(): array
    {
        $file = dirname(__DIR__, 5) . '/config/engine/setting_select_defaults.php';
        $loaded = is_file($file) ? require $file : [];

        return is_array($loaded) ? $loaded : [];
    }

    /** @return array<string, mixed> */
    private static function loadPicklistDefaults(): array
    {
        $file = dirname(__DIR__, 5) . '/config/engine/picklist_defaults.php';
        $loaded = is_file($file) ? require $file : [];

        return is_array($loaded) ? $loaded : [];
    }
}
