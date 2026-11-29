<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use DomainException;

/**
 * Enforces strict per-tier SQL DML isolation during tier dataset and demo seeding.
 *
 * Rejects any INSERT, REPLACE, UPDATE, DELETE, or TRUNCATE targeting any table belonging
 * to a tier prefix other than the currently active tier (`p_`, `h_`, `c_`, `s_`), including
 * IGNORE/OR-REPLACE variants, schema-qualified identifiers, and multi-table JOIN mutations.
 */
final class TierDmlPrefixGuard
{
    private const array KNOWN_TIER_PREFIXES = ['p_', 'h_', 'c_', 's_', 'a_', 't_', 'u_'];

    private const string IDENT_REF = '(?:`?([a-zA-Z0-9_]+)`?\s*\.\s*)?`?([a-zA-Z0-9_]+)`?';

    /**
     * Asserts that a SQL statement does not mutate any table outside `$allowedPrefix`.
     *
     * @throws DomainException When a cross-tier DML write or unrecognized DML syntax is detected.
     */
    public static function assertAllowed(string $sql, string $allowedPrefix, string $sourceLabel = 'SQL'): void
    {
        $normalizedAllowed = rtrim(strtolower(trim($allowedPrefix)), '_') . '_';
        if ($normalizedAllowed === '_') {
            return;
        }

        $sanitized = self::stripStringsAndComments($sql);
        if (preg_match('/^\s*(INSERT|REPLACE|UPDATE|DELETE|TRUNCATE)\b/i', $sanitized, $verbMatch) !== 1) {
            return;
        }

        $verb = strtoupper($verbMatch[1]);
        $tables = self::extractMutatedTables($verb, $sanitized);
        if ($tables === []) {
            throw new DomainException(sprintf(
                'Cross-tier DML violation in [%s]: unrecognized %s syntax cannot be verified for prefix "%s".',
                $sourceLabel,
                $verb,
                $normalizedAllowed
            ));
        }

        foreach ($tables as $targetTable) {
            self::assertTablePrefixAllowed($targetTable, $normalizedAllowed, $sourceLabel);
        }
    }

    /**
     * @return list<string>
     */
    private static function extractMutatedTables(string $verb, string $sql): array
    {
        return match ($verb) {
            'INSERT', 'REPLACE' => self::extractInsertOrReplaceTarget($sql),
            'TRUNCATE' => self::extractTruncateTarget($sql),
            'UPDATE' => self::extractUpdateTargets($sql),
            'DELETE' => self::extractDeleteTargets($sql),
            default => [],
        };
    }

    /** @return list<string> */
    private static function extractInsertOrReplaceTarget(string $sql): array
    {
        $pattern = '/^\s*(?:INSERT|REPLACE)\s+'
            . '(?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY)\s+)?'
            . '(?:(?:OR\s+(?:IGNORE|REPLACE|ABORT|FAIL|ROLLBACK)|IGNORE)\s+)?'
            . '(?:INTO\s+)?'
            . self::IDENT_REF . '/i';

        return self::matchSingleTarget($pattern, $sql);
    }

    /** @return list<string> */
    private static function extractTruncateTarget(string $sql): array
    {
        $pattern = '/^\s*TRUNCATE\s+(?:TABLE\s+)?' . self::IDENT_REF . '/i';

        return self::matchSingleTarget($pattern, $sql);
    }

    /** @return list<string> */
    private static function extractUpdateTargets(string $sql): array
    {
        $pattern = '/^\s*UPDATE\s+(?:(?:LOW_PRIORITY|IGNORE|OR\s+(?:IGNORE|REPLACE|ABORT|FAIL|ROLLBACK))\s+)*'
            . '(.+?)\s+SET\b/is';
        if (preg_match($pattern, $sql, $match) !== 1) {
            return [];
        }

        return self::extractTableReferences($match[1]);
    }

