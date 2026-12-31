<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Domain\Validation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Domain\Country\IsoCountryCatalog;

/**
 * Multi-country Tax & VAT Identifier validator (`#327`).
 *
 * Enforces Polish 10-digit NIP modulo-11 checksums ONLY when the identifier carries an explicit
 * `PL` prefix or the explicit country context names Poland (`PL`, `POL`, `Polska`, `Poland`) (Zero
 * Hardcoded Regional Defaults), while validating EU/ISO 2-letter VAT numbers and international
 * corporate tax identifiers (US EIN, UK UTR, Swiss UID, etc.).
 */
final readonly class TaxIdentifierValidator
{
    /** @var list<int> Statutory Polish NIP modulo-11 weights. */
    private const array POLISH_NIP_WEIGHTS = [6, 5, 7, 2, 3, 4, 5, 6, 7];

    /** @var list<string> Country codes and free-text names designating Poland. */
    private const array POLISH_COUNTRY_ALIASES = ['PL', 'POL', 'POLSKA', 'POLAND'];

    public static function isPolishCountryContext(?string $countryCode): bool
    {
        $raw = strtoupper(trim((string) $countryCode));

        return in_array($raw, self::POLISH_COUNTRY_ALIASES, true)
            || ($raw !== '' && IsoCountryCatalog::normalizeToCode($raw) === 'PL');
    }

    /**
     * Validates a Polish 10-digit NIP (with optional `PL` prefix, spaces, or hyphens).
     * Explicitly rejects all-zero `'0000000000'` and modulo-11 remainder `10`.
     */
    public static function isValidPolishNip(string $raw): bool
    {
        return self::normalizePolishNip($raw) !== null;
    }

    /**
     * Normalizes a valid Polish NIP to its canonical 10-digit numeric form, or returns `null` when invalid.
     */
    public static function normalizePolishNip(string $raw): ?string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $raw) === 1) {
            return null;
        }
        $clean = strtoupper((string) preg_replace('/[\s\-]/', '', trim($raw)));
        if (str_starts_with($clean, 'PL')) {
            $clean = substr($clean, 2);
        }
        if (preg_match('/^\d{10}$/', $clean) !== 1 || $clean === '0000000000') {
            return null;
        }

        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += ((int) $clean[$i]) * self::POLISH_NIP_WEIGHTS[$i];
        }
        $checksum = $sum % 11;

        return ($checksum < 10 && $checksum === (int) $clean[9]) ? $clean : null;
    }

    /**
     * Validates a domestic or international corporate tax / VAT identifier without assuming `PL` by default.
     */
    public static function isValidInternationalTaxId(string $raw, ?string $countryCode = null): bool
    {
        $trimmed = trim($raw);
        if (preg_match('/[\x00-\x1F\x7F]/', $raw) === 1 || $trimmed === '') {
            return false;
        }

        $compact = strtoupper((string) preg_replace('/[\s\-]/', '', $trimmed));
        $strippedPunct = strtoupper((string) preg_replace('/[\s\-.\/]/', '', $trimmed));

        if (
            str_starts_with($compact, 'PL')
            || str_starts_with($strippedPunct, 'PL')
            || self::isPolishCountryContext($countryCode)
        ) {
            return self::isValidPolishNip($trimmed);
        }

        return self::isValidNonPolishTaxId($trimmed, $compact);
    }

    private static function isValidNonPolishTaxId(string $trimmed, string $compact): bool
    {
        if (preg_match('/^[A-Za-z]{2}/', $trimmed) === 1 && preg_match('/^[A-Z0-9]+$/', $compact) === 1) {
            return preg_match('/^[A-Z]{2}[A-Z0-9]{5,14}$/', $compact) === 1
                && preg_match('/\d/', substr($compact, 2)) === 1;
        }

        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9\- .\/]{4,31}$/', $trimmed) !== 1) {
            return false;
        }

        $alnum = (string) preg_replace('/[^A-Za-z0-9]/', '', $trimmed);

        return strlen($alnum) >= 5 && preg_match('/\d/', $alnum) === 1;
    }
}
