<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Domain\Validation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Domain\Country\IsoCountryCatalog;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumber;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use ResourceBundle;
use Transliterator;

/**
 * Centralized Google `libphonenumber`-backed phone number parser, validator, formatter, and duplicate tokenizer.
 *
 * Strictly adheres to Zero Hardcoded Regional Defaults: default ISO-3166-1 alpha-2 country codes are
 * resolved exclusively from explicit caller/form context or tier-local `#8 settings_parameters`
 * (`regional.default_country_code`), never falling back to a hardcoded country.
 *
 * @package App\Shared\Domain\Validation
 */
final class PhoneNumberParserService
{
    private const array CONTEXT_COUNTRY_KEYS = [
        'country_code',
        'billing_country',
        'address_country',
        'shipping_country',
        'company_country',
        'country',
        '_tier_country',
    ];

    /** @var array<string, string>|null */
    private static ?array $countryNameToIsoMap = null;

    /**
     * Resolves an ISO-3166-1 alpha-2 region code supported by `libphonenumber` from explicit input or form context.
     *
     * @param array<string, mixed> $context
     */
    public static function resolveRegion(?string $explicitCountry = null, array $context = []): ?string
    {
        if ($explicitCountry !== null && trim($explicitCountry) !== '') {
            $resolved = self::normalizeCountryToIso2($explicitCountry);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        foreach (self::CONTEXT_COUNTRY_KEYS as $key) {
            $candidate = $context[$key] ?? null;
            if (is_scalar($candidate) && trim((string) $candidate) !== '') {
                $resolved = self::normalizeCountryToIso2((string) $candidate);
                if ($resolved !== null) {
                    return $resolved;
                }
            }
        }

        return null;
    }

    /**
     * Parses a raw phone number into a `PhoneNumber` prototype using Google `libphonenumber`.
     */
    public static function parse(string $raw, ?string $defaultRegion = null): ?PhoneNumber
    {
        $prepared = self::prepareCandidate($raw);
        if ($prepared === null) {
            return null;
        }

        $region = self::normalizeCountryToIso2($defaultRegion);
        $util = PhoneNumberUtil::getInstance();

        try {
            return $util->parse($prepared, $region);
        } catch (NumberParseException) {
            return null;
        }
    }

    /**
     * Validates a phone number against full ITU-T / national numbering plan rules via Google `libphonenumber`.
     */
    public static function isValid(string $raw, ?string $defaultRegion = null): bool
    {
        $proto = self::parse($raw, $defaultRegion);

        return $proto !== null && PhoneNumberUtil::getInstance()->isValidNumber($proto);
    }

    /**
     * Checks structural length/prefix possibility via Google `libphonenumber`.
     */
    public static function isPossible(string $raw, ?string $defaultRegion = null): bool
    {
        $proto = self::parse($raw, $defaultRegion);

        return $proto !== null && PhoneNumberUtil::getInstance()->isPossibleNumber($proto);
    }

    /**
     * Formats a valid (or possible international) phone number to canonical `E.164` (`+48600100200`), or `null`.
     */
    public static function toStorageE164(string $raw, ?string $defaultRegion = null): ?string
    {
        $proto = self::parse($raw, $defaultRegion);
        if ($proto === null) {
            return null;
        }

        $util = PhoneNumberUtil::getInstance();
        if (!$util->isValidNumber($proto) && !$util->isPossibleNumber($proto)) {
            return null;
        }

        return $util->format($proto, PhoneNumberFormat::E164);
    }

    /**
     * Normalizes a raw phone number for database persistence: prefers canonical `E.164`, falling back
     * to compact digit-preserved format when a domestic number is supplied without a region context.
     */
    public static function normalizeForStorage(string $raw, ?string $defaultRegion = null): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }

        $e164 = self::toStorageE164($trimmed, $defaultRegion);
        if ($e164 !== null) {
            return $e164;
        }

        $hasPlus = str_starts_with($trimmed, '+') || str_starts_with($trimmed, '00');
        $withoutIdd = str_starts_with($trimmed, '00') ? substr($trimmed, 2) : $trimmed;
        $digits = (string) preg_replace('/\D/', '', $withoutIdd);
        $fallback = $hasPlus ? '+' . $digits : $digits;