    /** @return list<string> */
    private static function extractDeleteTargets(string $sql): array
    {
        $tables = [];
        $headPattern = '/^\s*DELETE\s+(?:(?:LOW_PRIORITY|QUICK|IGNORE)\s+)*'
            . '(?:(.*?)\s+)?FROM\s+(.+?)(?:\s+(?:USING|WHERE|ORDER\s+BY|LIMIT|GROUP\s+BY)\b|$)/is';
        if (preg_match($headPattern, $sql, $match) !== 1) {
            return [];
        }

        $preFrom = trim((string) $match[1]);
        if ($preFrom !== '') {
            $tables = array_merge($tables, self::extractTableReferences($preFrom));
        }
        $tables = array_merge($tables, self::extractTableReferences($match[2]));

        if (preg_match('/\bUSING\s+(.+)/is', $sql, $usingMatch) === 1) {
            $usingParts = preg_split('/\s+(?:WHERE|ORDER\s+BY|LIMIT|GROUP\s+BY)\b/i', $usingMatch[1], 2);
            $usingClause = is_array($usingParts) ? ($usingParts[0] ?? '') : $usingMatch[1];
            $tables = array_merge($tables, self::extractTableReferences($usingClause));
        }

        return array_values(array_unique($tables));
    }

    /** @return list<string> */
    private static function matchSingleTarget(string $pattern, string $sql): array
    {
        if (preg_match($pattern, $sql, $match) !== 1) {
            return [];
        }
        $table = strtolower($match[2] ?? '');

        return $table !== '' ? [$table] : [];
    }

    /** @return list<string> */
    private static function extractTableReferences(string $clause): array
    {
        $clean = trim($clause);
        if ($clean === '') {
            return [];
        }

        $tables = [];
        if (preg_match('/^\s*\(*\s*' . self::IDENT_REF . '/i', $clean, $firstMatch) === 1) {
            $tables[] = strtolower($firstMatch[2]);
        }

        $joinPattern = '/(?:\bJOIN\s+|,\s*)\(*\s*' . self::IDENT_REF . '/i';
        if (preg_match_all($joinPattern, $clean, $allMatches) > 0) {
            foreach ($allMatches[2] as $tbl) {
                if ($tbl !== '') {
                    $tables[] = strtolower($tbl);
                }
            }
        }

        return array_values(array_unique($tables));
    }

    private static function assertTablePrefixAllowed(
        string $targetTable,
        string $normalizedAllowed,
        string $sourceLabel,
    ): void {
        $prefixes = array_values(array_unique([...self::KNOWN_TIER_PREFIXES, ...TierRegistry::prefixes()]));
        foreach ($prefixes as $candPrefix) {
            if (str_starts_with($targetTable, $candPrefix) && $candPrefix !== $normalizedAllowed) {
                throw new DomainException(sprintf(
                    'Cross-tier DML violation in [%s]: statement targets table "%s" while active tier prefix is "%s".',
                    $sourceLabel,
                    $targetTable,
                    $normalizedAllowed
                ));
            }
        }
    }

    /**
     * Replaces string literals and comments with spaces so table extraction cannot be spoofed or fooled.
     */
    private static function stripStringsAndComments(string $sql): string
    {
        $len = strlen($sql);
        $out = '';
        $i = 0;

        while ($i < $len) {
            $ch = $sql[$i];
            $next = ($i + 1 < $len) ? $sql[$i + 1] : '';
            $skipped = self::trySkipToken($sql, $i, $len, $ch, $next);
            if ($skipped !== null) {
                $out .= ' ';
                $i = $skipped;
                continue;
            }
            $out .= $ch;
            $i++;
        }

        return $out;
    }

    private static function trySkipToken(string $sql, int $pos, int $len, string $ch, string $next): ?int
    {
        $nextPos = null;
        if ($ch === '/' && $next === '*') {
            $endPos = strpos($sql, '*/', $pos + 2);
            $nextPos = $endPos === false ? $len : ($endPos + 2);
        } elseif ($ch === '-' && $next === '-') {
            $nlPos = strpos($sql, "\n", $pos + 2);
            $nextPos = $nlPos === false ? $len : ($nlPos + 1);
        } elseif ($ch === "'" || $ch === '"') {
            $nextPos = self::skipQuotedLiteral($sql, $pos, $len, $ch);
        }

        return $nextPos;
    }

    private static function skipQuotedLiteral(string $sql, int $openPos, int $len, string $quoteChar): int
    {
        $pos = $openPos + 1;
        while ($pos < $len) {
            $ch = $sql[$pos];
            $next = ($pos + 1 < $len) ? $sql[$pos + 1] : '';
            if ($ch === '\\' && $next !== '') {
                $pos += 2;
                continue;
            }
            if ($ch === $quoteChar) {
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
}
