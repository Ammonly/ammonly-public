<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Stateless quote-aware SQL script cleaner and statement splitter for dataset imports.
 *
 * Uses single-pass lexical scanning so escaped trailing backslashes (`'C:\\'`) and SQL comment
 * tokens (`/* ... * /`, `-- ...`) embedded inside string literals are preserved intact.
 */
final class SqlStatementSplitter
{
    /**
     * Strips UTF-8 BOM, quote-external block/line comments, and `SET FOREIGN_KEY_CHECKS` toggles.
     */
    public static function cleanComments(string $rawSql): string
    {
        if (str_starts_with($rawSql, "\xEF\xBB\xBF")) {
            $rawSql = substr($rawSql, 3);
        }

        $cleaned = self::stripCommentsOutsideQuotes($rawSql);

        return self::stripForeignKeyTogglesOutsideQuotes($cleaned);
    }

    /**
     * Splits a cleaned SQL script into executable statements while respecting string/identifier quotes.
     *
     * @return list<string>
     */
    public static function split(string $cleanSql): array
    {
        $statements = [];
        $len = strlen($cleanSql);
        $start = 0;
        $i = 0;

        while ($i < $len) {
            $char = $cleanSql[$i];
            if ($char === "'" || $char === '"' || $char === '`') {
                $i = self::scanQuotedSpanEnd($cleanSql, $i, $len, $char);
                continue;
            }
            if ($char === ';') {
                $trimmedStmt = trim(substr($cleanSql, $start, $i - $start));
                if ($trimmedStmt !== '') {
                    $statements[] = $trimmedStmt;
                }
                $start = $i + 1;
            }
            $i++;
        }

        if ($start < $len) {
            $tail = trim(substr($cleanSql, $start));
            if ($tail !== '') {
                $statements[] = $tail;
            }
        }

        return $statements;
    }

    /**
     * Returns true when every statement in the batch is pure DML (safe from MySQL implicit DDL commits).
     *
     * @param list<string> $statements
     */
    public static function isPureDmlBatch(array $statements): bool
    {
        foreach ($statements as $sql) {
            if (preg_match('/^\s*(?:INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql) !== 1) {
                return false;
            }
        }

        return $statements !== [];
    }

    private static function stripCommentsOutsideQuotes(string $sql): string
    {
        $len = strlen($sql);
        $out = '';
        $i = 0;

        while ($i < $len) {
            $char = $sql[$i];
            $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

            if ($char === "'" || $char === '"' || $char === '`') {
                $end = self::scanQuotedSpanEnd($sql, $i, $len, $char);
                $out .= substr($sql, $i, $end - $i);
                $i = $end;
                continue;
            }
            $commentEnd = self::tryConsumeComment($sql, $i, $len, $char, $next, $out);
            if ($commentEnd !== null) {
                $i = $commentEnd;
                continue;
            }
            $out .= $char;
            $i++;
        }

        return $out;
    }

    /**
     * Scans past a quoted SQL string/identifier starting at `$openPos` and returns the index immediately after it.
     */
    private static function scanQuotedSpanEnd(string $sql, int $openPos, int $len, string $quoteChar): int
    {
        $pos = $openPos + 1;
        while ($pos < $len) {
            $char = $sql[$pos];
            $next = ($pos + 1 < $len) ? $sql[$pos + 1] : '';
            if ($quoteChar !== '`' && $char === '\\' && $next !== '') {
                $pos += 2;
                continue;
            }
            if ($char === $quoteChar) {
                if ($next === $quoteChar) {
                    $pos += 2;
                    continue;
                }
                return $pos + 1;
            }
            $pos++;
        }

        return $len;
    }

    private static function tryConsumeComment(
        string $sql, int $pos, int $len, string $char, string $next, string &$out
    ): ?int {
        if ($char === '/' && $next === '*') {
            $endPos = strpos($sql, '*/', $pos + 2);
            return $endPos === false ? $len : ($endPos + 2);
        }
        if ($char === '-' && $next === '-' && self::isSqlLineCommentStart($sql, $pos)) {
            $nlPos = strpos($sql, "\n", $pos + 2);
            if ($nlPos !== false) {
                $out .= "\n";
            }
            return $nlPos === false ? $len : ($nlPos + 1);
        }

        return null;
    }

    private static function isSqlLineCommentStart(string $sql, int $pos): bool
    {
        $after = $pos + 2 < strlen($sql) ? $sql[$pos + 2] : '';
        if (!in_array($after, ['', ' ', "\t", "\r", "\n", '-'], true)) {
            return false;
        }
        $prev = $pos > 0 ? $sql[$pos - 1] : "\n";

        return in_array($prev, ["\n", "\r", ' ', "\t", ';'], true);
    }

    private static function stripForeignKeyTogglesOutsideQuotes(string $sql): string
    {
        $statements = self::split($sql);
        if ($statements === []) {
            return '';
        }
        $kept = [];
        foreach ($statements as $stmt) {
            if (preg_match('/^\s*SET\s+FOREIGN_KEY_CHECKS\s*=\s*[01]\s*$/i', $stmt) === 1) {
                continue;
            }
            $kept[] = $stmt;
        }

        return implode(";\n", $kept);
    }
}
