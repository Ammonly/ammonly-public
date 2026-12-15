<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query\Clause\Filter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Application\Service\RelationMmBadgesBatchEnricher;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Compiles indexed `EXISTS` / `NOT EXISTS` M:M pivot subqueries for `UIType 7010` (`relation_mm_badges`)
 * across both DataGrid multi-select header filters and advanced filter rules.
 *
 * @package App\Core\Engine\Application\Query\Clause\Filter
 */
final readonly class RelationMmBadgesFilterClauseBuilder
{
    private const int MAX_VALUES = 100;
    private const string SQL_EXISTS = 'EXISTS';
    private const string SQL_NOT_EXISTS = 'NOT EXISTS';

    /**
     * Applies DataGrid column header filter (comma-separated entity IDs or text search) for `7010` fields.
     *
     * @param array<int, string>   $conditions
     * @param array<string, mixed> $params
     */
    public function applyColumn(
        FieldMetadata $field,
        string $cleanVal,
        string $paramKey,
        ModuleMetadata $module,
        array &$conditions,
        array &$params,
    ): bool {
        if (!$field->isRelationMmBadges()) {
            return false;
        }
        $spec = $this->resolveModuleScopedSpec($field, $module);
        if ($spec !== null) {
            if ($cleanVal === '__null__') {
                $conditions[] = $this->buildUnaryPivotSubquery(self::SQL_NOT_EXISTS, $spec, $module);
            } else {
                $tokens = $this->splitValues($cleanVal);
                if ($tokens !== []) {
                    $this->appendPivotMatchSubquery(
                        self::SQL_EXISTS, $spec, $module, $tokens, $paramKey, $conditions, $params
                    );
                }
            }
        }

        return true;
    }

    /**
     * Applies advanced filter rule (`in`, `not_in`, `equals`, `not_equals`, `contains`, `is_empty`, `is_not_empty`).
     *
     * @param array{operator: string, pKey: string, value: mixed} $operand
     * @param array<int, string>                                  $conditions
     * @param array<string, mixed>                                $params
     */
    public function applyAdvanced(
        array $operand,
        FieldMetadata $field,
        ModuleMetadata $module,
        array &$conditions,
        array &$params,
    ): void {
        $spec = $this->resolveModuleScopedSpec($field, $module);
        if ($spec === null) {
            return;
        }

        $op = strtolower(trim($operand['operator']));
        if (in_array($op, ['is_null', 'is_empty', 'is_false'], true)) {
            $conditions[] = $this->buildUnaryPivotSubquery(self::SQL_NOT_EXISTS, $spec, $module);
            return;
        }
        if (in_array($op, ['is_not_null', 'is_not_empty', 'is_true'], true)) {
            $conditions[] = $this->buildUnaryPivotSubquery(self::SQL_EXISTS, $spec, $module);
            return;
        }

        $tokens = $this->splitValues($operand['value']);
        if ($tokens !== []) {
            $existsKeyword = in_array($op, ['not_in', 'not in', 'not_equals', 'neq'], true)
                ? self::SQL_NOT_EXISTS
                : self::SQL_EXISTS;
            $this->appendPivotMatchSubquery(
                $existsKeyword, $spec, $module, $tokens, $operand['pKey'], $conditions, $params
            );
        }
    }

    /**
     * @return array{
     *     pivot_table: string,
     *     source_fk: string,
     *     target_fk: string,
     *     target_table: string,
     *     target_key: string,
     *     target_label: string,
     *     target_module: string
     * }|null
     */
    private function resolveModuleScopedSpec(FieldMetadata $field, ModuleMetadata $module): ?array
    {
        $prefix = TierRegistry::extractTablePrefix(strtolower($module->tableName));

        return RelationMmBadgesBatchEnricher::resolvePivotSpec($field, $prefix);
    }

    /**
     * @param array<string, string> $spec
     */
    private function buildUnaryPivotSubquery(string $existsOp, array $spec, ModuleMetadata $module): string
    {
        $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $safePk = SqlIdentifierValidator::assertIdentifier($module->primaryKey !== '' ? $module->primaryKey : 'id');
        $pivotSql = SqlIdentifierValidator::quote($spec['pivot_table']);
        $targetSql = SqlIdentifierValidator::quote($spec['target_table']);
        $srcFkSql = SqlIdentifierValidator::quote($spec['source_fk']);
        $tgtFkSql = SqlIdentifierValidator::quote($spec['target_fk']);
        $tgtKeySql = SqlIdentifierValidator::quote($spec['target_key']);

        return sprintf(
            '%s (SELECT 1 FROM %s `_mm_rel` INNER JOIN %s `_mm_tgt` ON `_mm_tgt`.%s = `_mm_rel`.%s '
            . 'WHERE `_mm_rel`.%s = `%s`.`%s` AND `_mm_tgt`.`special_access` = 1)',
            $existsOp,
            $pivotSql,
            $targetSql,
            $tgtKeySql,
            $tgtFkSql,
            $srcFkSql,
            $safeAlias,
            $safePk
        );
    }

    /**
     * @param array<string, string> $spec
     * @param list<string>          $tokens
     * @param array<int, string>    $conditions
     * @param array<string, mixed>  $params
     */
    private function appendPivotMatchSubquery(
        string $existsOp,
        array $spec,
        ModuleMetadata $module,
        array $tokens,
        string $paramKey,
        array &$conditions,
        array &$params,
    ): void {
        $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $safePk = SqlIdentifierValidator::assertIdentifier($module->primaryKey !== '' ? $module->primaryKey : 'id');
        $pivotSql = SqlIdentifierValidator::quote($spec['pivot_table']);
        $targetSql = SqlIdentifierValidator::quote($spec['target_table']);
        $srcFkSql = SqlIdentifierValidator::quote($spec['source_fk']);
        $tgtFkSql = SqlIdentifierValidator::quote($spec['target_fk']);
        $tgtKeySql = SqlIdentifierValidator::quote($spec['target_key']);

        $allNumeric = !array_any($tokens, static fn(string $t): bool => !ctype_digit($t));
        if ($allNumeric) {
            $inPh = [];
            foreach ($tokens as $idx => $numStr) {
                $ph = sprintf('%s_mm_%d', $paramKey, $idx);
                $inPh[] = $ph;
                $params[$ph] = (int) $numStr;
            }
            $matchPredicate = sprintf('`_mm_rel`.%s IN (%s)', $tgtFkSql, implode(', ', $inPh));
        } else {
            $labelExpr = $this->buildTargetLabelExpr($spec['target_label']);
            $likes = [];
            foreach ($tokens as $idx => $txt) {
                $ph = sprintf('%s_mml_%d', $paramKey, $idx);
                $likes[] = sprintf('%s LIKE %s', $labelExpr, $ph);
                $params[$ph] = '%' . SqlParameterSanitizer::escapeLikeWildcards($txt) . '%';
            }
            $matchPredicate = '(' . implode(' OR ', $likes) . ')';
        }

        $conditions[] = sprintf(
            '%s (SELECT 1 FROM %s `_mm_rel` INNER JOIN %s `_mm_tgt` ON `_mm_tgt`.%s = `_mm_rel`.%s '
            . 'WHERE `_mm_rel`.%s = `%s`.`%s` AND `_mm_tgt`.`special_access` = 1 AND %s)',
            $existsOp,
            $pivotSql,
            $targetSql,
            $tgtKeySql,
            $tgtFkSql,
            $srcFkSql,
            $safeAlias,
            $safePk,
            $matchPredicate
        );
    }

    private function buildTargetLabelExpr(string $csvLabels): string
    {
        $cols = array_values(array_filter(array_map('trim', explode(',', $csvLabels))));
        if (count($cols) === 1) {
            return '`_mm_tgt`.' . SqlIdentifierValidator::quote($cols[0]);
        }
        $parts = array_map(
            static fn(string $c): string => 'COALESCE(`_mm_tgt`.' . SqlIdentifierValidator::quote($c) . ", '')",
            $cols
        );

        return "TRIM(CONCAT_WS(' ', " . implode(', ', $parts) . '))';
    }

    /** @return list<string> */
    private function splitValues(mixed $raw): array
    {
        $items = is_array($raw) ? $raw : explode(',', (string) $raw);
        $out = [];
        foreach ($items as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $trimmed = trim((string) $item);
            if ($trimmed !== '') {
                $out[] = $trimmed;
                if (count($out) >= self::MAX_VALUES) {
                    break;
                }
            }
        }

        return $out;
    }
}
