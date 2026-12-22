<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query\Clause\Filter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * RelationalFilterClauseBuilder.
 *
 * Constructs SQL filter conditions for relational joined fields and IN-clause conditions.
 *
 * @package App\Core\Engine\Application\Query\Clause\Filter
 */
final readonly class RelationalFilterClauseBuilder
{
    public const int MAX_LIST_VALUES = 100;
    private const string LIKE_FORMAT = '%s LIKE %s';
    private const string EQUALS_FORMAT = '%s = %s';

    /**
     * Applies relation-based column search condition.
     *
     * @param FieldMetadata            $matchedField Field definition.
     * @param string                   $cleanVal     Trimmed search value.
     * @param string                   $paramKey     Parameter name prefix.
     * @param array<int, string>       $conditions   Accumulated SQL conditions.
     * @param array<string, mixed>     $params       Accumulated query parameters.
     */
    public function applyRelationColumnFilter(
        FieldMetadata $matchedField,
        string $cleanVal,
        string $paramKey,
        array &$conditions,
        array &$params,
    ): void {
        $safeCol = SqlIdentifierValidator::assertValidColumnExpression($matchedField->columnExpression);
        if (ctype_digit($cleanVal)) {
            if (in_array($matchedField->uitypeName, ['counterparty_roles', '7012'], true)) {
                $dotPos = strrpos($safeCol, '.');
                $tblPrefix = $dotPos !== false ? substr($safeCol, 0, $dotPos + 1) : '';
                $conditions[] = sprintf(
                    '(%s = %s OR %s`recipient_company_id` = %s OR %s`payer_company_id` = %s)',
                    $safeCol,
                    $paramKey,
                    $tblPrefix,
                    $paramKey . '_rec',
                    $tblPrefix,
                    $paramKey . '_pay'
                );
                $idVal = (int) $cleanVal;
                $params[$paramKey] = $idVal;
                $params[$paramKey . '_rec'] = $idVal;
                $params[$paramKey . '_pay'] = $idVal;
                return;
            }
            $conditions[] = sprintf(self::EQUALS_FORMAT, $safeCol, $paramKey);
            $params[$paramKey] = (int) $cleanVal;
            return;
        }

        $pKeyRel = $paramKey . '_rel';
        $pKeyCol = $paramKey . '_col';
        $relExpr = $this->buildRelationExpression($matchedField);

        $conditions[] = sprintf(
            '(%s LIKE %s OR %s LIKE %s)',
            $relExpr,
            $pKeyRel,
            $safeCol,
            $pKeyCol
        );
        $escapedVal = SqlParameterSanitizer::escapeLikeWildcards($cleanVal);
        $params[$pKeyRel] = '%' . $escapedVal . '%';
        $params[$pKeyCol] = '%' . $escapedVal . '%';
    }

    /**
     * Extracts normalized list of non-empty string values from string or array (bounded to MAX_LIST_VALUES).
     *
     * @param string|array<mixed> $rawVal
     * @return list<string>
     */
    public function normalizeValues(string|array $rawVal): array
    {
        if (is_array($rawVal)) {
            $items = [];
            foreach ($rawVal as $v) {
                if (is_scalar($v)) {
                    $trimmed = trim((string) $v);
                    if ($trimmed !== '') {
                        $items[] = $trimmed;
                        if (count($items) >= self::MAX_LIST_VALUES) {
                            break;
                        }
                    }
                }
            }
            return $items;
        }

        $items = array_values(array_filter(
            array_map('trim', explode(',', $rawVal)),
            static fn(string $v): bool => $v !== ''
        ));

        return array_slice($items, 0, self::MAX_LIST_VALUES);
    }

    /**
     * Applies an IN-clause filter condition for comma-separated or array values.
     *
     * @param FieldMetadata        $field      Matched field metadata.
     * @param string|array<mixed>  $cleanVal   Comma-separated values string or array of values.
     * @param string               $paramKey   Base parameter key name.
     * @param array<int, string>   $conditions Accumulated SQL conditions.
     * @param array<string, mixed> $params     Accumulated query parameters.
     */
    public function applyInFilter(
        FieldMetadata $field,
        string|array $cleanVal,
        string $paramKey,
        array &$conditions,
        array &$params,
    ): void {
        $rawVals = $this->normalizeValues($cleanVal);

        if ($rawVals === []) {
            return;
        }

        if ($this->applyRelationalInFilter($field, $rawVals, $paramKey, $conditions, $params)) {
            return;
        }

        $safeCol = SqlIdentifierValidator::assertValidColumnExpression($field->columnExpression);
        $inParams = [];
        foreach ($rawVals as $inIdx => $inVal) {
            $subKey = sprintf('%s_in_%d', $paramKey, $inIdx);
            $inParams[] = $subKey;
            $params[$subKey] = $inVal;
        }

        $conditions[] = sprintf('%s IN (%s)', $safeCol, implode(', ', $inParams));
    }

    /**
     * Applies a NOT IN-clause filter condition for comma-separated or array values.
     *
     * @param FieldMetadata        $field      Matched field metadata.
     * @param string|array<mixed>  $cleanVal   Comma-separated values string or array of values.
     * @param string               $paramKey   Base parameter key name.
     * @param array<int, string>   $conditions Accumulated SQL conditions.
     * @param array<string, mixed> $params     Accumulated query parameters.
     */
    public function applyNotInFilter(
        FieldMetadata $field,
        string|array $cleanVal,
        string $paramKey,
        array &$conditions,
        array &$params,
    ): void {
        $rawVals = $this->normalizeValues($cleanVal);

        if ($rawVals === []) {
            return;
        }

        if ($this->applyRelationalNotInFilter($field, $rawVals, $paramKey, $conditions, $params)) {
            return;
        }

        $safeCol = SqlIdentifierValidator::assertValidColumnExpression($field->columnExpression);
        $inParams = [];
        foreach ($rawVals as $inIdx => $inVal) {
            $subKey = sprintf('%s_nin_%d', $paramKey, $inIdx);
            $inParams[] = $subKey;
            $params[$subKey] = $inVal;
        }

        $conditions[] = sprintf(
            '(%s NOT IN (%s) OR %s IS NULL)',
            $safeCol,
            implode(', ', $inParams),
            $safeCol
        );
    }

    /**
     * Attempts to apply text search across relational joined columns for non-numeric IN filter values.
     *
     * @param FieldMetadata        $field      Field metadata.
     * @param list<string>         $rawVals    Normalized non-empty values.
     * @param string               $paramKey   Base parameter key name.
     * @param array<int, string>   $conditions Accumulated SQL conditions.
     * @param array<string, mixed> $params     Accumulated query parameters.
     * @return bool True if relational IN filter was applied.
     */
    public function applyRelationalInFilter(
        FieldMetadata $field,
        array $rawVals,
        string $paramKey,
        array &$conditions,
        array &$params,
    ): bool {
        if (!$field->hasRelation() || $field->relationLabel === null) {
            return false;
        }

        $boundedVals = array_slice($rawVals, 0, self::MAX_LIST_VALUES);
        foreach ($boundedVals as $v) {
            if (!ctype_digit($v)) {
                $relExpr = $this->buildRelationExpression($field);
                $orClauses = [];
                foreach ($boundedVals as $inIdx => $inVal) {
                    $subKey = sprintf('%s_in_%d', $paramKey, $inIdx);
                    $orClauses[] = sprintf(self::LIKE_FORMAT, $relExpr, $subKey);
                    $params[$subKey] = '%' . SqlParameterSanitizer::escapeLikeWildcards($inVal) . '%';
                }
                $conditions[] = '(' . implode(' OR ', $orClauses) . ')';
                return true;
            }
        }

        return false;
    }

    /**
     * Attempts to apply negative text search across relational joined columns for non-numeric NOT IN filter values.
     *
     * @param FieldMetadata        $field      Field metadata.
     * @param list<string>         $rawVals    Normalized non-empty values.
     * @param string               $paramKey   Base parameter key name.
     * @param array<int, string>   $conditions Accumulated SQL conditions.
     * @param array<string, mixed> $params     Accumulated query parameters.
     * @return bool True if relational NOT IN filter was applied.
     */
    public function applyRelationalNotInFilter(
        FieldMetadata $field,
        array $rawVals,
        string $paramKey,
        array &$conditions,
        array &$params,
    ): bool {
        if (!$field->hasRelation() || $field->relationLabel === null) {
            return false;
        }

        $boundedVals = array_slice($rawVals, 0, self::MAX_LIST_VALUES);
        foreach ($boundedVals as $v) {
            if (!ctype_digit($v)) {
                $relExpr = $this->buildRelationExpression($field);
                $safeCol = SqlIdentifierValidator::assertValidColumnExpression($field->columnExpression);
                $andClauses = [];
                foreach ($boundedVals as $inIdx => $inVal) {
                    $subKey = sprintf('%s_nin_%d', $paramKey, $inIdx);
                    $andClauses[] = sprintf('%s NOT LIKE %s', $relExpr, $subKey);
                    $params[$subKey] = '%' . SqlParameterSanitizer::escapeLikeWildcards($inVal) . '%';
                }
                $conditions[] = sprintf(
                    '(%s OR %s IS NULL)',
                    implode(' AND ', $andClauses),
                    $safeCol
                );
                return true;
            }
        }

        return false;
    }

    /**
     * Builds SQL expression for joining and formatting relation labels.
     *
     * @param FieldMetadata $field Field definition.
     * @return string SQL expression.
     */
    public function buildRelationExpression(FieldMetadata $field): string
    {
        $safeFieldKey = SqlIdentifierValidator::assertIdentifier($field->fieldKey);
        $joinAlias = 'rel_' . $safeFieldKey;
        $cols = array_values(array_filter(array_map('trim', explode(',', (string) $field->relationLabel))));
        $safeCols = array_map(
            static fn(string $col): string => SqlIdentifierValidator::assertIdentifier($col),
            $cols
        );

        if (count($safeCols) > 1) {
            $concatParts = array_map(
                static fn(string $col): string => sprintf("COALESCE(`%s`.`%s`, '')", $joinAlias, $col),
                $safeCols
            );
            return sprintf("TRIM(CONCAT_WS(' ', %s))", implode(', ', $concatParts));
        }

        $singleCol = $safeCols[0] ?? SqlIdentifierValidator::assertIdentifier((string) $field->relationLabel);
        return sprintf('`%s`.`%s`', $joinAlias, $singleCol);
    }
}