        return strlen($digits) < 5 ? $trimmed : $fallback;
    }

    /**
     * Formats a valid phone number into human-readable international notation (`+48 600 100 200`).
     */
    public static function formatInternational(string $raw, ?string $defaultRegion = null): string
    {
        $proto = self::parse($raw, $defaultRegion);
        if ($proto === null) {
            return trim($raw);
        }

        $util = PhoneNumberUtil::getInstance();

        return $util->isValidNumber($proto)
            ? $util->format($proto, PhoneNumberFormat::INTERNATIONAL)
            : trim($raw);
    }

    /**
     * Extracts multi-granularity duplicate tokens (`E.164`, pure digits, and Google's National Significant Number)
     * so international (`+48 600 100 200` / `0048600100200`) and domestic (`600-100-200`) entries collide reliably.
     *
     * @return list<string>
     */
    public static function extractDuplicateTokens(mixed $raw, ?string $defaultRegion = null): array
    {
        if (!is_scalar($raw)) {
            return [];
        }
        $str = trim((string) $raw);
        if ($str === '') {
            return [];
        }

        $tokens = [];
        $proto = self::parse($str, $defaultRegion);
        if ($proto !== null) {
            $util = PhoneNumberUtil::getInstance();
            if ($util->isValidNumber($proto) || $util->isPossibleNumber($proto)) {
                $e164 = $util->format($proto, PhoneNumberFormat::E164);
                $e164Digits = ltrim($e164, '+');
                $nsn = $util->getNationalSignificantNumber($proto);
                $tokens[] = $e164;
                $tokens[] = $e164Digits;
                if (strlen($nsn) >= 6) {
                    $tokens[] = $nsn;
                }
            }
        }

        $withoutIdd = str_starts_with($str, '00') ? substr($str, 2) : $str;
        $rawDigits = (string) preg_replace('/\D/', '', $withoutIdd);
        if (strlen($rawDigits) >= 6) {
            $tokens[] = $rawDigits;
            if ($tokens === [$rawDigits] && strlen($rawDigits) > 9) {
                $tokens[] = substr($rawDigits, -9);
            }
        }

        return array_values(array_unique(array_filter($tokens, static fn(string $t): bool => $t !== '')));
    }

    private static function prepareCandidate(string $raw): ?string
    {
        if (preg_match('/[\x00-\x1F\x7F]|[A-Za-z<>{}]/', $raw) === 1) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (str_starts_with($trimmed, '00') && preg_match('/^00\s*\d/', $trimmed) === 1) {
            $trimmed = '+' . ltrim(substr($trimmed, 2));
        }

        return $trimmed;
    }

    private static function normalizeCountryToIso2(?string $country): ?string
    {
        $clean = trim((string) $country);
        if ($clean === '') {
            return null;
        }

        $util = PhoneNumberUtil::getInstance();
        $supported = $util->getSupportedRegions();
        $catalogIso = IsoCountryCatalog::normalizeToCode($clean);
        if ($catalogIso !== '') {
            return in_array($catalogIso, $supported, true) ? $catalogIso : null;
        }

        $key = self::asciiUpperKey($clean);
        $map = self::loadCountryNameToIsoMap($supported);

        return $map[$key] ?? null;
    }

    /**
     * @param array<int, int|string> $supported
     * @return array<string, string>
     */
    private static function loadCountryNameToIsoMap(array $supported): array
    {
        if (self::$countryNameToIsoMap !== null) {
            return self::$countryNameToIsoMap;
        }

        $supportedSet = [];
        foreach ($supported as $code) {
            $strCode = strtoupper((string) $code);
            if (preg_match('/^[A-Z]{2}$/', $strCode) === 1) {
                $supportedSet[$strCode] = true;
            }
        }

        $map = [];
        foreach (['en', 'pl', 'de', 'fr', 'es'] as $locale) {
            $bundle = ResourceBundle::create($locale, 'ICUDATA-region');
            $countries = $bundle?->get('Countries');
            if (!$countries instanceof ResourceBundle) {
                continue;
            }
            foreach ($countries as $iso => $displayName) {
                $isoCode = strtoupper((string) $iso);
                if (isset($supportedSet[$isoCode]) && is_string($displayName) && $displayName !== '') {
                    $map[self::asciiUpperKey($displayName)] = $isoCode;
                }
            }
        }

        return self::$countryNameToIsoMap = $map;
    }

    private static function asciiUpperKey(string $value): string
    {
        $trans = Transliterator::create('Any-Latin; Latin-ASCII; Upper()');
        $ascii = $trans !== null ? (string) $trans->transliterate($value) : strtoupper($value);

        return trim((string) preg_replace('/[^A-Z0-9]+/', ' ', $ascii));
    }
}
