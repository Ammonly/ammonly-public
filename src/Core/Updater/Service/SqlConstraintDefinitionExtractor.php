<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Extracts canonical same-tier `FOREIGN KEY` and named `CHECK` constraints from SQL `CREATE TABLE` bodies.
 *
 * @phpstan-type ParsedConstraint array{
 *     name: string,
 *     type: 'FOREIGN_KEY'|'CHECK',
 *     local_columns: list<string>,
 *     ref_table: string,
 *     ref_columns: list<string>,
 *     on_delete: string,
 *     on_update: string,
 *     expression: string,
 *     add_sql: string
 * }
 */
final readonly class SqlConstraintDefinitionExtractor
{
    public function __construct(private SqlQuoteScanner $scanner = new SqlQuoteScanner())
    {
    }

    /**
     * @return ParsedConstraint|null
     */
    public function tryParse(string $tableName, string $line): ?array
    {
        if (str_starts_with($line, '`')) {
            return null;
        }

        return $this->tryParseForeignKey($tableName, $line)
            ?? $this->tryParseNamedCheck($tableName, $line);
    }

    /**
     * @return ParsedConstraint|null
     */
    private function tryParseForeignKey(string $tableName, string $line): ?array
    {
        $pattern = '/^(?:CONSTRAINT\s+`?(\w+)`?\s+)?FOREIGN\s+KEY\s*\(([^)]+)\)'
            . '\s*REFERENCES\s+`?(\w+)`?\s*\(([^)]+)\)(.*)$/is';
        if (preg_match($pattern, $line, $m) !== 1) {
            return null;
        }

        $localCols = $this->extractColumnNames($m[2]);
        $refCols = $this->extractColumnNames($m[4]);
        $refTable = trim($m[3]);
        if ($localCols === [] || $refCols === [] || !$this->isSameTierReference($tableName, $refTable)) {
            return null;
        }

        $name = $m[1] !== '' ? $m[1] : ('fk_' . $tableName . '_' . $localCols[0]);
        $tail = $this->scanner->collapseWhitespaceOutsideQuotes(trim($m[5]));
        [$onDelete, $onUpdate] = self::extractReferentialActions($tail);
        $tailSql = $tail !== '' ? ' ' . $tail : '';
        $locSql = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $localCols));
        $refSql = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $refCols));

        return [
            'name'          => $name,
            'type'          => 'FOREIGN_KEY',
            'local_columns' => $localCols,
            'ref_table'     => $refTable,
            'ref_columns'   => $refCols,
            'on_delete'     => $onDelete,
            'on_update'     => $onUpdate,
            'expression'    => '',
            'add_sql'       => sprintf(
                'ALTER TABLE `%s` ADD CONSTRAINT `%s` FOREIGN KEY (%s) REFERENCES `%s` (%s)%s;',
                $tableName,
                $name,
                $locSql,
                $refTable,
                $refSql,
                $tailSql
            ),
        ];
    }

    /**
     * @return ParsedConstraint|null
     */
    private function tryParseNamedCheck(string $tableName, string $line): ?array
    {
        if (preg_match('/^CONSTRAINT\s+`?(\w+)`?\s+CHECK\s*\(/is', $line, $cm) !== 1) {
            return null;
        }
        $expr = $this->scanner->extractParenthesizedBody($line, strlen($cm[0]) - 1);
        if ($expr === null || trim($expr) === '') {
            return null;
        }
        $cleanExpr = $this->scanner->collapseWhitespaceOutsideQuotes(trim($expr));

        return [
            'name'          => $cm[1],
            'type'          => 'CHECK',
            'local_columns' => [],
            'ref_table'     => '',
            'ref_columns'   => [],
            'on_delete'     => '',
            'on_update'     => '',
            'expression'    => $cleanExpr,
            'add_sql'       => sprintf(
                'ALTER TABLE `%s` ADD CONSTRAINT `%s` CHECK (%s);',
                $tableName,
                $cm[1],
                $cleanExpr
            ),
        ];
    }

    /** @return array{0: string, 1: string} */
    public static function extractReferentialActions(string $tail): array
    {
        $actionRe = 'SET\s+NULL|SET\s+DEFAULT|NO\s+ACTION|CASCADE|RESTRICT';
        $onDel = preg_match('/\bON\s+DELETE\s+(' . $actionRe . ')\b/i', $tail, $dm) === 1 ? $dm[1] : null;
        $onUpd = preg_match('/\bON\s+UPDATE\s+(' . $actionRe . ')\b/i', $tail, $um) === 1 ? $um[1] : null;

        return [self::normalizeReferentialAction($onDel), self::normalizeReferentialAction($onUpd)];
    }

    public static function normalizeReferentialAction(?string $raw): string
    {
        $upper = strtoupper((string) preg_replace('/\s+/', ' ', trim((string) $raw)));

        return in_array($upper, ['CASCADE', 'SET NULL', 'SET DEFAULT'], true) ? $upper : 'RESTRICT';
    }

    /**
     * @return list<string>
     */
    private function extractColumnNames(string $rawList): array
    {
        $cols = [];
        foreach (explode(',', $rawList) as $token) {
            $clean = trim((string) preg_replace('/\b(ASC|DESC)\b|\(\d+\)/i', '', $token), " \t\n\r\0\x0B`");
            if ($clean !== '') {
                $cols[] = $clean;
            }
        }

        return $cols;
    }

    private function isSameTierReference(string $tableName, string $refTable): bool
    {
        $srcPfx = TierRegistry::extractTablePrefix($tableName);
        $refPfx = TierRegistry::extractTablePrefix($refTable);

        return $srcPfx !== null && $srcPfx === $refPfx;
    }
}
