<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Domain\Country;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Collator;
use libphonenumber\PhoneNumberUtil;
use Locale;
use ResourceBundle;
use Transliterator;

/**
 * Authoritative ISO 3166-1 Country Dictionary & Regional Standards Service.
 *
 * Centralizes all 250 ISO 3166-1 alpha-2 country/territory codes, ICU localized names,
 * multilingual name-to-ISO resolution, local SVG flag asset URLs, ITU-T E.164 calling prefixes,
 * EU VAT membership checks, and national postal code validation with zero hardcoded regional defaults.
 *
 * @package App\Shared\Domain\Country
 */
final class IsoCountryCatalog
{
    private const array DIACRITIC_FALLBACK = [
        "\u{0105}" => 'a', "\u{0107}" => 'c', "\u{0119}" => 'e', "\u{0142}" => 'l',
        "\u{0144}" => 'n', "\u{00F3}" => 'o', "\u{015B}" => 's', "\u{017A}" => 'z',
        "\u{017C}" => 'z', "\u{00E4}" => 'a', "\u{00F6}" => 'o', "\u{00FC}" => 'u',
        "\u{00DF}" => 'ss', "\u{00E9}" => 'e', "\u{00E8}" => 'e', "\u{00EA}" => 'e',
        "\u{00E1}" => 'a', "\u{00ED}" => 'i', "\u{00FA}" => 'u', "\u{00F1}" => 'n',
        "\u{010D}" => 'c', "\u{0161}" => 's', "\u{017E}" => 'z', "\u{0159}" => 'r',
        "\u{011B}" => 'e', "\u{016F}" => 'u', "\u{00FD}" => 'y', "\u{0103}" => 'a',
        "\u{00E2}" => 'a', "\u{00EE}" => 'i', "\u{0219}" => 's', "\u{021B}" => 't',
        "\u{0151}" => 'o', "\u{0171}" => 'u', "\u{00E5}" => 'a',
    ];

    /** @var array<string, string>|null */
    private static ?array $icuNameLookup = null;

    /** @var array<string, array<string, string>> */
    private static array $optionsByLocale = [];

    /**
     * Returns all 250 supported ISO 3166-1 alpha-2 codes in deterministic alphabetical code order.
     *
     * @return list<string>
     */
    public static function allCodes(): array
    {
        return array_keys(IsoCountryRegistryData::ENGLISH_NAMES);
    }

    /**
     * Verifies whether `$code` is a canonical ISO 3166-1 alpha-2 country/territory code.
     */
    public static function isValidCode(?string $code): bool
    {
        if ($code === null) {
            return false;
        }
        $upper = strtoupper(trim($code));

        return isset(IsoCountryRegistryData::ENGLISH_NAMES[$upper]);
    }

    /**
     * Normalizes an ISO-2 code, ISO-3 code, or localized country name (EN/PL/DE/FR/ES/native)
     * into an uppercase 2-letter ISO 3166-1 alpha-2 code, or returns `''` when unrecognized.
     */
    public static function normalizeToCode(?string $raw): string
    {
        $hasCtrl = $raw === null || preg_match('/[\x00-\x1F\x7F]/', $raw) === 1;
        $clean = $hasCtrl ? '' : trim((string) preg_replace('/\s+/u', ' ', $raw));
        if ($clean === '') {
            return '';
        }

        $direct = self::matchDirectIsoOrBracketedCode($clean);
        if ($direct !== '') {
            return $direct;
        }

        $folded = self::foldLookupKey($clean);

        return $folded === ''
            ? ''
            : (IsoCountryRegistryData::COMMON_ALIASES[$folded] ?? (self::loadIcuNameLookup()[$folded] ?? ''));
    }

    private static function matchDirectIsoOrBracketedCode(string $clean): string
    {
        $upper = strtoupper($clean);
        $direct = isset(IsoCountryRegistryData::ENGLISH_NAMES[$upper])
            ? $upper
            : (IsoCountryRegistryData::ALPHA3_TO_ALPHA2[$upper] ?? '');
        if ($direct !== '') {
            return $direct;
        }
        if (
            preg_match('/^([A-Za-z]{2})\s*[(\[]/', $clean, $m) === 1
            || preg_match('/[(\[]([A-Za-z]{2})[)\]]$/', $clean, $m) === 1
        ) {
            $candidate = strtoupper($m[1]);
            return isset(IsoCountryRegistryData::ENGLISH_NAMES[$candidate]) ? $candidate : '';
        }

        return '';
    }

    /**
     * Resolves the localized display name for an ISO country code or free-text country name.
     */
    public static function displayName(?string $codeOrName, string $locale = 'en'): string
    {
        $trimmed = trim((string) $codeOrName);
        if ($trimmed === '') {
            return '';
        }

        $iso = self::normalizeToCode($trimmed);
        if ($iso === '') {
            return $trimmed;
        }

        $lang = self::normalizeLocaleTag($locale);
        $options = self::loadFullOptionsForLocale($lang);

        return $options[$iso] ?? IsoCountryRegistryData::ENGLISH_NAMES[$iso];
    }

    /**
     * Returns `[isoCode => localizedDisplayName]` sorted alphabetically according to `$locale` collation.
     *
     * @param list<string>|null $allowedCodes Optional subset of ISO codes (e.g. storefront shippable countries).
     * @return array<string, string>
     */
    public static function optionsForLocale(string $locale = 'en', ?array $allowedCodes = null): array
    {
        $lang = self::normalizeLocaleTag($locale);
        $all = self::loadFullOptionsForLocale($lang);
        if ($allowedCodes === null || $allowedCodes === []) {
            return $all;
        }

        $allowedSet = [];
        foreach ($allowedCodes as $candidate) {
            $iso = self::normalizeToCode((string) $candidate);
            if ($iso !== '') {
                $allowedSet[$iso] = true;
            }
        }

        $filtered = [];
        foreach ($all as $iso => $label) {
            if (isset($allowedSet[$iso])) {
                $filtered[$iso] = $label;
            }
        }

        return $filtered;
    }

