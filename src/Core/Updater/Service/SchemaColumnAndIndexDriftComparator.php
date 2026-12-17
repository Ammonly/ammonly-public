<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Dto\SchemaDriftItemDto;

/**
 * Compares live database columns and indexes against canonical parsed SQL definitions,
 * detecting type, scalar default, comment, column-order, and index-definition drift.
 *
 * @phpstan-import-type ParsedColumn from SqlTableDefinitionParser
 * @phpstan-import-type ParsedIndex from SqlTableDefinitionParser
 * @phpstan-import-type LiveColumn from SchemaDriverIntrospector
 * @phpstan-import-type LiveIndex from SchemaDriverIntrospector
 */
final readonly class SchemaColumnAndIndexDriftComparator
{
    public function __construct(private SchemaDriverIntrospector $introspector)
    {
    }

    /**
     * @param array<string, ParsedColumn> $expectedCols
     * @return list<SchemaDriftItemDto>
     */
    public function compareTableColumns(string $tableName, array $expectedCols, string $driver): array
    {
        $liveCols = $this->introspector->fetchLiveColumns($tableName, $driver);
        $hasFullMeta = $driver !== 'sqlite'
            && array_any($liveCols, static fn(array $c): bool => $c['has_default']);
        $simOrder = array_values(array_filter(
            array_keys($liveCols),
            static fn(string $c): bool => !LegacyColumnRenameReconciler::isLegacyRenamedColumn($tableName, $c)
        ));
        $drifts = [];
        $prevCol = null;

        foreach ($expectedCols as $colName => $colDef) {
            $item = $this->compareSingleColumn(
                $tableName,
                $colDef,
                $liveCols[$colName] ?? null,
                $driver,
                $hasFullMeta,
                $prevCol,
                $simOrder
            );
            if ($item !== null) {
                $drifts[] = $item;
            }
            $prevCol = $colName;
        }

        return $drifts;
    }

    /**
     * @param ParsedColumn    $colDef
     * @param LiveColumn|null $liveCol
     * @param list<string>    $simOrder
     */
    private function compareSingleColumn(
        string $tableName,
        array $colDef,
        ?array $liveCol,
        string $driver,
        bool $hasFullMeta,
        ?string $prevCol,
        array &$simOrder,
    ): ?SchemaDriftItemDto {
        $colName = $colDef['name'];
        $raw = $colDef['raw_definition'];
        if ($liveCol === null) {
            $posSql = $hasFullMeta ? $this->buildPositionClause($prevCol) : '';
            $fixSql = sprintf('ALTER TABLE `%s` ADD COLUMN `%s` %s%s;', $tableName, $colName, $raw, $posSql);
            $simOrder = $this->placeAfterInOrder($simOrder, $colName, $prevCol);

            return new SchemaDriftItemDto(
                SchemaDriftItemDto::OP_ADD_COLUMN,
                $tableName,
                $colName,
                $raw,
                null,
                $fixSql
            );
        }

        $needsReorder = $hasFullMeta && $this->isColumnOutOfOrder($colName, $prevCol, $simOrder);
        $equivalent = $driver === 'sqlite'
            || $this->areColumnsEquivalent($tableName, $colName, $colDef, $liveCol);
        if ($equivalent && !$needsReorder) {
            return null;
        }

        $posSql = $needsReorder ? $this->buildPositionClause($prevCol) : '';
        $fixSql = sprintf('ALTER TABLE `%s` MODIFY COLUMN `%s` %s%s;', $tableName, $colName, $raw, $posSql);
        [$expLbl, $actLbl] = $this->resolveModifyDriftLabels($colDef, $liveCol, $needsReorder);
        if ($needsReorder) {
            $simOrder = $this->placeAfterInOrder($simOrder, $colName, $prevCol);
        }

        return new SchemaDriftItemDto(
            SchemaDriftItemDto::OP_MODIFY_COLUMN,
            $tableName,
            $colName,
            $expLbl,
            $actLbl,
            $fixSql
        );
    }

    /**
     * @param array<string, ParsedIndex> $expectedIndexes
     * @return list<SchemaDriftItemDto>
     */
    public function compareTableIndexes(string $tableName, array $expectedIndexes, string $driver): array
    {
        $liveIndexes = $this->introspector->fetchLiveIndexes($tableName, $driver);
        $drifts = [];
        $addedOrRebuilt = false;

        foreach ($expectedIndexes as $idxName => $idxDef) {
            $liveIdx = $liveIndexes[$idxName] ?? null;
            $item = $this->compareSingleIndex($tableName, $idxName, $idxDef, $liveIdx, $driver);
            if ($item !== null) {
                $drifts[] = $item;
                $addedOrRebuilt = true;
            }
        }

        if ($driver !== 'sqlite') {
            array_push(
                $drifts,
                ...$this->buildTrailingSharedIndexDrifts($tableName, $liveIndexes, $addedOrRebuilt)
            );
        }

        return $drifts;
    }

    /**
     * @param ParsedIndex    $idxDef
     * @param LiveIndex|null $liveIdx
     */
    private function compareSingleIndex(
        string $tableName,
        string $idxName,
        array $idxDef,
        ?array $liveIdx,
        string $driver,
    ): ?SchemaDriftItemDto {
        if ($liveIdx === null) {
            return new SchemaDriftItemDto(
                SchemaDriftItemDto::OP_ADD_INDEX,
                $tableName,
                $idxName,
                implode(',', $idxDef['columns']),
                null,
                $idxDef['add_sql']
            );
        }
        $expFt = (bool) ($idxDef['fulltext'] ?? false);
        $ftDiffer = isset($liveIdx['fulltext']) && ((bool) $liveIdx['fulltext']) !== $expFt;
        $colsDiffer = $driver !== 'sqlite' && $liveIdx['columns'] !== []
            && ($liveIdx['unique'] !== $idxDef['unique'] || $ftDiffer || $liveIdx['columns'] !== $idxDef['columns']);
        if (!$colsDiffer) {
            return null;
        }
        $quoted = array_map(static fn(string $c): string => '`' . $c . '`', $idxDef['columns']);
        $kw = 'ADD INDEX';
        if ($expFt) {
            $kw = 'ADD FULLTEXT INDEX';
        } elseif ($idxDef['unique']) {
            $kw = 'ADD UNIQUE INDEX';
        }
        $fixSql = sprintf(
            'ALTER TABLE `%s` DROP INDEX `%s`, %s `%s` (%s);',
            $tableName, $idxName, $kw, $idxName, implode(', ', $quoted)
        );

        return new SchemaDriftItemDto(
            SchemaDriftItemDto::OP_ADD_INDEX,
            $tableName,
            $idxName,
            implode(',', $idxDef['columns']),
            implode(',', $liveIdx['columns']),
            $fixSql
        );
    }

    /**
     * @param array<string, LiveIndex> $liveIndexes
     * @return list<SchemaDriftItemDto>
     */
    private function buildTrailingSharedIndexDrifts(
        string $tableName,
        array $liveIndexes,
        bool $addedOrRebuilt,
    ): array {
        $drifts = [];
        foreach ($liveIndexes as $liveName => $liveIdx) {
            $isSharedIdx = str_ends_with($liveName, '_shared') && $liveIdx['columns'] === ['is_shared'];
            $maxOtherOrder = $isSharedIdx ? $this->maxOtherIndexOrder($liveIndexes, $liveName) : -1;
            if (!$isSharedIdx || (!$addedOrRebuilt && $liveIdx['order'] >= $maxOtherOrder)) {
                continue;
            }
            $fixSql = sprintf(
                'ALTER TABLE `%s` DROP INDEX `%s`, ADD INDEX `%s` (`is_shared`);',
                $tableName,
                $liveName,
                $liveName
            );
            $drifts[] = new SchemaDriftItemDto(
                SchemaDriftItemDto::OP_ADD_INDEX,
                $tableName,
                $liveName,
                'is_shared (trailing)',
                'is_shared (preceding)',
                $fixSql
            );
        }

        return $drifts;
    }

    /** @param array<string, LiveIndex> $liveIndexes */
    private function maxOtherIndexOrder(array $liveIndexes, string $excludeName): int
    {
        $maxOrder = -1;
        foreach ($liveIndexes as $otherName => $otherIdx) {
            if ($otherName !== $excludeName && !$this->isDynamicallyManagedPostDdlIndex($otherName)) {
                $maxOrder = max($maxOrder, $otherIdx['order']);
            }
        }

        return $maxOrder;
    }

    private function isDynamicallyManagedPostDdlIndex(string $indexName): bool
    {
        return preg_match('/^idx_(?:scope|ftall|srch|ft)_/', $indexName) === 1;
    }

    private function buildPositionClause(?string $prevCol): string
    {
        return $prevCol !== null ? " AFTER `{$prevCol}`" : ' FIRST';
    }

    /** @param list<string> $order */
    private function isColumnOutOfOrder(string $colName, ?string $prevCol, array $order): bool
    {
        $curIdx = array_search($colName, $order, true);
        $prevIdx = $prevCol !== null ? array_search($prevCol, $order, true) : -1;

        return $curIdx !== false && $prevIdx !== false && $curIdx !== $prevIdx + 1;
    }

    /**
     * @param list<string> $order
     * @return list<string>
     */
    private function placeAfterInOrder(array $order, string $colName, ?string $prevCol): array
    {
        $without = array_values(array_filter($order, static fn(string $c): bool => $c !== $colName));
        if ($prevCol === null) {
            return [$colName, ...$without];
        }
        $prevIdx = array_search($prevCol, $without, true);
        if ($prevIdx === false) {
            $without[] = $colName;

            return $without;
        }
        array_splice($without, $prevIdx + 1, 0, [$colName]);

        return $without;
    }

    /**
     * @param ParsedColumn $colDef
     * @param LiveColumn   $liveCol
     */
    private function areColumnsEquivalent(string $tableName, string $colName, array $colDef, array $liveCol): bool
    {
        $typesEquivalent = $liveCol['normalized_type'] === $colDef['normalized_type']
            || $this->areJsonColumnTypesEquivalent($tableName, $colName, $colDef, $liveCol['normalized_type']);
        $expectedComment = $this->extractDeclaredColumnComment($colDef['raw_definition']);
        $commentOk = $expectedComment === null || $liveCol['comment'] === $expectedComment;
        $defaultOk = !$liveCol['has_default']
            || $this->isDeclaredDefaultEquivalent($colDef['raw_definition'], $liveCol['default']);

        return $typesEquivalent && $commentOk && $defaultOk;
    }

    /** @param ParsedColumn $colDef */
    private function areJsonColumnTypesEquivalent(
        string $tableName,
        string $colName,
        array $colDef,
        string $liveType,
    ): bool {
        $expectedIsJson = $colDef['normalized_type'] === 'JSON' || (
            $colDef['normalized_type'] === 'LONGTEXT'
            && preg_match('/\bjson_valid\s*\(/i', $colDef['raw_definition']) === 1
        );

        return $expectedIsJson && (
            $liveType === 'JSON'
            || ($liveType === 'LONGTEXT' && $this->introspector->hasLiveJsonValidConstraint($tableName, $colName))
        );
    }

    private function isDeclaredDefaultEquivalent(string $rawDefinition, ?string $liveDefault): bool
    {
        $withoutComment = (string) preg_replace("/\bCOMMENT\s+'(?:\\\\.|''|[^'])*'/is", '', $rawDefinition);
        $pattern = "/(?:'(?:\\\\.|''|[^'])*'|\"(?:\\\\.|\"\"|[^\"])*\")(*SKIP)(*FAIL)"
            . "|\bDEFAULT\s+('(?:\\\\.|''|[^'])*'|NULL|CURRENT_TIMESTAMP(?:\(\d*\))?|-?\d+(?:\.\d+)?)/is";
        if (preg_match($pattern, $withoutComment, $m) !== 1) {
            return true;
        }
        $rawToken = $m[1];
        $upper = strtoupper($rawToken);
        if (str_starts_with($upper, 'CURRENT_TIMESTAMP')) {
            return true;
        }

        return match (true) {
            $upper === 'NULL'    => $liveDefault === null || strtoupper($liveDefault) === 'NULL',
            $rawToken[0] === "'" => $liveDefault !== null
                && $liveDefault === $this->unescapeSqlLiteral(substr($rawToken, 1, -1)),
            default              => $this->isNumericDefaultEquivalent($rawToken, $liveDefault),
        };
    }

    private function isNumericDefaultEquivalent(string $rawToken, ?string $liveDefault): bool
    {
        if ($liveDefault === null || !is_numeric($liveDefault)) {
            return false;
        }
        if (str_contains($rawToken, '.') || str_contains($liveDefault, '.')) {
            return $liveDefault === $rawToken
                || (!str_contains($rawToken, '.') && (float) $liveDefault === (float) $rawToken);
        }

        return (int) $liveDefault === (int) $rawToken;
    }

    /**
     * @param ParsedColumn $colDef
     * @param LiveColumn   $liveCol
     * @return array{0: string, 1: string}
     */
    private function resolveModifyDriftLabels(array $colDef, array $liveCol, bool $needsReorder): array
    {
        $expComment = $this->extractDeclaredColumnComment($colDef['raw_definition']);
        if ($expComment !== null && $liveCol['comment'] !== $expComment
            && $liveCol['normalized_type'] === $colDef['normalized_type']
        ) {
            return [
                $colDef['normalized_type'] . " COMMENT '{$expComment}'",
                $liveCol['normalized_type'] . " COMMENT '{$liveCol['comment']}'",
            ];
        }
        if ($needsReorder && $liveCol['normalized_type'] === $colDef['normalized_type']) {
            return [$colDef['normalized_type'] . ' (canonical order)', $liveCol['normalized_type'] . ' (out of order)'];
        }

        return [$colDef['normalized_type'], $liveCol['normalized_type']];
    }

    private function extractDeclaredColumnComment(string $rawDefinition): ?string
    {
        $pattern = "/(?:'(?:\\\\.|''|[^'])*'|\"(?:\\\\.|\"\"|[^\"])*\")(*SKIP)(*FAIL)"
            . "|\bCOMMENT\s+'((?:\\\\.|''|[^'])*)'/is";
        if (preg_match($pattern, $rawDefinition, $m) !== 1) {
            return null;
        }

        return $this->unescapeSqlLiteral($m[1]);
    }

    private function unescapeSqlLiteral(string $escaped): string
    {
        return strtr($escaped, [
            "''" => "'", "\\'" => "'", '\\"' => '"', '\\\\' => '\\', '\\n' => "\n", '\\r' => "\r", '\\t' => "\t",
        ]);
    }
}
