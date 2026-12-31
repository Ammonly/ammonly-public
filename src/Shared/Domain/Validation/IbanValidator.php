<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Domain\Validation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Domain\Country\IsoCountryCatalog;
use InvalidArgumentException;

/**
 * ISO 13616-1 International Bank Account Number (IBAN) validator and normalizer.
 *
 * Enforces an explicit 2-letter ISO country code + 2 check digits (zero hardcoded regional
 * auto-prefixing when country context is absent), optional explicit country-context prefixing for
 * domestic numeric account numbers (e.g. 26-digit NRB when country context resolves to `PL`, `#479`),
 * exact per-country length registries, and iterative modulo-97 (`=== 1`) verification.
 */
final readonly class IbanValidator
{
    public const string DEFAULT_INVALID_MESSAGE = 'Please enter a valid IBAN bank account number.';

    /** @var array<string, int> Official ISO 13616 IBAN character lengths per 2-letter country code. */
    public const array COUNTRY_LENGTHS = [
        'AD' => 24, 'AE' => 23, 'AL' => 28, 'AT' => 20, 'AZ' => 28, 'BA' => 20, 'BE' => 16,
        'BG' => 22, 'BH' => 22, 'BI' => 27, 'BR' => 29, 'BY' => 28, 'CH' => 21, 'CR' => 22,
        'CY' => 28, 'CZ' => 24, 'DE' => 22, 'DJ' => 27, 'DK' => 18, 'DO' => 28, 'EE' => 20,
        'EG' => 29, 'ES' => 24, 'FI' => 18, 'FK' => 18, 'FO' => 18, 'FR' => 27, 'GB' => 22,
        'GE' => 22, 'GI' => 23, 'GL' => 18, 'GR' => 27, 'GT' => 28, 'HR' => 21, 'HU' => 28,
        'IE' => 22, 'IL' => 23, 'IQ' => 23, 'IS' => 26, 'IT' => 27, 'JO' => 30, 'KW' => 30,
        'KZ' => 20, 'LB' => 28, 'LC' => 32, 'LI' => 21, 'LT' => 20, 'LU' => 20, 'LV' => 21,
        'LY' => 25, 'MC' => 27, 'MD' => 24, 'ME' => 22, 'MK' => 19, 'MN' => 20, 'MR' => 27,
        'MT' => 31, 'MU' => 30, 'NI' => 28, 'NL' => 18, 'NO' => 15, 'PK' => 24, 'PL' => 28,
        'PS' => 29, 'PT' => 25, 'QA' => 29, 'RO' => 24, 'RS' => 22, 'RU' => 33, 'SA' => 24,
        'SC' => 31, 'SD' => 18, 'SE' => 24, 'SI' => 19, 'SK' => 24, 'SM' => 27, 'SO' => 23,
        'ST' => 25, 'SV' => 28, 'TL' => 23, 'TN' => 24, 'TR' => 26, 'UA' => 29, 'VA' => 22,
        'VG' => 24, 'XK' => 20,
    ];

    /**
     * Strips horizontal spaces and single group hyphens and uppercases an IBAN candidate.
     * Prepends a 2-letter ISO country code to purely numeric domestic account numbers ONLY when an
     * explicit `$countryContext` matches that country's exact domestic digit count (`#479`).
     */
    public static function normalize(string $rawIban, ?string $countryContext = null): string
    {
        $trimmed = trim($rawIban);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $rawIban) === 1) {
            return '';
        }
        $withoutHyphenGroups = (string) preg_replace('/(?<=[A-Za-z0-9])-(?=[A-Za-z0-9])/', '', $trimmed);
        $compact = strtoupper((string) preg_replace('/ +/', '', $withoutHyphenGroups));

        $countryIso = self::resolveCountryCode($countryContext);
        $isDomesticMatch = $countryIso !== null
            && preg_match('/^\d+$/', $compact) === 1
            && (strlen($compact) + 2) === self::COUNTRY_LENGTHS[$countryIso];

        return $isDomesticMatch ? ($countryIso . $compact) : $compact;
    }

    /**
     * Verifies ISO 13616 structure, country length, and modulo-97 checksum (`=== 1`).
     */
    public static function isValid(string $rawIban, ?string $countryContext = null): bool
    {
        $compact = self::normalize($rawIban, $countryContext);
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $compact) !== 1) {
            return false;
        }

        $country = substr($compact, 0, 2);
        $len = strlen($compact);
        if (isset(self::COUNTRY_LENGTHS[$country]) && $len !== self::COUNTRY_LENGTHS[$country]) {
            return false;
        }

        $checkDigits = substr($compact, 2, 2);

        return !in_array($checkDigits, ['00', '01', '99'], true)
            && self::computeMod97(substr($compact, 4) . substr($compact, 0, 4)) === 1;
    }

    /**
     * Formats a normalized IBAN into human-readable 4-character blocks (e.g. `PL61 1090 1014 ...`).
     */
    public static function formatBlocks(string $rawIban, ?string $countryContext = null): string
    {
        $compact = self::normalize($rawIban, $countryContext);
        if ($compact === '') {
            return '';
        }

        return trim(chunk_split($compact, 4, ' '));
    }

    /**
     * Normalizes and validates an optional IBAN string, returning `null` when empty or throwing on invalid input.
     *
     * @throws InvalidArgumentException When non-empty input fails ISO 13616 validation.
     */
    public static function normalizeOrNull(
        ?string $rawIban,
        ?string $countryContext = null,
        ?string $errorMessage = null,
    ): ?string {
        if ($rawIban === null || trim($rawIban) === '') {
            return null;
        }
        if (!self::isValid($rawIban, $countryContext)) {
            throw new InvalidArgumentException(
                $errorMessage ?? 'Please enter a valid IBAN bank account number with country prefix.'
            );
        }

        return self::normalize($rawIban, $countryContext);
    }

    public static function resolveCountryCode(?string $countryContext): ?string
    {
        if ($countryContext === null || trim($countryContext) === '') {
            return null;
        }
        $iso = IsoCountryCatalog::normalizeToCode($countryContext);
        $candidate = $iso !== '' ? $iso : strtoupper(trim($countryContext));

        return isset(self::COUNTRY_LENGTHS[$candidate]) ? $candidate : null;
    }

    private static function computeMod97(string $rearranged): int
    {
        $remainder = 0;
        $length = strlen($rearranged);
        for ($i = 0; $i < $length; $i++) {
            $ch = $rearranged[$i];
            if ($ch >= '0' && $ch <= '9') {
                $remainder = ($remainder * 10 + (ord($ch) - 48)) % 97;
            } else {
                $val = ord($ch) - 55;
                $remainder = ($remainder * 100 + $val) % 97;
            }
        }

        return $remainder;
    }
}
