<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Database\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;
use Yiisoft\Db\Expression\Value\Identifier;

/**
 * Enterprise SQL Identifier Security Validator.
 *
 * Enforces strict whitelist validation and safe escaping for dynamic SQL table,
 * view, and column identifiers to prevent SQL injection vulnerabilities.
 *
 * @package App\Core\Database\Security
 */
final readonly class SqlIdentifierValidator
{
    private const string PATTERN = '/^\w{1,64}$/';

    /**
     * Checks whether an identifier matches safe alphanumeric SQL naming conventions.
     *
     * @param string $identifier Table or column name to test.
     * @return bool True if valid, false otherwise.
     *
     * @phpstan-pure
     */
    public static function isValid(string $identifier): bool
    {
        return preg_match(self::PATTERN, $identifier) === 1;
    }

    /**
     * Asserts that an identifier is strictly valid, throwing an exception if invalid.
     *
     * @param string $identifier Table or column name.
     * @param string $context    Optional descriptive label for error reporting.
     * @return string Validated identifier.
     * @throws InvalidArgumentException If identifier contains illegal characters.
     *
     * @phpstan-pure
     */
    public static function assertIdentifier(string $identifier, string $context = 'identifier'): string
    {
        if (!self::isValid($identifier)) {
            throw new InvalidArgumentException(
                sprintf('Invalid SQL %s "%s". Must match [a-zA-Z0-9_]{1,64}.', $context, $identifier)
            );
        }

        return $identifier;
    }

    /**
     * Validates and encloses an identifier with backticks.
     *
     * @param string $identifier Table or column name.
     * @return string Quoted identifier.
     * @throws InvalidArgumentException If identifier contains illegal characters.
     *
     * @phpstan-pure
     */
    public static function quote(string $identifier): string
    {
        return '`' . self::assertIdentifier($identifier) . '`';
    }

    /**
     * Validates and quotes a column identifier, supporting optional table alias (e.g. `table.column`).
     *
     * @param string $column Column name or alias.column.
     * @return string Quoted column expression.
     * @throws InvalidArgumentException If any part of the identifier is invalid.
     *
     * @phpstan-pure
     */
    public static function quoteColumn(string $column): string
    {
        $parts = explode('.', $column, 2);
        if (count($parts) === 2) {
            return self::quote($parts[0]) . '.' . self::quote($parts[1]);
        }

        return self::quote($column);
    }

    /**
     * Builds a validated Yii3 DB `Identifier` expression (`column` or `alias.column`) for `QueryBuilder`.
     *
     * @throws InvalidArgumentException If any segment violates `[a-zA-Z0-9_]{1,64}`.
     */
    public static function toYiiIdentifier(string $identifier): Identifier
    {
        $parts = explode('.', $identifier, 2);
        if (count($parts) === 2) {
            return new Identifier([
                self::assertIdentifier($parts[0], 'table alias'),
                self::assertIdentifier($parts[1], 'column'),
            ]);
        }

        return new Identifier(self::assertIdentifier($identifier));
    }

    /**
     * Asserts that a column expression is structurally safe (qualified column or safe virtual composite).
     *
     * @param string $expression Column expression to validate.
     * @return string Validated expression.
     * @throws InvalidArgumentException If expression contains unsafe SQL tokens.
     *
     * @phpstan-pure
     */
    public static function assertValidColumnExpression(string $expression): string
    {
        $trimmed = trim($expression);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Column expression cannot be empty.');
        }

        // Standard alias.column or plain column identifier with optional backticks
        $colPattern = '/^(?:`\w{1,64}`|\w{1,64})(?:\.(?:`\w{1,64}`|\w{1,64}))?$/';
        if (preg_match($colPattern, $trimmed) === 1) {
            return $trimmed;
        }

        // Virtual composite expression: CONCAT_WS(' ', NULLIF(alias.col, ''), ...)
        $compositePattern = '/^CONCAT_WS\(\s*\'[^\'\\\\\x00-\x1f]{0,8}\'\s*(?:,\s*NULLIF\('
            . '(?:`\w{1,64}`|\w{1,64})(?:\.(?:`\w{1,64}`|\w{1,64}))?'
            . ',\s*\'\'\)\s*)+\)$/i';
        if (preg_match($compositePattern, $trimmed) === 1) {
            return $trimmed;
        }

        // Correlated M:M subquery: (SELECT GROUP_CONCAT(alias.col SEPARATOR ', ') FROM tbl a JOIN ...)
        $groupConcatPattern = '/^\(SELECT\s+GROUP_CONCAT\(\w{1,64}\.\w{1,64}\s+SEPARATOR\s+\', \'\)\s+'
            . 'FROM\s+\w{1,64}\s+\w{1,64}\s+JOIN\s+\w{1,64}\s+\w{1,64}\s+'
            . 'ON\s+\w{1,64}\.\w{1,64}\s*=\s*\w{1,64}\.\w{1,64}\s+'
            . 'WHERE\s+\w{1,64}\.\w{1,64}\s*=\s*\w{1,64}\.\w{1,64}\)$/i';
        if (preg_match($groupConcatPattern, $trimmed) === 1) {
            return $trimmed;
        }

        throw new InvalidArgumentException(
            sprintf('Invalid or unsafe SQL column expression "%s".', $expression)
        );
    }

    /**
     * Checks whether a column expression is structurally safe.
     *
     * @param string $expression Column expression to test.
     * @return bool True if valid, false otherwise.
     *
     * @phpstan-pure
     */
    public static function isValidColumnExpression(string $expression): bool
    {
        try {
            self::assertValidColumnExpression($expression);
            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * Asserts that an identifier is structurally valid and belongs to an explicit whitelist.
     *
     * @param string $identifier Table or column name to test.
     * @param array<int|string, string> $allowedIdentifiers Allowed identifier whitelist.
     * @return string Validated whitelisted identifier.
     * @throws InvalidArgumentException If identifier is malformed or not in whitelist.
     *
     * @phpstan-pure
     */
    public static function assertWhitelisted(string $identifier, array $allowedIdentifiers): string
    {
        $valid = self::assertIdentifier($identifier);
        if (!in_array($valid, $allowedIdentifiers, true)) {
            throw new InvalidArgumentException(
                sprintf('SQL identifier "%s" is not in the allowed whitelist.', $identifier)
            );
        }

        return $valid;
    }

    /**
     * Filters an array of identifiers, returning only valid identifiers present in the whitelist.
     *
     * @param array<int, string> $identifiers Identifiers to filter.
     * @param array<int|string, string> $allowedIdentifiers Allowed identifier whitelist.
     * @return array<int, string> Filtered safe identifiers.
     *
     * @phpstan-pure
     */
    public static function filterWhitelisted(array $identifiers, array $allowedIdentifiers): array
    {
        $filtered = [];
        foreach ($identifiers as $identifier) {
            if (self::isValid($identifier) && in_array($identifier, $allowedIdentifiers, true)) {
                $filtered[] = $identifier;
            }
        }

        return $filtered;
    }
}