    /**
     * Resolves the relative public SVG flag asset path (`/assets/images/flags/<iso2>.svg`) or `''`.
     */
    public static function flagAssetPath(?string $codeOrName): string
    {
        $iso = self::normalizeToCode($codeOrName);

        return $iso !== '' ? '/assets/images/flags/' . strtolower($iso) . '.svg' : '';
    }

    /**
     * Resolves the ITU-T E.164 numeric calling prefix (without `+`, e.g. `'48'`, `'49'`, `'1'`) or `''`.
     */
    public static function dialCode(?string $codeOrName): string
    {
        $iso = self::normalizeToCode($codeOrName);
        if ($iso === '') {
            return '';
        }

        $code = PhoneNumberUtil::getInstance()->getCountryCodeForRegion($iso);

        return $code > 0 ? (string) $code : '';
    }

    /**
     * Determines whether the country belongs to the 27-member European Union VAT area.
     */
    public static function isEuMember(?string $codeOrName): bool
    {
        $iso = self::normalizeToCode($codeOrName);

        return $iso !== '' && isset(IsoCountryRegistryData::EU_MEMBERS[$iso]);
    }

    /**
     * Validates a national postal code against the country's standard format (or safe alphanumeric fallback).
     */
    public static function isValidPostalCode(string $postalCode, ?string $countryCodeOrName = null): bool
    {
        $cleanPostal = trim($postalCode);
        if ($cleanPostal === '' || preg_match('/[\x00-\x1F\x7F<>]/', $cleanPostal) === 1) {
            return false;
        }

        $iso = self::normalizeToCode($countryCodeOrName);
        $pattern = $iso !== '' ? (IsoCountryRegistryData::POSTAL_PATTERNS[$iso] ?? null) : null;
        if ($pattern !== null) {
            return preg_match($pattern, $cleanPostal) === 1;
        }

        return preg_match('/^[A-Za-z0-9][A-Za-z0-9\s\-]{1,15}$/', $cleanPostal) === 1;
    }

    /**
     * @return array<string, string>
     */
    private static function loadFullOptionsForLocale(string $lang): array
    {
        if (isset(self::$optionsByLocale[$lang])) {
            return self::$optionsByLocale[$lang];
        }

        $map = [];
        foreach (IsoCountryRegistryData::ENGLISH_NAMES as $iso => $englishFallback) {
            $icuName = class_exists(Locale::class)
                ? trim((string) Locale::getDisplayRegion('-' . $iso, $lang))
                : '';
            $map[$iso] = ($icuName !== '' && strtoupper($icuName) !== $iso) ? $icuName : $englishFallback;
        }

        if (class_exists(Collator::class)) {
            $collator = Collator::create($lang);
            if ($collator !== null) {
                $collator->asort($map, Collator::SORT_STRING);

                return self::$optionsByLocale[$lang] = $map;
            }
        }

        asort($map, SORT_NATURAL | SORT_FLAG_CASE);

        return self::$optionsByLocale[$lang] = $map;
    }

    /**
     * @return array<string, string>
     */
    private static function loadIcuNameLookup(): array
    {
        if (self::$icuNameLookup !== null) {
            return self::$icuNameLookup;
        }

        $lookup = [];
        foreach (IsoCountryRegistryData::ENGLISH_NAMES as $iso => $enName) {
            self::registerLookupLabel($lookup, $enName, $iso);
        }

        if (class_exists(ResourceBundle::class)) {
            foreach (['en', 'pl', 'de', 'fr', 'es'] as $locale) {
                self::populateIcuLocaleEntries($lookup, $locale);
            }
        }

        return self::$icuNameLookup = $lookup;
    }

    /** @param array<string, string> $lookup */
    private static function populateIcuLocaleEntries(array &$lookup, string $locale): void
    {
        $countries = ResourceBundle::create($locale, 'ICUDATA-region')?->get('Countries');
        if (!$countries instanceof ResourceBundle) {
            return;
        }
        foreach ($countries as $code => $label) {
            $iso = strtoupper((string) $code);
            if (isset(IsoCountryRegistryData::ENGLISH_NAMES[$iso]) && is_string($label)) {
                self::registerLookupLabel($lookup, $label, $iso);
            }
        }
    }

    /** @param array<string, string> $lookup */
    private static function registerLookupLabel(array &$lookup, string $label, string $iso): void
    {
        $folded = self::foldLookupKey($label);
        if ($folded !== '') {
            $lookup[$folded] = $iso;
        }
    }

    private static function foldLookupKey(string $value): string
    {
        $lower = mb_strtolower(trim($value), 'UTF-8');
        $mapped = strtr($lower, self::DIACRITIC_FALLBACK);
        if (class_exists(Transliterator::class)) {
            $trans = Transliterator::create('Any-Latin; Latin-ASCII; Lower()');
            if ($trans !== null) {
                $mapped = (string) $trans->transliterate($mapped);
            }
        }

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $mapped));
    }

    private static function normalizeLocaleTag(string $locale): string
    {
        $clean = strtolower(trim($locale));
        if (preg_match('/^([a-z]{2})(?:[_-][a-z]{2})?$/', $clean, $m) === 1) {
            return $m[1];
        }

        return 'en';
    }
}
