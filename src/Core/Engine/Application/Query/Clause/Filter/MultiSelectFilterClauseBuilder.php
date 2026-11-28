<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query\Clause\Filter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Transformer\MultiSelectTransformer;
use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Compiles MariaDB/MySQL JSON_CONTAINS filter predicates for `multi_select` (UIType 6015) columns.
 *
 * @package App\Core\Engine\Application\Query\Clause\Filter
 */
final readonly class MultiSelectFilterClauseBuilder
{
    /**
     * Applies advanced filter operator (`eq`, `neq`, `in`, `not_in`, `contains`, `is_empty`, `is_not_empty`).
     *
     * @param array{operator: string, col: string, pKey: string, value: mixed} $operand
     * @param array<int, string>                                               $conditions
     * @param array<string, mixed>                                             $params
     */
    public function applyAdvanced(array $operand, array &$conditions, array &$params): void
    {
        $col = $operand['col'];
        $op = $operand['operator'];
        $pKey = $operand['pKey'];

        if (in_array($op, ['is_null', 'is_empty'], true)) {
            $conditions[] = sprintf('(%1$s IS NULL OR %1$s = \'\' OR %1$s = \'[]\')', $col);
            return;
        }

        if (in_array($op, ['is_not_null', 'is_not_empty'], true)) {
            $conditions[] = sprintf('(%1$s IS NOT NULL AND %1$s != \'\' AND %1$s != \'[]\')', $col);
            return;
        }

        $keys = MultiSelectTransformer::parseKeys($operand['value']);
        if ($keys === []) {
            return;
        }

        $negated = in_array($op, ['neq', 'not_equals', 'not_in', 'not in'], true);
        $this->appendJsonContainsClause($col, $keys, $pKey, $negated, $conditions, $params);
    }

    /**
     * Applies DataGrid column header filter for `multi_select` fields.
     *
     * @param array<int, string>   $conditions
     * @param array<string, mixed> $params
     */
    public function applyColumn(
        FieldMetadata $field,
        string $cleanVal,
        string $paramKey,
        array &$conditions,
        array &$params
    ): bool {
        if (!in_array($field->uitypeName, ['multi_select', '6015'], true)) {
            return false;
        }

        $keys = MultiSelectTransformer::parseKeys($cleanVal);
        if ($keys === []) {
            return true;
        }

        $safeCol = SqlIdentifierValidator::assertValidColumnExpression($field->columnExpression);
        $this->appendJsonContainsClause($safeCol, $keys, $paramKey, false, $conditions, $params);

        return true;
    }

    /**
     * @param list<string>         $keys
     * @param array<int, string>   $conditions
     * @param array<string, mixed> $params
     */
    private function appendJsonContainsClause(
        string $safeCol,
        array $keys,
        string $paramPrefix,
        bool $negated,
        array &$conditions,
        array &$params
    ): void {
        $parts = [];
        foreach ($keys as $idx => $key) {
            $pName = $paramPrefix . '_ms_' . $idx;
            $params[$pName] = (string) json_encode($key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $parts[] = $negated
                ? sprintf('(%1$s IS NULL OR NOT JSON_VALID(%1$s) OR NOT JSON_CONTAINS(%1$s, %2$s))', $safeCol, $pName)
                : sprintf('(%1$s IS NOT NULL AND JSON_VALID(%1$s) AND JSON_CONTAINS(%1$s, %2$s))', $safeCol, $pName);
        }

        $glue = $negated ? ' AND ' : ' OR ';
        $conditions[] = count($parts) === 1 ? $parts[0] : '(' . implode($glue, $parts) . ')';
    }
}
