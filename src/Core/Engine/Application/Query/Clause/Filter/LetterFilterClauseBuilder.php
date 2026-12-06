<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query\Clause\Filter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Grid\AlphabetFilterProvider;
use PDO;

/**
 * Builds SARGable collation-safe SQL WHERE clauses for DataGrid first-letter (A-Z and 0-9) filtering.
 *
 * Combines a range-indexable `utf8mb4_unicode_ci` prefix predicate (`col LIKE :_ltr_ci`) with binary
 * uppercase/lowercase UTF-8 prefix disambiguation (`col COLLATE utf8mb4_bin LIKE :_ltr_u OR ...`) so
 * MariaDB executes `type: range` on native B-Tree indexes while separating base ASCII from accented letters.
 *
 * @package App\Core\Engine\Application\Query\Clause\Filter
 */
final readonly class LetterFilterClauseBuilder
{
    public const string PARAM_LETTER_VALUE = '_letter';
    public const string PARAM_LETTER_FIELD = '_letter_field';
    public const string PARAM_WITH_LETTERS = '_with_letters';

    private AlphabetFilterProvider $alphabetProvider;

    public function __construct(
        ?AlphabetFilterProvider $alphabetProvider = null,
        private ?PDO $pdo = null,
    ) {
        $this->alphabetProvider = $alphabetProvider ?? new AlphabetFilterProvider();
    }

    /**
     * Applies first-letter filtering condition if `_letter` is present in the request filters map.
     *
     * @param array<string, string>     $requestFilters Normalized request filter map.
     * @param FilterMetadata            $filter         Active filter metadata.
     * @param array<int, FieldMetadata> $fields         Module field definitions.
     * @param array<int, string>        $conditions     Accumulated SQL WHERE conditions.
     * @param array<string, mixed>      $params         Accumulated PDO bound parameters.
     */
    public function applyLetterFilter(
        array $requestFilters,
        FilterMetadata $filter,
        array $fields,
        array &$conditions,
        array &$params
    ): void {
        $rawLetter = $requestFilters[self::PARAM_LETTER_VALUE] ?? null;
        $token = $this->alphabetProvider->normalizeLetterToken($rawLetter);
        if ($token === null) {
            return;
        }

        $rawFieldKey = $requestFilters[self::PARAM_LETTER_FIELD] ?? null;
        $targetField = $this->resolveTargetField($rawFieldKey, $filter, $fields);
        if ($targetField === null) {
            return;
        }

        $isMysql = $this->isMysqlDriver();
        if ($targetField->hasRelation() && $targetField->relationLabel !== null) {
            $this->applyRelationalLetterClause($targetField, $token, $conditions, $params, $isMysql);
            return;
        }

        $colExpr = SqlIdentifierValidator::assertValidColumnExpression($targetField->columnExpression);
        $this->appendColumnLetterCondition($colExpr, $token, $conditions, $params, $isMysql);
    }

    /**
     * Checks whether available first letters should be aggregated for the current request.
     *
     * @param array<string, string>     $requestFilters Normalized request filter map.
     * @param FilterMetadata            $filter         Active filter metadata.
     * @param array<int, FieldMetadata> $fields         Module field definitions.
     * @return bool True only when requested by the UI and an eligible letter field is active.
     */
    public function shouldComputeAvailableLetters(
        array $requestFilters,
        FilterMetadata $filter,
        array $fields
    ): bool {
        $flag = $requestFilters[self::PARAM_WITH_LETTERS] ?? '';
        if ($flag !== '1' && $flag !== 'true') {
            return false;
        }

        $rawFieldKey = $requestFilters[self::PARAM_LETTER_FIELD] ?? null;

        return $this->resolveTargetField($rawFieldKey, $filter, $fields) !== null;
    }

    /**
     * Builds SQL SELECT expressions for count and distinct first letters in a single query pass.
     *
     * @param array<string, string>     $requestFilters Normalized request filter map.
     * @param FilterMetadata            $filter         Active filter metadata.
     * @param array<int, FieldMetadata> $fields         Module field definitions.
     * @param array<string, mixed>      $params         Accumulated PDO bound parameters.
     * @param bool                      $isMysql        Whether the active PDO driver is MySQL.
     * @return array{countExpr: string, lettersExpr: string}
     */
    public function buildCountAndLettersSelect(
        array $requestFilters,
        FilterMetadata $filter,
        array $fields,
        array &$params,
        bool $isMysql = true
    ): array {
        $rawFieldKey = $requestFilters[self::PARAM_LETTER_FIELD] ?? null;
        $targetField = $this->resolveTargetField($rawFieldKey, $filter, $fields);
        if ($targetField === null) {
            return ['countExpr' => 'COUNT(*)', 'lettersExpr' => 'NULL'];
        }

        $valueExpr = $this->resolveFieldValueExpression($targetField);
        $collateSql = $isMysql ? ' COLLATE utf8mb4_bin' : '';
        $lettersExpr = sprintf(
            'GROUP_CONCAT(DISTINCT UPPER(SUBSTR(LTRIM(%s), 1, 1))%s)',
            $valueExpr,
            $collateSql
        );

        $token = $this->alphabetProvider->normalizeLetterToken($requestFilters[self::PARAM_LETTER_VALUE] ?? null);
        if ($token === null) {
            return ['countExpr' => 'COUNT(*)', 'lettersExpr' => $lettersExpr];
        }

        $letterConds = [];
        if ($targetField->hasRelation() && $targetField->relationLabel !== null) {
            $this->applyRelationalLetterClause($targetField, $token, $letterConds, $params, $isMysql, '_ltr_cnt');
        } else {
            $colExpr = SqlIdentifierValidator::assertValidColumnExpression($targetField->columnExpression);
            $this->appendColumnLetterCondition($colExpr, $token, $letterConds, $params, $isMysql, '_ltr_cnt');
        }
        $condSql = $letterConds[0] ?? '1=1';

        return [
            'countExpr'   => sprintf('COALESCE(SUM(CASE WHEN %s THEN 1 ELSE 0 END), 0)', $condSql),
            'lettersExpr' => $lettersExpr,
        ];
    }

    /**
     * Parses and deduplicates a list of comma-separated letter strings from GROUP_CONCAT.
     *
     * @param list<string|null> $rawCsvList Raw GROUP_CONCAT strings.
     * @return list<string> Unique uppercase letters.
     */
    public function extractAvailableLetters(array $rawCsvList): array
    {
        $unique = [];
        foreach ($rawCsvList as $csv) {
            if ($csv === null || $csv === '') {
                continue;
            }
            foreach (explode(',', $csv) as $part) {
                $normalized = $this->alphabetProvider->normalizeLetterToken($part);
                if ($normalized !== null) {
                    $unique[$normalized] = true;
                }
            }
        }

        return array_values(array_map('strval', array_keys($unique)));
    }

    private function resolveFieldValueExpression(FieldMetadata $field): string
    {
        if ($field->hasRelation() && $field->relationLabel !== null) {
            $relTable = SqlIdentifierValidator::assertIdentifier((string) $field->relationTable);
            $relKey   = SqlIdentifierValidator::assertIdentifier((string) $field->relationKey);
            $relExpr  = $this->buildQualifiedRelationLabelExpr('_rel_ltr_agg', (string) $field->relationLabel);
            $fkCol    = SqlIdentifierValidator::assertValidColumnExpression($field->columnExpression);

            return sprintf(
                '(SELECT %s FROM `%s` AS `_rel_ltr_agg` WHERE `_rel_ltr_agg`.`%s` = %s LIMIT 1)',
                $relExpr,
                $relTable,
                $relKey,
                $fkCol
            );
        }

        return SqlIdentifierValidator::assertValidColumnExpression($field->columnExpression);
    }

    /**
     * @param array<int, FieldMetadata> $fields
     */
    private function resolveTargetField(
        ?string $rawFieldKey,
        FilterMetadata $filter,
        array $fields
    ): ?FieldMetadata {
        if ($rawFieldKey !== null && trim($rawFieldKey) !== '') {
            $cleanKey = trim($rawFieldKey);
            foreach ($fields as $field) {
                if ($field->fieldKey === $cleanKey && $this->alphabetProvider->isFieldEligible($field)) {
                    return $field;
                }
            }
        }

        return $this->alphabetProvider->resolveActiveLetterField($filter, $fields);
    }

    /**
     * @param array<int, string>   $conditions
     * @param array<string, mixed> $params
     */
    private function appendColumnLetterCondition(
        string $colExpr,
        string $token,
        array &$conditions,
        array &$params,
        bool $isMysql = true,
        string $paramPrefix = '_ltr',
    ): void {
        if ($token === AlphabetFilterProvider::TOKEN_DIGITS) {
            $conditions[] = $isMysql
                ? sprintf(
                    "(%s >= '0' AND %s < 'A' AND %s COLLATE utf8mb4_bin >= '0' AND %s COLLATE utf8mb4_bin < ':')",
                    $colExpr,
                    $colExpr,
                    $colExpr,
                    $colExpr
                )
                : sprintf("(%s >= '0' AND %s < ':')", $colExpr, $colExpr);

            return;
        }

        $escapedUpper = SqlParameterSanitizer::escapeLikeWildcards($token);
        $escapedLower = SqlParameterSanitizer::escapeLikeWildcards(mb_strtolower($token, 'UTF-8'));
        $escapeSql = $this->resolveLikeEscapeClause($isMysql);
        $upperParam = ":{$paramPrefix}_u";
        $lowerParam = ":{$paramPrefix}_l";
        $params[$upperParam] = $escapedUpper . '%';
        $params[$lowerParam] = $escapedLower . '%';

        if (!$isMysql) {
            $conditions[] = sprintf(
                '(%s LIKE %s%s OR %s LIKE %s%s)',
                $colExpr,
                $upperParam,
                $escapeSql,
                $colExpr,
                $lowerParam,
                $escapeSql
            );

            return;
        }

        $ciParam = ":{$paramPrefix}_ci";
        $params[$ciParam] = $escapedUpper . '%';
        $conditions[] = sprintf(
            '(%s LIKE %s%s AND (%s COLLATE utf8mb4_bin LIKE %s%s OR %s COLLATE utf8mb4_bin LIKE %s%s))',
            $colExpr,
            $ciParam,
            $escapeSql,
            $colExpr,
            $upperParam,
            $escapeSql,
            $colExpr,
            $lowerParam,
            $escapeSql
        );
    }

    /**
     * @param array<int, string>   $conditions
     * @param array<string, mixed> $params
     */
    private function applyRelationalLetterClause(
        FieldMetadata $field,
        string $token,
        array &$conditions,
        array &$params,
        bool $isMysql = true,
        string $paramPrefix = '_ltr',
    ): void {
        $relTable = SqlIdentifierValidator::assertIdentifier((string) $field->relationTable);
        $relKey   = SqlIdentifierValidator::assertIdentifier((string) $field->relationKey);
        $fkCol    = SqlIdentifierValidator::assertValidColumnExpression($field->columnExpression);
        $relCol   = $this->buildQualifiedRelationLabelExpr('_rel_ltr', (string) $field->relationLabel);

        $innerConditions = [];
        $this->appendColumnLetterCondition($relCol, $token, $innerConditions, $params, $isMysql, $paramPrefix);
        $innerClause = $innerConditions[0] ?? '1=1';

        $conditions[] = sprintf(
            'EXISTS (SELECT 1 FROM `%s` AS `_rel_ltr` WHERE `_rel_ltr`.`%s` = %s AND %s)',
            $relTable,
            $relKey,
            $fkCol,
            $innerClause
        );
    }

    private function isMysqlDriver(): bool
    {
        return $this->pdo === null || (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite';
    }

    private function resolveLikeEscapeClause(bool $isMysql): string
    {
        if ($this->pdo !== null) {
            return SqlParameterSanitizer::likeEscapeClause($this->pdo);
        }

        return $isMysql ? " ESCAPE '\\\\'" : " ESCAPE '\\'";
    }

    private function buildQualifiedRelationLabelExpr(string $alias, string $rawRelationLabel): string
    {
        $cols = array_values(array_filter(array_map('trim', explode(',', $rawRelationLabel))));
        $safeCols = $cols !== []
            ? array_map(static fn(string $col): string => SqlIdentifierValidator::assertIdentifier($col), $cols)
            : [SqlIdentifierValidator::assertIdentifier($rawRelationLabel)];

        if (count($safeCols) === 1) {
            return sprintf('`%s`.`%s`', $alias, $safeCols[0]);
        }

        $concatParts = array_map(
            static fn(string $col): string => sprintf("COALESCE(`%s`.`%s`, '')", $alias, $col),
            $safeCols
        );

        return sprintf("TRIM(CONCAT_WS(' ', %s))", implode(', ', $concatParts));
    }
}
