<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Domain\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;

/**
 * Enterprise Translation Security and Identifier Validator.
 *
 * Enforces strict format boundaries for translation locales, categories, and message keys
 * to eliminate Path Traversal, Local File Inclusion (LFI), and Arbitrary File Creation attacks.
 *
 * @package App\Core\Translation\Domain\Security
 */
final readonly class TranslationSecurityValidator
{
    /** @var string Strict regex for ISO/BCP-47 locale format (e.g. 'en', 'pl', 'en_US'). */
    public const string LOCALE_REGEX = '/^[a-z]{2}(_[A-Z]{2})?$/';

    /** @var string Strict regex for catalog category name (e.g. 'app', 'menu', 'field'). */
    public const string CATEGORY_REGEX = '/^\w{1,64}$/';

    /** @var string Strict regex for message key (e.g. 'save', 'users.title', 'btn.export_records'). */
    public const string KEY_REGEX = '/^[\w.-]{1,128}$/';

    /**
     * Asserts that a locale string complies with the strict ISO format.
     *
     * @param string $locale Locale identifier to validate.
     * @throws InvalidArgumentException When locale format is invalid or contains traversal.
     */
    public static function assertValidLocale(string $locale): void
    {
        if (!self::isValidLocale($locale)) {
            throw new InvalidArgumentException(
                "Invalid translation locale '{$locale}'. Must match ISO format (e.g. 'en', 'pl', 'en_US')."
            );
        }
    }

    /**
     * Normalizes a locale identifier into canonical ISO/BCP-47 casing (`en`, `pl`, `de_AT`, `en_US`).
     *
     * Preserves lowercase language subtags and uppercase 2-letter region subtags without mutating
     * invalid traversal strings into valid paths.
     */
    public static function normalizeLocale(string $locale): string
    {
        $trimmed = trim($locale);
        if ($trimmed === '') {
            return '';
        }
        if (preg_match('/^([a-z]{2})[_-]([a-z]{2})$/i', $trimmed, $m) === 1) {
            return strtolower($m[1]) . '_' . strtoupper($m[2]);
        }

        return str_replace('-', '_', strtolower($trimmed));
    }

    /**
     * Checks if a locale identifier is valid.
     *
     * @param string $locale Locale identifier to check.
     * @return bool True if valid, false otherwise.
     */
    public static function isValidLocale(string $locale): bool
    {
        if (str_contains($locale, "\0") || strlen($locale) < 2 || strlen($locale) > 5) {
            return false;
        }

        return preg_match(self::LOCALE_REGEX, $locale) === 1;
    }

    /**
     * Asserts that a translation category identifier complies with the strict whitelist.
     *
     * @param string $category Category identifier to validate.
     * @throws InvalidArgumentException When category format is invalid or contains traversal.
     */
    public static function assertValidCategory(string $category): void
    {
        if (!self::isValidCategory($category)) {
            throw new InvalidArgumentException(
                "Invalid translation category '{$category}'. Must contain 1-64 alphanumeric or underscore chars."
            );
        }
    }

    /**
     * Checks if a category identifier is valid.
     *
     * @param string $category Category identifier to check.
     * @return bool True if valid, false otherwise.
     */
    public static function isValidCategory(string $category): bool
    {
        if (str_contains($category, "\0") || strlen($category) < 1 || strlen($category) > 64) {
            return false;
        }

        return preg_match(self::CATEGORY_REGEX, $category) === 1;
    }

    /**
     * Asserts that a message key complies with the allowed characters.
     *
     * @param string $key Message key to validate.
     * @throws InvalidArgumentException When key format is invalid.
     */
    public static function assertValidMessageKey(string $key): void
    {
        if (!self::isValidMessageKey($key)) {
            throw new InvalidArgumentException(
                "Invalid translation message key '{$key}'. Must contain 1-128 valid key characters."
            );
        }
    }

    /**
     * Checks if a message key identifier is valid.
     *
     * @param string $key Message key identifier to check.
     * @return bool True if valid, false otherwise.
     */
    public static function isValidMessageKey(string $key): bool
    {
        if (str_contains($key, "\0") || strlen($key) < 1 || strlen($key) > 128) {
            return false;
        }

        return preg_match(self::KEY_REGEX, $key) === 1;
    }
}
