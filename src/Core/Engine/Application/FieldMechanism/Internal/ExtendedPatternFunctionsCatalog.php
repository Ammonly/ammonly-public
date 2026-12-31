<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\FieldMechanism\Internal;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\FieldMechanism\BuiltInPatternFunction;
use App\Core\Engine\Domain\Contract\PatternFunctionInterface;
use App\Shared\Domain\Validation\TaxIdentifierValidator;

/**
 * Extended Axis-1 `<:fn:>` smart pattern & mask catalog
 * (`postal_code`, `bic_swift`, `mac_address`, `vin`, `ipv4_cidr`).
 *
 * @package App\Core\Engine\Application\FieldMechanism\Internal
 */
final readonly class ExtendedPatternFunctionsCatalog
{
    private const string STRIP_WS_REGEX = '/\s+/';
    private const string STRIP_SEP_REGEX = '/[\s\-]/';
    private const string STRIP_MAC_SEP_REGEX = '/[:\-\s.]/';

    /**
     * @param list<string>                                $textUiTypes
     * @param callable(array<string, mixed>, ?string): ?string $countryResolver
     * @return list<PatternFunctionInterface>
     */
    public static function create(array $textUiTypes, callable $countryResolver): array
    {
        return [
            new BuiltInPatternFunction(
                'postal_code',
                'Postal / ZIP Code (Context-Aware ISO Format)',
                $textUiTypes,
                '[A-Za-z0-9][A-Za-z0-9\s\-]{1,11}',
                static fn(string $v, array $ctx, ?string $arg): bool => self::isValidPostalCode(
                    $v,
                    $countryResolver($ctx, $arg)
                ),
                static fn(string $v, array $ctx, ?string $arg): string => self::normalizePostalCodeStorage(
                    $v,
                    $countryResolver($ctx, $arg)
                ),
                ['type' => 'postal_code'],
            ),
            new BuiltInPatternFunction(
                'bic_swift',
                'Bank BIC / SWIFT Code (ISO 9362 8/11)',
                $textUiTypes,
                '[A-Za-z]{4}\s*[A-Za-z]{2}\s*[A-Za-z0-9]{2}(?:\s*[A-Za-z0-9]{3})?',
                static fn(string $v): bool => self::isValidBicSwift($v),
                static fn(string $v): string => self::normalizeBicSwift($v),
                ['type' => 'bic_swift'],
            ),
            new BuiltInPatternFunction(
                'mac_address',
                'Hardware MAC Address (IEEE 802 EUI-48)',
                ['ip_address', ...$textUiTypes],
                '(?:[0-9A-Fa-f]{2}[:\-]?){5}[0-9A-Fa-f]{2}',
                static fn(string $v): bool => self::isValidMacAddress($v),
                static fn(string $v): string => self::normalizeMacAddress($v),
                ['type' => 'hex_pairs', 'pairs' => 6, 'sep' => ':'],
            ),
            new BuiltInPatternFunction(
                'vin',
                'Vehicle Identification Number (ISO 3779 17-char VIN)',
                $textUiTypes,
                '[A-HJ-NPR-Za-hj-npr-z0-9\s\-]{17,21}',
                static fn(string $v): bool => self::isValidVin($v),
                static fn(string $v): string => self::normalizeVin($v),
                ['type' => 'uppercase_trim', 'maxLength' => 17],
            ),
            new BuiltInPatternFunction(
                'ipv4_cidr',
                'IPv4 Address or CIDR Subnet Block',
                ['ip_address', ...$textUiTypes],
                '(?:\d{1,3}[\s.,]){3}\d{1,3}(?:\s*\/\s*\d{1,2})?',
                static fn(string $v): bool => self::isValidIpv4Cidr($v),
                static fn(string $v): string => self::normalizeIpv4Cidr($v),
                ['type' => 'ipv4_cidr'],
            ),
        ];
    }

    public static function isValidPostalCode(string $raw, ?string $country): bool
    {
        $compact = strtoupper((string) preg_replace(self::STRIP_SEP_REGEX, '', trim($raw)));
        if ($compact === '' || strlen($compact) < 3 || strlen($compact) > 10) {
            return false;
        }
        if (TaxIdentifierValidator::isPolishCountryContext($country)) {
            return preg_match('/^\d{5}$/D', $compact) === 1;
        }

        return preg_match('/^[A-Z0-9]{3,10}$/D', $compact) === 1;
    }

    public static function normalizePostalCodeStorage(string $raw, ?string $country): string
    {
        $compact = strtoupper((string) preg_replace(self::STRIP_SEP_REGEX, '', trim($raw)));
        if (preg_match('/^\d{5}$/D', $compact) === 1 && TaxIdentifierValidator::isPolishCountryContext($country)) {
            return substr($compact, 0, 2) . '-' . substr($compact, 2);
        }

        return strtoupper(trim((string) preg_replace(self::STRIP_WS_REGEX, ' ', $raw)));
    }

    public static function isValidBicSwift(string $raw): bool
    {
        $clean = self::normalizeBicSwift($raw);

        return preg_match('/^[A-Z]{6}[A-Z0-9]{2}(?:[A-Z0-9]{3})?$/D', $clean) === 1;
    }

    public static function normalizeBicSwift(string $raw): string
    {
        return strtoupper((string) preg_replace(self::STRIP_WS_REGEX, '', trim($raw)));
    }

    public static function isValidMacAddress(string $raw): bool
    {
        $hex = strtoupper((string) preg_replace(self::STRIP_MAC_SEP_REGEX, '', trim($raw)));

        return preg_match('/^[0-9A-F]{12}$/D', $hex) === 1;
    }

    public static function normalizeMacAddress(string $raw): string
    {
        $hex = strtoupper((string) preg_replace(self::STRIP_MAC_SEP_REGEX, '', trim($raw)));
        if (strlen($hex) !== 12) {
            return trim($raw);
        }

        return implode(':', str_split($hex, 2));
    }

    public static function isValidVin(string $raw): bool
    {
        return preg_match('/^[A-HJ-NPR-Z0-9]{17}$/D', self::normalizeVin($raw)) === 1;
    }

    public static function normalizeVin(string $raw): string
    {
        return strtoupper((string) preg_replace(self::STRIP_SEP_REGEX, '', trim($raw)));
    }

    public static function isValidIpv4Cidr(string $raw): bool
    {
        $norm = self::normalizeIpv4Cidr($raw);
        $parts = explode('/', $norm, 2);
        if (filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        if (!isset($parts[1])) {
            return true;
        }

        return preg_match('/^\d{1,2}$/D', $parts[1]) === 1 && (int) $parts[1] <= 32;
    }

    public static function normalizeIpv4Cidr(string $raw): string
    {
        $clean = (string) preg_replace('/\s*\/\s*/', '/', trim($raw));
        $parts = explode('/', $clean, 2);
        $octets = preg_split('/[\s.,]+/', trim($parts[0])) ?: [];
        if (count($octets) !== 4) {
            return trim($raw);
        }
        $normOctets = [];
        foreach ($octets as $oct) {
            if (preg_match('/^\d{1,3}$/D', $oct) !== 1 || (int) $oct > 255) {
                return trim($raw);
            }
            $normOctets[] = (string) (int) $oct;
        }
        $ip = implode('.', $normOctets);

        return isset($parts[1]) && $parts[1] !== '' ? $ip . '/' . $parts[1] : $ip;
    }
}
