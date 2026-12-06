<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Database\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;
use PDO;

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
     * Escapes LIKE wildcards (%, _ and the escape character itself) to prevent wildcard injection and ReDoS.
     *
     * This is the only LIKE escaper of the application, for every tier and module. Statements written with an
     * explicit `ESCAPE '!'` clause pass `'!'` as the escape character.
     *
     * @param string $value Untrusted search value.
     * @return string Escaped string safe for LIKE matching.
     */
    public static function escapeLikeWildcards(string $value, string $escapeChar = '\\'): string
    {
        return strtr($value, [
            $escapeChar => $escapeChar . $escapeChar,
            '%'         => $escapeChar . '%',
            '_'         => $escapeChar . '_',
        ]);
    }

    /**
     * Builds a "contains" LIKE pattern whose user-supplied part can only match itself.
     *
     * Every LIKE binding built from a runtime value MUST go through this method (or escapeLikeWildcards for
     * prefix/suffix patterns): a raw `%` or `_` typed into a search box otherwise becomes a wildcard scan.
     */
    public static function likeContains(string|int|float $value): string
    {
        return '%' . self::escapeLikeWildcards((string) $value) . '%';
    }

    /**
     * Returns the ` ESCAPE` clause that makes the backslash escaping above explicit for the connected driver.
     *
     * MariaDB/MySQL treat the backslash as the LIKE escape character by default; SQLite has no default escape
     * character, so a statement that must behave identically on both appends this clause after the placeholder.
     */
    public static function likeEscapeClause(PDO $pdo): string
    {
        return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? " ESCAPE '\\'" : " ESCAPE '\\\\'";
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
