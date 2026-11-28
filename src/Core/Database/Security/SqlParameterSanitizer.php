<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Database\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;

/**
 * Enterprise SQL Parameter Sanitizer.
 *
 * Provides defense-in-depth sanitization for SQL query parameters, including
 * LIKE wildcard escaping and null-byte injection prevention.
 *
 * @package App\Core\Database\Security
 */
final readonly class SqlParameterSanitizer
{
    /**
     * Escapes LIKE wildcards (%, _, \) to prevent wildcard injection and ReDoS.
     *
     * @param string $value Untrusted search value.
     * @return string Escaped string safe for LIKE matching.
     */
    public static function escapeLikeWildcards(string $value): string
    {
        return addcslashes($value, '%_\\');
    }

    /**
     * Asserts that a parameter string contains no null-byte character (\0).
     *
     * @param string $value Input string.
     * @return string Validated input string.
     * @throws InvalidArgumentException If string contains a null byte.
     */
    public static function assertNoNullByte(string $value): string
    {
        if (str_contains($value, "\0")) {
            throw new InvalidArgumentException('SQL parameter contains forbidden null-byte character.');
        }

        return $value;
    }

    /**
     * Strips null-byte characters from string parameter.
     *
     * @param string $value Input string.
     * @return string Sanitized string without null bytes.
     */
    public static function stripNullBytes(string $value): string
    {
        return str_replace("\0", '', $value);
    }
}
