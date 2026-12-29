<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Domain\Validation\TaxIdentifierValidator;
use InvalidArgumentException;

/**
 * Sanitizer and defensive validator protecting checkout, customer account and CRM sync from malicious inputs.
 *
 * @package App\Modules\Cms\Ecommerce\Checkout\Application\Service
 */
final class CmsInputSanitizer
{
    private const string NON_DIGITS_PATTERN = '/\D/';

    /** @var list<string> EU member-state VAT country prefixes for bare domestic B2B VAT normalization. */
    private const array EU_VAT_COUNTRIES = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES', 'FI', 'FR', 'GR', 'HR',
        'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PT', 'RO', 'SE', 'SI', 'SK',
    ];

    /**
     * Validates Polish NIP tax identifier using modulo 11 checksum weights (rejecting `0000000000`).
     *
     * @param string|null $rawNip
     * @return string|null 10-digit clean NIP or null if input was empty
     * @throws InvalidArgumentException When NIP fails length or checksum verification.
     */
    public static function validateAndFormatNip(?string $rawNip): ?string
    {
        if ($rawNip === null || trim($rawNip) === '') {
            return null;
        }

        $digitsOnly = (string) preg_replace(self::NON_DIGITS_PATTERN, '', $rawNip);
        if (strlen($digitsOnly) !== 10) {
            throw new InvalidArgumentException(
                'Tax ID (NIP) must consist of exactly 10 digits (provided: ' . substr($digitsOnly, 0, 16) . ').'
            );
        }

        $normalized = TaxIdentifierValidator::normalizePolishNip($rawNip);
        if ($normalized === null) {
            throw new InvalidArgumentException(
                'The provided Tax ID (NIP) is invalid (checksum mismatch).'
            );
        }

        return $normalized;
    }

    /**
     * Validates and formats domestic (`PL` NIP only when prefixed with `PL` or `$countryCode === 'PL'`)
     * or international/EU B2B tax identification numbers without regional `PL` assumptions.
     *
     * @param string|null $rawVat Raw VAT/Tax ID input.
     * @param string $countryCode ISO-2 country code of the company or delivery.
     * @return string|null Normalized VAT/Tax identifier or null when empty.
     * @throws InvalidArgumentException When the VAT/Tax identifier is structurally invalid.
     */
    public static function validateAndFormatVatId(?string $rawVat, string $countryCode = ''): ?string
    {
        if ($rawVat === null || trim($rawVat) === '') {
            return null;
        }

        $trimmed = trim($rawVat);
        $country = strtoupper(trim($countryCode));
        $compact = strtoupper((string) preg_replace('/[\s\-]/', '', $trimmed));
        $strippedPunct = strtoupper((string) preg_replace('/[\s\-.\/]/', '', $trimmed));

        if (
            str_starts_with($compact, 'PL')
            || str_starts_with($strippedPunct, 'PL')
            || TaxIdentifierValidator::isPolishCountryContext($country)
        ) {
            return self::validateAndFormatNip($trimmed);
        }

        if (!TaxIdentifierValidator::isValidInternationalTaxId($trimmed, $country !== '' ? $country : null)) {
            throw new InvalidArgumentException('The provided VAT/Tax ID is invalid.');
        }

        return self::formatValidatedInternationalVatId($trimmed, $compact, $country);
    }

    private static function formatValidatedInternationalVatId(string $trimmed, string $compact, string $country): string
    {
        if (preg_match('/^[A-Z]{2}[A-Z0-9]{5,14}$/', $compact) === 1) {
            return $compact;
        }

        if (in_array($country, self::EU_VAT_COUNTRIES, true) && preg_match('/^[A-Z0-9]{5,14}$/', $compact) === 1) {
            return $country . $compact;
        }

        return strtoupper((string) preg_replace('/\s+/', ' ', $trimmed));
    }

    /**
     * Sanitizes and rigorously checks email address.
     *
     * @param string $rawEmail
     * @return string Normalized lowercase email address
     * @throws InvalidArgumentException
     */
    public static function sanitizeEmail(string $rawEmail): string
    {
        $trimmed = trim($rawEmail);
        if (preg_match('/[<>\'"`;()\\\]/', $trimmed) === 1) {
            throw new InvalidArgumentException('Email address contains disallowed special characters.');
        }

        $email = strtolower(strip_tags($trimmed));
        $email = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $email);

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid email address provided.');
        }

        return substr($email, 0, 191);
    }

    /**
     * Sanitizes phone number to digits and optional leading plus sign.
     */
    public static function sanitizePhone(?string $rawPhone): ?string
    {
        if ($rawPhone === null || trim($rawPhone) === '') {
            return null;
        }

        $hasLeadingPlus = str_starts_with(trim($rawPhone), '+');
        $digits = preg_replace(self::NON_DIGITS_PATTERN, '', $rawPhone);
        if ($digits === null || $digits === '') {
            return null;
        }

        $formatted = ($hasLeadingPlus ? '+' : '') . $digits;
        if (strlen($formatted) < 7 || strlen($formatted) > 20) {
            throw new InvalidArgumentException('Phone number must contain between 7 and 20 digits.');
        }

        return $formatted;
    }

    /**
     * Sanitizes and normalizes postal code (XX-XXX when country is PL, uncorrupted international format otherwise).
     */
    public static function sanitizePostalCode(?string $rawPostal, string $countryCode = ''): string
    {
        if ($rawPostal === null || trim($rawPostal) === '') {
            return '';
        }

        $clean = trim(strip_tags($rawPostal));
        $digits = preg_replace(self::NON_DIGITS_PATTERN, '', $clean);

        if (strtoupper(trim($countryCode)) === 'PL' && strlen((string) $digits) === 5) {
            return substr((string) $digits, 0, 2) . '-' . substr((string) $digits, 2, 3);
        }

        $sanitized = (string) preg_replace('/[^\w\- ]/u', '', $clean);
        return substr(trim($sanitized), 0, 16);
    }

    /**
     * Sanitizes standard user textual field (name, city, address, company name).
     */
    public static function sanitizeText(?string $rawText, int $maxLength = 255): string
    {
        if ($rawText === null) {
            return '';
        }

        $clean = trim(strip_tags($rawText));
        $clean = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $clean);
        $clean = (string) preg_replace('/\s{2,}/u', ' ', $clean);

        return mb_substr($clean, 0, $maxLength, 'UTF-8');
    }
}
