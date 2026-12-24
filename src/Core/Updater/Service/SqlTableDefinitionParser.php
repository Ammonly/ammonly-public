<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Parses canonical CREATE TABLE and CREATE TABLE ... LIKE statements from base SQL DDL files.
 *
 * @phpstan-import-type ParsedConstraint from SqlConstraintDefinitionExtractor
 * @phpstan-type ParsedColumn array{name: string, raw_definition: string, normalized_type: string, nullable: bool}
 * @phpstan-type ParsedIndex array{name: string, unique: bool, fulltext?: bool, columns: list<string>, add_sql: string}
 * @phpstan-type ParsedTable array{
 *     table_name: string, create_sql: string, columns: array<string, ParsedColumn>,
 *     indexes: array<string, ParsedIndex>, constraints?: array<string, ParsedConstraint>
 * }
 */
final class SqlTableDefinitionParser
{
    private const string PREFIX_PLACEHOLDER = '{prefix}';

    public function __construct(
        private readonly SqlQuoteScanner $scanner = new SqlQuoteScanner(),
        private readonly ?string $projectRoot = null,
    ) {
    }

    /**
     * @param list<string> $sqlFilePaths
     * @return array<string, ParsedTable>
     */
    public function parseFiles(array $sqlFilePaths): array
    {
        $allStatements = [];
        foreach ($sqlFilePaths as $filePath) {
            if (is_file($filePath) && is_readable($filePath)) {
                $cleaned = $this->scanner->stripComments((string) file_get_contents($filePath));
                array_push($allStatements, ...$this->scanner->splitTopLevel($cleaned, ';'));
            }
        }

        return $this->parseStatements($allStatements, []);
    }

    /**
     * @param array<string, ParsedTable> $tables
     * @return array<string, ParsedTable>
     */
    public function parseSql(string $sql, array $tables = []): array
    {
        return $this->parseStatements($this->scanner->splitTopLevel($this->scanner->stripComments($sql), ';'), $tables);
    }

    /** Normalizes a SQL column data type string for cross-version MySQL 8, MariaDB, and SQLite comparison. */
    public function normalizeColumnType(string $rawType): string
    {
        $normalized = $this->scanner->normalizeTypeOutsideQuotes(trim($rawType));
        $isUnsigned = false;
        $withoutModifiers = (string) preg_replace_callback(
            "/'(?:\\\\.|''|[^'])*'|\"(?:\\\\.|\"\"|[^\"])*\"|\b(UNSIGNED|ZEROFILL)\b/",
            static function (array $m) use (&$isUnsigned): string {
                if (isset($m[1])) {
                    if ($m[1] === 'UNSIGNED') {
                        $isUnsigned = true;
                    }
                    return '';
                }
                return $m[0];
            },
            $normalized
        );

        $baseType = $this->scanner->normalizeTypeOutsideQuotes(trim($withoutModifiers));
        $normalizedBase = (string) preg_replace(
            '/^(TINYINT|SMALLINT|MEDIUMINT|INT|INTEGER|BIGINT)\(\d+\)$/',
            '$1',
            $baseType
        );
        if ($normalizedBase === 'INTEGER') {
            $normalizedBase = 'INT';
        }

        return $isUnsigned ? $normalizedBase . ' UNSIGNED' : $normalizedBase;
    }

    /**
     * @param list<string> $statements
     * @param array<string, ParsedTable> $tables
     * @return array<string, ParsedTable>
     */
    private function parseStatements(array $statements, array $tables): array
    {
        foreach ($statements as $stmt) {
            $tables = $this->parseFullCreateStatement($stmt, $tables);
        }
        foreach ($statements as $stmt) {
            $tables = $this->parseLikeCreateStatement($stmt, $tables);
        }

        return $tables;
    }

