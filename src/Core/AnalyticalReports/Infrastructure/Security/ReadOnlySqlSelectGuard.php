<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Infrastructure\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\AnalyticalReports\Domain\Exception\AnalyticalReportException;

/**
 * Enforces strict read-only SQL invariants on declarative report `SELECT` templates
 * and static condition fragments, blocking DDL, DML, comments, file I/O, and stacked queries.
 *
 * @package App\Core\AnalyticalReports\Infrastructure\Security
 */
final readonly class ReadOnlySqlSelectGuard
{
    private const string FORBIDDEN_TOKENS_PATTERN = '/\b(?:'
        . 'INSERT|UPDATE|DELETE|REPLACE|MERGE|DROP|ALTER|TRUNCATE|CREATE|RENAME|'
        . 'GRANT|REVOKE|CALL|EXEC|EXECUTE|PREPARE|DEALLOCATE|HANDLER|'
        . 'OUTFILE|DUMPFILE|LOAD_FILE|LOAD\s+DATA|SLEEP|BENCHMARK|'
        . 'LOCK|UNLOCK|SET|PRAGMA|ATTACH|DETACH|VACUUM'
        . ')\b/i';

    /**
     * Validates a complete read-only `SELECT` (or `WITH ... SELECT`) SQL query template.
     */
    public static function assertReadOnlySelect(string $sql): string
    {
        $trimmed = trim($sql);
        if ($trimmed === '') {
            throw new AnalyticalReportException('Analytical report SQL template cannot be empty.');
        }

        self::assertNoCommentsOrStackedStatements($trimmed);
        $stripped = self::stripSingleQuotedLiterals($trimmed);
        if (preg_match('/^(?:SELECT|WITH)\b/i', $stripped) !== 1) {
            throw new AnalyticalReportException('Analytical report SQL template must begin with SELECT or WITH.');
        }
        if (preg_match(self::FORBIDDEN_TOKENS_PATTERN, $stripped) === 1) {
            throw new AnalyticalReportException('Forbidden mutating or administrative SQL keyword in report query.');
        }

        return $trimmed;
    }

    /**
     * Validates a static `WHERE` or `JOIN ON` predicate fragment.
     */
    public static function assertSafePredicateFragment(string $fragment, string $context = 'predicate'): string
    {
        $trimmed = trim($fragment);
        if ($trimmed === '') {
            throw new AnalyticalReportException(sprintf('Empty SQL %s is not allowed.', $context));
        }

        self::assertNoCommentsOrStackedStatements($trimmed);
        $stripped = self::stripSingleQuotedLiterals($trimmed);
        if (preg_match(self::FORBIDDEN_TOKENS_PATTERN, $stripped) === 1) {
            throw new AnalyticalReportException(sprintf('Forbidden SQL keyword detected in %s.', $context));
        }
        if (preg_match('/\bUNION\b/i', $stripped) === 1) {
            throw new AnalyticalReportException(sprintf('UNION is not permitted inside %s.', $context));
        }

        return $trimmed;
    }

    private static function assertNoCommentsOrStackedStatements(string $sql): void
    {
        $stripped = self::stripQuotedLiteralsAndIdentifiers($sql);
        if (
            str_contains($stripped, ';')
            || str_contains($stripped, '--')
            || str_contains($stripped, '/*')
            || str_contains($stripped, '*/')
            || str_contains($stripped, '#')
        ) {
            throw new AnalyticalReportException(
                'Semicolons and SQL comments are strictly forbidden in analytical report definitions.'
            );
        }
    }

    private static function stripSingleQuotedLiterals(string $sql): string
    {
        return self::stripQuotedLiteralsAndIdentifiers($sql);
    }

    /**
     * Stateful SQL lexer that replaces `'...'`, `"..."`, and `` `...` `` bodies with inert placeholders
     * so quotes embedded inside backtick identifiers can never hide stacked statements or comments.
     */
    private static function stripQuotedLiteralsAndIdentifiers(string $sql): string
    {
        $len = strlen($sql);
        $out = '';
        $i = 0;
        while ($i < $len) {
            $ch = $sql[$i];
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                [$nextIdx, $closed] = self::consumeQuotedToken($sql, $i, $len, $ch);
                if (!$closed) {
                    throw new AnalyticalReportException('Unclosed quote or identifier delimiter in report SQL.');
                }
                $out .= $ch === '`' ? '`__id__`' : "''";
                $i = $nextIdx;
                continue;
            }
            $out .= $ch;
            $i++;
        }

        return $out;
    }

    /** @return array{0: int, 1: bool} */
    private static function consumeQuotedToken(string $sql, int $start, int $len, string $quote): array
    {
        $i = $start + 1;
        while ($i < $len) {
            $cur = $sql[$i];
            if ($quote !== '`' && $cur === '\\') {
                $i += 2;
                continue;
            }
            if ($cur === $quote) {
                if (($i + 1) < $len && $sql[$i + 1] === $quote) {
                    $i += 2;
                    continue;
                }

                return [$i + 1, true];
            }
            $i++;
        }

        return [$len, false];
    }
}
