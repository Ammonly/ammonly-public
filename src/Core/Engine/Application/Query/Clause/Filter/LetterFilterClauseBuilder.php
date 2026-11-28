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

/**
 * Builds collation-safe SQL WHERE clauses for DataGrid first-letter (A-Z and 0-9) filtering.
 *
 * Uses binary UTF-8 prefix matching on uppercased values (`UPPER(LTRIM(col)) COLLATE utf8mb4_bin LIKE :prefix`)
 * so accented/diacritic letters are distinguished accurately from base ASCII letters
 * despite the underlying table's accent-insensitive `utf8mb4_unicode_ci` collation.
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

        if ($targetField->hasRelation() && $targetField->relationLabel !== null) {
            $this->applyRelationalLetterClause($targetField, $token, $conditions, $params);
            return;
        }

        $colExpr = SqlIdentifierValidator::assertValidColumnExpression($targetField->columnExpression);
        $this->appendColumnLetterCondition($colExpr, $token, $conditions, $params);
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
            $this->applyRelationalLetterClause($targetField, $token, $letterConds, $params, $isMysql);
        } else {
            $colExpr = SqlIdentifierValidator::assertValidColumnExpression($targetField->columnExpression);
            $this->appendColumnLetterCondition($colExpr, $token, $letterConds, $params, $isMysql);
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
        bool $isMysql = true
    ): void {
        if ($token === AlphabetFilterProvider::TOKEN_DIGITS) {
            $conditions[] = sprintf(
                'SUBSTR(LTRIM(%s), 1, 1) BETWEEN :_letter_digit_min AND :_letter_digit_max',
                $colExpr
            );
            $params[':_letter_digit_min'] = '0';
            $params[':_letter_digit_max'] = '9';
            return;
        }

        $collateSql = $isMysql ? ' COLLATE utf8mb4_bin' : '';
        $conditions[] = sprintf(
            'UPPER(LTRIM(%s))%s LIKE :_letter_filter_prefix',
            $colExpr,
            $collateSql
        );
        $params[':_letter_filter_prefix'] = SqlParameterSanitizer::escapeLikeWildcards($token) . '%';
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
        bool $isMysql = true
    ): void {
        $relTable = SqlIdentifierValidator::assertIdentifier((string) $field->relationTable);
        $relKey   = SqlIdentifierValidator::assertIdentifier((string) $field->relationKey);
        $fkCol    = SqlIdentifierValidator::assertValidColumnExpression($field->columnExpression);
        $relCol   = $this->buildQualifiedRelationLabelExpr('_rel_ltr', (string) $field->relationLabel);

        $innerConditions = [];
        $this->appendColumnLetterCondition($relCol, $token, $innerConditions, $params, $isMysql);
        $innerClause = $innerConditions[0] ?? '1=1';

        $conditions[] = sprintf(
            'EXISTS (SELECT 1 FROM `%s` AS `_rel_ltr` WHERE `_rel_ltr`.`%s` = %s AND %s)',
            $relTable,
            $relKey,
            $fkCol,
            $innerClause
        );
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