    /**
     * @param array<string, ParsedTable> $tables
     * @return array<string, ParsedTable>
     */
    private function parseFullCreateStatement(string $stmt, array $tables): array
    {
        if (!preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([\w{}]+)`?\s*\(/is', $stmt, $m)) {
            return $tables;
        }

        $rawTableName = $m[1];
        $body = $this->scanner->extractParenthesizedBody($stmt, strlen($m[0]) - 1);
        if ($body === null) {
            return $tables;
        }

        $createSql = rtrim(trim($stmt), ';') . ';';
        if (!preg_match('/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS/i', $createSql)) {
            $createSql = (string) preg_replace('/^CREATE\s+TABLE\s+/i', 'CREATE TABLE IF NOT EXISTS ', $createSql, 1);
        }

        $prefixes = str_contains($rawTableName, self::PREFIX_PLACEHOLDER)
            ? TierRegistry::prefixes($this->projectRoot)
            : [''];
        foreach ($prefixes as $prefix) {
            $tableName = $prefix !== '' ? str_replace(self::PREFIX_PLACEHOLDER, $prefix, $rawTableName) : $rawTableName;
            $tableBody = $prefix !== '' ? str_replace(self::PREFIX_PLACEHOLDER, $prefix, $body) : $body;
            $tableCreateSql = $prefix !== '' ? str_replace(self::PREFIX_PLACEHOLDER, $prefix, $createSql) : $createSql;
            $parsedBody = $this->parseTableBody($tableName, $tableBody);
            $tables[$tableName] = [
                'table_name'  => $tableName,
                'create_sql'  => $tableCreateSql,
                'columns'     => $parsedBody['columns'],
                'indexes'     => $parsedBody['indexes'],
                'constraints' => $parsedBody['constraints'],
            ];
        }

        return $tables;
    }

    /**
     * @param array<string, ParsedTable> $tables
     * @return array<string, ParsedTable>
     */
    private function parseLikeCreateStatement(string $stmt, array $tables): array
    {
        $pattern = '/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?\s+LIKE\s+`?(\w+)`?\s*$/is';
        if (!preg_match($pattern, trim($stmt), $m)) {
            return $tables;
        }

        [$targetTable, $sourceTable] = [$m[1], $m[2]];
        if (!isset($tables[$sourceTable])) {
            return $tables;
        }

        $src = $tables[$sourceTable];
        $clonedIndexes = [];
        foreach ($src['indexes'] as $idxName => $idxData) {
            $idxData['add_sql'] = str_replace(
                '`' . $sourceTable . '`',
                '`' . $targetTable . '`',
                $idxData['add_sql']
            );
            $clonedIndexes[$idxName] = $idxData;
        }

        $tables[$targetTable] = [
            'table_name'  => $targetTable,
            'create_sql'  => sprintf('CREATE TABLE IF NOT EXISTS `%s` LIKE `%s`;', $targetTable, $sourceTable),
            'columns'     => $src['columns'],
            'indexes'     => $clonedIndexes,
            'constraints' => [],
        ];

        return $tables;
    }

    /**
     * @return array{
     *     columns: array<string, ParsedColumn>,
     *     indexes: array<string, ParsedIndex>,
     *     constraints: array<string, ParsedConstraint>
     * }
     */
    private function parseTableBody(string $tableName, string $body): array
    {
        [$columns, $indexes, $constraints, $pkColumns] = [[], [], [], []];
        $constraintExtractor = new SqlConstraintDefinitionExtractor($this->scanner);

        foreach ($this->scanner->splitTopLevel($body, ',') as $item) {
            $trimmed = trim($item);
            if ($trimmed === '') {
                continue;
            }
            if (preg_match('/^PRIMARY\s+KEY\s*\(([^)]+)\)/i', $trimmed, $pm) === 1) {
                array_push($pkColumns, ...$this->parseIndexColumnSpecs($pm[1])[0]);
                continue;
            }
            $this->classifyTableBodyItem($tableName, $trimmed, $constraintExtractor, $columns, $indexes, $constraints);
        }
        foreach ($pkColumns as $pkCol) {
            if (isset($columns[$pkCol])) {
                $columns[$pkCol]['nullable'] = false;
            }
        }

        return ['columns' => $columns, 'indexes' => $indexes, 'constraints' => $constraints];
    }

    /**
     * @param array<string, ParsedColumn>     $columns
     * @param array<string, ParsedIndex>      $indexes
     * @param array<string, ParsedConstraint> $constraints
     */
    private function classifyTableBodyItem(
        string $tableName,
        string $trimmed,
        SqlConstraintDefinitionExtractor $constraintExtractor,
        array &$columns,
        array &$indexes,
        array &$constraints,
    ): void {
        $indexDef = $this->tryParseIndexDefinition($tableName, $trimmed);
        if ($indexDef !== null) {
            if ($indexDef['name'] !== '') {
                $indexes[$indexDef['name']] = $indexDef;
            }
            return;
        }

        $constraintDef = $constraintExtractor->tryParse($tableName, $trimmed);
        if ($constraintDef !== null) {
            if ($constraintDef['name'] !== '') {
                $constraints[$constraintDef['name']] = $constraintDef;
            }
            return;
        }

        if (!$this->isConstraintOrSpecialKey($trimmed)) {
            $columnDef = $this->tryParseColumnDefinition($trimmed);
            if ($columnDef !== null) {
                $columns[$columnDef['name']] = $columnDef;
            }
        }
    }

    private function isConstraintOrSpecialKey(string $line): bool
    {
        $specialKeyPattern = '/^(PRIMARY\s+KEY|CONSTRAINT\b|FOREIGN\s+KEY|CHECK\s*\('
            . '|FULLTEXT\b|SPATIAL\b|VECTOR\s+(?:INDEX|KEY)\b|PERIOD\s+FOR\b)/i';

        return preg_match($specialKeyPattern, $line) === 1;
    }

    /**
     * @return ParsedIndex|null
     */
    private function tryParseIndexDefinition(string $tableName, string $line): ?array
    {
        $header = str_starts_with($line, '`') ? null : $this->matchIndexHeader($line);
        if ($header === null) {
            return null;
        }

        [$isUnique, $isFulltext, $explicitName, $rawColList] = $header;
        [$cols, $sqlSpecs] = $rawColList !== null ? $this->parseIndexColumnSpecs($rawColList) : [[], []];
        if ($cols === []) {
            return ['name' => '', 'unique' => $isUnique, 'fulltext' => $isFulltext, 'columns' => [], 'add_sql' => ''];
        }

        $indexName = $explicitName !== '' ? $explicitName : $cols[0];
        $quotedCols = implode(', ', $sqlSpecs);
        $keyword = 'ADD INDEX';
        if ($isFulltext) {
            $keyword = 'ADD FULLTEXT INDEX';
        } elseif ($isUnique) {
            $keyword = 'ADD UNIQUE INDEX';
        }

        return [
            'name'     => $indexName,
            'unique'   => $isUnique,
            'fulltext' => $isFulltext,
            'columns'  => $cols,
            'add_sql'  => sprintf('ALTER TABLE `%s` %s `%s` (%s);', $tableName, $keyword, $indexName, $quotedCols),
        ];
    }

    /** @return array{0: bool, 1: bool, 2: string, 3: ?string}|null */
    private function matchIndexHeader(string $line): ?array
    {
        $constraintName = '';
        $offset = 0;
        if (preg_match('/^CONSTRAINT\s+`?(\w+)`?\s+/is', $line, $cm) === 1) {
            $constraintName = $cm[1];
            $offset = strlen($cm[0]);
        }

        $rest = substr($line, $offset);
        if (preg_match('/^UNIQUE(?:\s+(?:KEY|INDEX))?(?:\s+`?(\w+)`?)?\s*\(/is', $rest, $m, PREG_UNMATCHED_AS_NULL)) {
            $body = $this->scanner->extractParenthesizedBody($line, $offset + strlen($m[0]) - 1);

            return [true, false, $m[1] ?? $constraintName, $body];
        }

        $matched = null;
        $ftPattern = '/^FULLTEXT(?:\s+(?:KEY|INDEX))?(?:\s+`?(\w+)`?)?\s*\(/is';
        $normalPattern = '/^(?:KEY|INDEX)(?:\s+`?(\w+)`?)?\s*\(/is';
        if ($offset === 0 && preg_match($ftPattern, $line, $m, PREG_UNMATCHED_AS_NULL)) {
            $matched = [false, true, $m[1] ?? '', $this->scanner->extractParenthesizedBody($line, strlen($m[0]) - 1)];
        } elseif ($offset === 0 && preg_match($normalPattern, $line, $m, PREG_UNMATCHED_AS_NULL)) {
            $matched = [false, false, $m[1] ?? '', $this->scanner->extractParenthesizedBody($line, strlen($m[0]) - 1)];
        }

        return $matched;
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private function parseIndexColumnSpecs(string $rawColList): array
    {
        $cols = [];
        $specs = [];
        foreach (explode(',', $rawColList) as $rawCol) {
            $dir = preg_match('/\bDESC\b\s*$/i', trim($rawCol)) === 1 ? ' DESC' : '';
            $colToken = trim((string) preg_replace('/\b(ASC|DESC)\b/i', '', $rawCol));
            $prefixLen = preg_match('/\((\d+)\)\s*$/', $colToken, $lm) === 1 ? '(' . $lm[1] . ')' : '';
            $colName = trim((string) preg_replace('/\(\d+\)\s*$/', '', $colToken), " \t\n\r\0\x0B`");
            if ($colName !== '') {
                $cols[] = $colName;
                $specs[] = '`' . $colName . '`' . $prefixLen . $dir;
            }
        }

        return [$cols, $specs];
    }

    /**
     * @return ParsedColumn|null
     */
    private function tryParseColumnDefinition(string $line): ?array
    {
        $isQuotedIdent = str_starts_with($line, '`');
        $pattern = $isQuotedIdent ? '/^`(\w+)`\s+(.+)$/s' : '/^(\w+)\s+(.+)$/s';
        if (!preg_match($pattern, $line, $m)) {
            return null;
        }

        $colName = $m[1];
        if (!$isQuotedIdent && in_array(strtoupper($colName), ['UNIQUE', 'INDEX', 'KEY'], true)) {
            return null;
        }

        $rawDef = $this->scanner->collapseWhitespaceOutsideQuotes(trim($m[2]));
        $unquotedDef = (string) preg_replace("/'(?:\\\\.|''|[^'])*'|\"(?:\\\\.|\"\"|[^\"])*\"/", "''", $rawDef);
        $nullable = preg_match('/\b(?:NOT\s+NULL|PRIMARY\s+KEY)\b/i', $unquotedDef) !== 1;
        $typeToken = $this->extractLeadingDataType($rawDef);

        return [
            'name' => $colName,
            'raw_definition' => $rawDef,
            'normalized_type' => $this->normalizeColumnType($typeToken),
            'nullable' => $nullable,
        ];
    }

    private function extractLeadingDataType(string $rawDef): string
    {
        if (!preg_match('/^(\w+)/', $rawDef, $m)) {
            return $rawDef;
        }

        $pos = strlen($m[1]);
        $afterWord = ltrim(substr($rawDef, $pos));
        if ($afterWord !== '' && $afterWord[0] === '(') {
            $openPos = strlen($rawDef) - strlen($afterWord);
            $inner = $this->scanner->extractParenthesizedBody($rawDef, $openPos);
            if ($inner !== null) {
                $pos = $openPos + strlen($inner) + 2;
            }
        }

        $tail = substr($rawDef, $pos);
        if (preg_match('/^(\s+(?:UNSIGNED|ZEROFILL))+/i', $tail, $modMatch)) {
            $pos += strlen($modMatch[0]);
        }

        return trim(substr($rawDef, 0, $pos));
    }
}
