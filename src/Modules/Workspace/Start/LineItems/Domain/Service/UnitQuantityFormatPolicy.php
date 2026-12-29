<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\LineItems\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain policy governing units of measure and quantity formatting precision rules.
 *
 * Unit-to-format mappings originate from `#19 system_picklists` (`unit` picklist `meta_json`)
 * and `config/engine/picklist_defaults.php`.
 */
final class UnitQuantityFormatPolicy
{
    public const string FORMAT_INTEGER = 'integer';
    public const string FORMAT_DECIMAL_1 = 'decimal_1';
    public const string FORMAT_DECIMAL_2 = 'decimal_2';
    public const string FORMAT_DECIMAL_3 = 'decimal_3';
    public const string FORMAT_DECIMAL_4 = 'decimal_4';

    /** @var array<string, string>|null */
    private static ?array $bootstrapUnitFormats = null;

    /**
     * Resolves the recommended default quantity format for a given unit of measure.
     *
     * @param array<string, string>|null $unitFormatOverrides Optional runtime map from `#19 unit` picklist.
     */
    public static function getDefaultFormatForUnit(string $unit, ?array $unitFormatOverrides = null): string
    {
        $normalized = mb_strtolower(trim($unit));
        if ($unitFormatOverrides !== null && isset($unitFormatOverrides[$normalized])) {
            $candidate = $unitFormatOverrides[$normalized];
            if (self::isValidFormat($candidate)) {
                return $candidate;
            }
        }

        $defaults = self::loadBootstrapUnitFormatMap();

        return $defaults[$normalized] ?? self::FORMAT_DECIMAL_2;
    }

    /**
     * Returns the decimal precision for a specific quantity format key.
     */
    public static function getDecimalsForFormat(string $format): int
    {
        return match ($format) {
            self::FORMAT_INTEGER   => 0,
            self::FORMAT_DECIMAL_1 => 1,
            self::FORMAT_DECIMAL_3 => 3,
            self::FORMAT_DECIMAL_4 => 4,
            default                => 2,
        };
    }

    /**
     * Returns HTML input step attribute string for a specific quantity format key.
     */
    public static function getStepForFormat(string $format): string
    {
        return match ($format) {
            self::FORMAT_INTEGER   => '1',
            self::FORMAT_DECIMAL_1 => '0.1',
            self::FORMAT_DECIMAL_3 => '0.001',
            self::FORMAT_DECIMAL_4 => '0.0001',
            default                => '0.01',
        };
    }

    /**
     * Normalizes and rounds a numeric quantity strictly adhering to the specified format.
     */
    public static function normalizeQuantity(float|string|int $quantity, string $format): float
    {
        $floatVal = is_string($quantity)
            ? (float) str_replace([' ', ','], ['', '.'], $quantity)
            : (float) $quantity;

        return round($floatVal, self::getDecimalsForFormat($format));
    }

    /**
     * Formats quantity for display in Twig views and JSON payloads.
     */
    public static function formatDisplayQuantity(float|string|int $quantity, string $format): string
    {
        $decimals = self::getDecimalsForFormat($format);
        $normalized = self::normalizeQuantity($quantity, $format);

        return number_format($normalized, $decimals, '.', '');
    }

    /**
     * Checks if a format string is a supported quantity format.
     */
    public static function isValidFormat(string $format): bool
    {
        return in_array($format, [
            self::FORMAT_INTEGER,
            self::FORMAT_DECIMAL_1,
            self::FORMAT_DECIMAL_2,
            self::FORMAT_DECIMAL_3,
            self::FORMAT_DECIMAL_4,
        ], true);
    }

    /**
     * Returns list of all available quantity formats and their descriptive labels.
     *
     * @return array<string, array{decimals: int, step: string, label: string}>
     */
    public static function getAllFormats(): array
    {
        return [
            self::FORMAT_INTEGER => [
                'decimals' => 0,
                'step'     => '1',
                'label'    => 'Integer (0 decimals)',
            ],
            self::FORMAT_DECIMAL_1 => [
                'decimals' => 1,
                'step'     => '0.1',
                'label'    => '1 decimal place (0.1)',
            ],
            self::FORMAT_DECIMAL_2 => [
                'decimals' => 2,
                'step'     => '0.01',
                'label'    => '2 decimal places (0.01)',
            ],
            self::FORMAT_DECIMAL_3 => [
                'decimals' => 3,
                'step'     => '0.001',
                'label'    => '3 decimal places (0.001)',
            ],
            self::FORMAT_DECIMAL_4 => [
                'decimals' => 4,
                'step'     => '0.0001',
                'label'    => '4 decimal places (0.0001)',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function loadBootstrapUnitFormatMap(): array
    {
        if (self::$bootstrapUnitFormats !== null) {
            return self::$bootstrapUnitFormats;
        }

        $file = dirname(__DIR__, 7) . '/config/engine/picklist_defaults.php';
        $cfg = is_file($file) ? require $file : [];
        $units = is_array($cfg['picklists']['unit'] ?? null) ? $cfg['picklists']['unit'] : [];
        $map = [];
        foreach ($units as $unitCode => $entry) {
            $fmt = is_array($entry) && isset($entry['meta']['quantity_format'])
                ? (string) $entry['meta']['quantity_format']
                : '';
            if ($fmt !== '' && self::isValidFormat($fmt)) {
                $map[mb_strtolower(trim((string) $unitCode))] = $fmt;
            }
        }
        self::$bootstrapUnitFormats = $map;

        return self::$bootstrapUnitFormats;
    }
}
