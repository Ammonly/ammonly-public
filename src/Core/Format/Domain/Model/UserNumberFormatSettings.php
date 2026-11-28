<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Format\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable Value Object representing user number and currency formatting preferences.
 *
 * Encapsulates regional formatting presets, decimal and thousands separators,
 * monetary symbol placement, currency display style, and precision.
 *
 * @package App\Core\Format\Domain\Model
 */
final readonly class UserNumberFormatSettings
{
    public const string PRESET_PL = 'pl_PL';
    public const string PRESET_DE = 'de_DE';
    public const string PRESET_US = 'en_US';
    public const string PRESET_GB = 'en_GB';
    public const string PRESET_CH = 'de_CH';
    public const string PRESET_FR = 'fr_FR';
    public const string PRESET_CUSTOM = 'custom';

    public const string PLACEMENT_AFTER_SPACE = 'after_space';
    public const string PLACEMENT_AFTER_NOSPACE = 'after_nospace';
    public const string PLACEMENT_BEFORE_SPACE = 'before_space';
    public const string PLACEMENT_BEFORE_NOSPACE = 'before_nospace';

    public const string MODE_SYMBOL = 'symbol';
    public const string MODE_CODE = 'code';

    public const string NEGATIVE_MINUS_PREFIX = 'minus_prefix';
    public const string NEGATIVE_PARENTHESES = 'parentheses';
    public const string NEGATIVE_MINUS_SUFFIX = 'minus_suffix';

    /**
     * @param string $preset Formatting regional preset identifier.
     * @param string $decimalSeparator Decimal separator character (e.g. ',' or '.').
     * @param string $thousandsSeparator Thousands separator key ('space', 'dot', 'comma', 'apostrophe', 'none').
     * @param string $currencyPlacement Placement of currency symbol/code.
     * @param string $currencyDisplayMode Display style ('symbol' or 'code').
     * @param int $currencyPrecision Number of decimal places for currency.
     * @param string $negativeFormat Negative number presentation format.
     */
    public function __construct(
        public string $preset = self::PRESET_PL,
        public string $decimalSeparator = ',',
        public string $thousandsSeparator = 'space',
        public string $currencyPlacement = self::PLACEMENT_AFTER_SPACE,
        public string $currencyDisplayMode = self::MODE_SYMBOL,
        public int $currencyPrecision = 2,
        public string $negativeFormat = self::NEGATIVE_MINUS_PREFIX
    ) {
    }

    /**
     * Creates default instance with Polish regional formatting standards.
     *
     * @return self Default Polish formatting configuration.
     */
    public static function default(): self
    {
        return new self();
    }

    /**
     * Creates instance initialized from regional preset identifier.
     *
     * @param string $preset Preset identifier (e.g. 'pl_PL', 'de_DE', 'en_US').
     * @return self Populated settings instance.
     */
    public static function fromPreset(string $preset): self
    {
        return match ($preset) {
            self::PRESET_DE => new self(
                preset: self::PRESET_DE,
                decimalSeparator: ',',
                thousandsSeparator: 'dot',
                currencyPlacement: self::PLACEMENT_AFTER_SPACE,
                currencyDisplayMode: self::MODE_SYMBOL,
                currencyPrecision: 2,
                negativeFormat: self::NEGATIVE_MINUS_PREFIX
            ),
            self::PRESET_US => new self(
                preset: self::PRESET_US,
                decimalSeparator: '.',
                thousandsSeparator: 'comma',
                currencyPlacement: self::PLACEMENT_BEFORE_NOSPACE,
                currencyDisplayMode: self::MODE_SYMBOL,
                currencyPrecision: 2,
                negativeFormat: self::NEGATIVE_MINUS_PREFIX
            ),
            self::PRESET_GB => new self(
                preset: self::PRESET_GB,
                decimalSeparator: '.',
                thousandsSeparator: 'comma',
                currencyPlacement: self::PLACEMENT_BEFORE_NOSPACE,
                currencyDisplayMode: self::MODE_SYMBOL,
                currencyPrecision: 2,
                negativeFormat: self::NEGATIVE_MINUS_PREFIX
            ),
            self::PRESET_CH => new self(
                preset: self::PRESET_CH,
                decimalSeparator: '.',
                thousandsSeparator: 'apostrophe',
                currencyPlacement: self::PLACEMENT_AFTER_SPACE,
                currencyDisplayMode: self::MODE_CODE,
                currencyPrecision: 2,
                negativeFormat: self::NEGATIVE_MINUS_PREFIX
            ),
            self::PRESET_FR => new self(
                preset: self::PRESET_FR,
                decimalSeparator: ',',
                thousandsSeparator: 'space',
                currencyPlacement: self::PLACEMENT_AFTER_SPACE,
                currencyDisplayMode: self::MODE_SYMBOL,
                currencyPrecision: 2,
                negativeFormat: self::NEGATIVE_MINUS_PREFIX
            ),
            default => new self(),
        };
    }

    /**
     * Hydrates instance from database row or session array with robust fallback defaults.
     *
     * @param array<string, mixed> $data Raw parameters or database row.
     * @return self Hydrated settings instance.
     */
    public static function fromArray(array $data): self
    {
        $preset = (string) ($data['number_format_preset'] ?? $data['preset'] ?? self::PRESET_PL);
        if ($preset !== self::PRESET_CUSTOM && $preset !== '') {
            $base = self::fromPreset($preset);
            if (isset($data['decimal_separator']) && is_string($data['decimal_separator'])) {
                $base = $base->withDecimalSeparator($data['decimal_separator']);
            }
            if (isset($data['thousands_separator']) && is_string($data['thousands_separator'])) {
                $base = $base->withThousandsSeparator($data['thousands_separator']);
            }
            if (isset($data['currency_decimal_places'])) {
                $base = $base->withCurrencyPrecision((int) $data['currency_decimal_places']);
            }
            return $base;
        }

        return new self(
            preset: self::PRESET_CUSTOM,
            decimalSeparator: (string) ($data['decimal_separator'] ?? ','),
            thousandsSeparator: (string) ($data['thousands_separator'] ?? 'space'),
            currencyPlacement: (string) ($data['currency_symbol_placement']
                ?? $data['currency_placement']
                ?? self::PLACEMENT_AFTER_SPACE),
            currencyDisplayMode: (string) ($data['currency_display_mode'] ?? self::MODE_SYMBOL),
            currencyPrecision: isset($data['currency_decimal_places'])
                ? (int) $data['currency_decimal_places']
                : 2,
            negativeFormat: (string) ($data['negative_number_format']
                ?? $data['negative_format']
                ?? self::NEGATIVE_MINUS_PREFIX)
        );
    }

    /**
     * Resolves the actual character representation of the thousands separator.
     *
     * @return string Real character for formatting (e.g. ' ', '.', ',', ''').
     */
    public function getActualThousandsSeparator(): string
    {
        return match ($this->thousandsSeparator) {
            'dot', '.' => '.',
            'comma', ',' => ',',
            'apostrophe', "'" => "'",
            'none', '' => '',
            default => ' ',
        };
    }

    /**
     * Resolves the actual character representation of the decimal separator.
     *
     * @return string Decimal point character ('.' or ',').
     */
    public function getActualDecimalSeparator(): string
    {
        return $this->decimalSeparator === '.' ? '.' : ',';
    }

    /**
     * Clones with new decimal separator.
     */
    public function withDecimalSeparator(string $sep): self
    {
        return new self(
            preset: $this->preset,
            decimalSeparator: $sep,
            thousandsSeparator: $this->thousandsSeparator,
            currencyPlacement: $this->currencyPlacement,
            currencyDisplayMode: $this->currencyDisplayMode,
            currencyPrecision: $this->currencyPrecision,
            negativeFormat: $this->negativeFormat
        );
    }

    /**
     * Clones with new thousands separator.
     */
    public function withThousandsSeparator(string $sep): self
    {
        return new self(
            preset: $this->preset,
            decimalSeparator: $this->decimalSeparator,
            thousandsSeparator: $sep,
            currencyPlacement: $this->currencyPlacement,
            currencyDisplayMode: $this->currencyDisplayMode,
            currencyPrecision: $this->currencyPrecision,
            negativeFormat: $this->negativeFormat
        );
    }

    /**
     * Clones with new currency decimal precision.
     */
    public function withCurrencyPrecision(int $precision): self
    {
        return new self(
            preset: $this->preset,
            decimalSeparator: $this->decimalSeparator,
            thousandsSeparator: $this->thousandsSeparator,
            currencyPlacement: $this->currencyPlacement,
            currencyDisplayMode: $this->currencyDisplayMode,
            currencyPrecision: $precision,
            negativeFormat: $this->negativeFormat
        );
    }

    /**
     * Serializes settings to array suitable for session caching or JSON delivery.
     *
     * @return array<string, mixed> Key-value representation.
     */
    public function toArray(): array
    {
        return [
            'number_format_preset'      => $this->preset,
            'decimal_separator'        => $this->decimalSeparator,
            'thousands_separator'      => $this->thousandsSeparator,
            'currency_symbol_placement' => $this->currencyPlacement,
            'currency_display_mode'     => $this->currencyDisplayMode,
            'currency_decimal_places'   => $this->currencyPrecision,
            'negative_number_format'    => $this->negativeFormat,
            'actual_decimal_sep'        => $this->getActualDecimalSeparator(),
            'actual_thousands_sep'      => $this->getActualThousandsSeparator(),
        ];
    }
}
