<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;

/**
 * Sanitizer and defensive validator protecting checkout, customer account and CRM sync from malicious inputs.
 *
 * @package App\Modules\Shop\Checkout\Application\Service
 */
final class ShopInputSanitizer
{
    private const string NON_DIGITS_PATTERN = '/\D/';

    /**
     * Validates Polish NIP tax identifier using modulo 11 checksum weights.
     *
     * @param string|null $rawNip
     * @return string|null 10-digit clean NIP or null if input was empty
     * @throws InvalidArgumentException When NIP fails length or checksum verification.
     */
    public static function validateAndFormatNip(?string $rawNip): ?string
    {
        if ($rawNip === null) {
            return null;
        }

        $clean = preg_replace(self::NON_DIGITS_PATTERN, '', $rawNip);
        if ($clean === null || $clean === '') {
            return null;
        }

        if (strlen($clean) !== 10) {
            throw new InvalidArgumentException(
                'Tax ID (NIP) must consist of exactly 10 digits (provided: ' . substr($clean, 0, 16) . ').'
            );
        }

        $weights = [6, 5, 7, 2, 3, 4, 5, 6, 7];
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += (int) $clean[$i] * $weights[$i];
        }

        $control = $sum % 11;
        if ($control === 10 || $control !== (int) $clean[9]) {
            throw new InvalidArgumentException(
                'The provided Tax ID (NIP) is invalid (checksum mismatch).'
            );
        }

        return $clean;
    }

    /**
     * Validates and formats domestic (PL NIP) or international/EU B2B VAT identification number.
     *
     * @param string|null $rawVat Raw VAT/NIP input.
     * @param string $countryCode ISO-2 country code of the company or delivery.
     * @return string|null Normalized VAT identifier or null when empty.
     * @throws InvalidArgumentException When the VAT identifier is structurally invalid.
     */
    public static function validateAndFormatVatId(?string $rawVat, string $countryCode = ''): ?string
    {
        $clean = $rawVat !== null ? strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $rawVat)) : '';
        if ($clean === '') {
            return null;
        }

        return self::resolveFormattedVatId($clean, strtoupper(trim($countryCode)));
    }

    private static function resolveFormattedVatId(string $clean, string $country): ?string
    {
        if (str_starts_with($clean, 'PL')) {
            return self::validateAndFormatNip(substr($clean, 2));
        }

        if (preg_match('/^[A-Z]{2}[A-Z0-9]{5,12}$/', $clean) === 1 && preg_match('/\d/', substr($clean, 2)) === 1) {
            return $clean;
        }

        return self::resolveFallbackVatId($clean, $country);
    }

    private static function resolveFallbackVatId(string $clean, string $country): ?string
    {
        if ($country === 'PL' || ($country === '' && ctype_digit($clean) && strlen($clean) === 10)) {
            return self::validateAndFormatNip($clean);
        }

        if (
            $country !== ''
            && preg_match('/^[A-Z0-9]{5,14}$/', $clean) === 1
            && preg_match('/\d/', $clean) === 1
        ) {
            return $country . $clean;
        }

        if (ctype_digit($clean)) {
            return self::validateAndFormatNip($clean);
        }

        throw new InvalidArgumentException('The provided VAT/Tax ID is invalid.');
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
