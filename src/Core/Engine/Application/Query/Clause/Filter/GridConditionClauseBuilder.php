<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query\Clause\Filter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Repository\RecordCompanionTableResolver;
use App\Core\Grid\DateFilterNormalizer;
use App\Core\Grid\NumericFilterNormalizer;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/** Builds SQL WHERE conditions for advanced filter rules and individual column filters. */
final readonly class GridConditionClauseBuilder
{
    private const string LIKE_FORMAT = '%s LIKE %s';
    private const string EQUALS_FORMAT = '%s = %s';
    private const string NOT_EQUALS_FORMAT = '%s != %s';
    private const string PARAM_SANITIZE_PATTERN = '/[^a-z0-9_]/i';

    private const array SCALAR_COMPARISON_OPERATORS = [
        'not_equals' => self::NOT_EQUALS_FORMAT, 'neq' => self::NOT_EQUALS_FORMAT,
        'greater_than' => '%s > %s', 'gt' => '%s > %s', 'greater_or_equal' => '%s >= %s', 'gte' => '%s >= %s',
        'less_than' => '%s < %s', 'lt' => '%s < %s', 'less_or_equal' => '%s <= %s', 'lte' => '%s <= %s',
    ];

    private const array UNARY_SQL_OPERATORS = [
        'is_null'      => '(%1$s IS NULL OR %1$s = \'\')',
        'is_empty'     => '(%1$s IS NULL OR %1$s = \'\')',
        'is_not_null'  => '(%1$s IS NOT NULL AND %1$s != \'\')',
        'is_not_empty' => '(%1$s IS NOT NULL AND %1$s != \'\')',
        'is_true'      => '%1$s = 1',
        'is_false'     => '%1$s = 0',
    ];

    private CoOwnerFilterConditionBuilder $coOwnerFilterBuilder;
    private RelationMmBadgesFilterClauseBuilder $mmBadgesFilterBuilder;

    public function __construct(
        private RelationalFilterClauseBuilder $relationalBuilder = new RelationalFilterClauseBuilder(),
        private MultiSelectFilterClauseBuilder $multiSelectBuilder = new MultiSelectFilterClauseBuilder(),
        private RelativeDateFilterClauseBuilder $relativeDateBuilder = new RelativeDateFilterClauseBuilder(),
        private ?PDO $pdo = null,
        ?CoOwnerFilterConditionBuilder $coOwnerFilterBuilder = null,
        ?RelationMmBadgesFilterClauseBuilder $mmBadgesFilterBuilder = null,
    ) {
        $this->coOwnerFilterBuilder = $coOwnerFilterBuilder ?? new CoOwnerFilterConditionBuilder($pdo);
        $this->mmBadgesFilterBuilder = $mmBadgesFilterBuilder ?? new RelationMmBadgesFilterClauseBuilder();
    }

    /**
     * @param array<string, mixed>      $condRule
     * @param array<int, FieldMetadata> $fields
     * @param array<int, string>        $conditions
     * @param array<string, mixed>      $params
     */
    public function applyAdvancedCondition(
        array $condRule, int $index, array $fields, array &$conditions,
        array &$params, PermissionContext $context, ModuleMetadata $module
    ): void {
        $fieldKey = (string) ($condRule['field'] ?? '');
        $operator = (string) ($condRule['operator'] ?? 'eq');
        $value = $condRule['value'] ?? '';

        $field = $this->findFilterableField($fields, $fieldKey);
        if ($field === null) {
            return;
        }
        if ($fieldKey === CoOwnerSnapshotColumn::COLUMN) {
            $this->coOwnerFilterBuilder->applyAdvanced(
                $condRule, $index, $field, $module, $context, $conditions, $params
            );
        } elseif ($fieldKey === 'is_favorite' || $field->uitypeName === 'favorite') {
            $favSpec = [
                'value' => $value, 'alias' => '_fav_c' . $index,
                'mod' => ':actor_fav_mod', 'usr' => ':actor_fav_user',
            ];
            $this->appendFavoriteCondition($favSpec, $conditions, $params, $context, $module);
        } elseif ($field->isRelationMmBadges()) {
            $pKey = ":cond_{$index}_" . preg_replace(self::PARAM_SANITIZE_PATTERN, '', $fieldKey);
            $this->mmBadgesFilterBuilder->applyAdvanced(
                ['operator' => $operator, 'pKey' => $pKey, 'value' => $value], $field, $module, $conditions, $params
            );
        } else {
            $operand = [
                'operator' => $operator,
                'col'      => SqlIdentifierValidator::assertValidColumnExpression($field->columnExpression),
                'pKey'     => ":cond_{$index}_" . preg_replace(self::PARAM_SANITIZE_PATTERN, '', $fieldKey),
                'value'    => $value,
            ];
            if (in_array($field->uitypeName, ['multi_select', '6015'], true)) {
                $this->multiSelectBuilder->applyAdvanced($operand, $conditions, $params);
            } else {
                $this->dispatchOperatorCondition($operand, $field, $context, $conditions, $params);
            }
        }
    }

    /**
     * @param array{value: mixed, alias: string, mod: string, usr: string} $spec
     * @param array<int, string> $conditions
     * @param array<string, mixed> $params
     */
    private function appendFavoriteCondition(
        array $spec, array &$conditions, array &$params, PermissionContext $context, ModuleMetadata $module,
    ): void {
        $condOp = in_array(strtolower((string) $spec['value']), ['1', 'true', 'yes'], true) ? 'EXISTS' : 'NOT EXISTS';
        $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $prefix = TierRegistry::extractTablePrefix(strtolower($module->tableName))
            ?? (new TierPrefixResolver())->resolvePrefix();
        $target = $this->pdo !== null
            ? RecordCompanionTableResolver::resolveFavoritesTarget(
                $this->pdo, $prefix, $module->name, $module->tableName, false
            )
            : ['table' => null, 'isDedicated' => false];
        if ($target['table'] !== null && $target['isDedicated']) {
            $conditions[] = sprintf(
                '%1$s (SELECT 1 FROM %2$s AS `%3$s` WHERE `%3$s`.`record_id` = `%4$s`.`id` '
                . 'AND `%3$s`.`user_id` = %5$s)',
                $condOp, SqlIdentifierValidator::quote($target['table']), $spec['alias'], $safeAlias, $spec['usr']
            );
            $params[$spec['usr']] = $context->actorUserId;
            return;
        }
        $favTable = SqlIdentifierValidator::quote($prefix . 'core_record_favorites');
        $conditions[] = sprintf(
            '%1$s (SELECT 1 FROM %2$s AS `%3$s` WHERE `%3$s`.`module_name` = %4$s '
            . 'AND `%3$s`.`record_id` = `%5$s`.`id` AND `%3$s`.`user_id` = %6$s)',
            $condOp, $favTable, $spec['alias'], $spec['mod'], $safeAlias, $spec['usr']
        );
        $params[$spec['mod']] = $module->name;
        $params[$spec['usr']] = $context->actorUserId;
    }

    /**
     * @param array{operator: string, col: string, pKey: string, value: mixed} $operand
     * @param array<int, string> $conditions
     * @param array<string, mixed> $params
     */
    private function dispatchOperatorCondition(
        array $operand, FieldMetadata $field, PermissionContext $context, array &$conditions, array &$params
    ): void {
        $operator = $operand['operator'];
        $col = $operand['col'];
        $pKey = $operand['pKey'];
        $value = $operand['value'];

        if (
            is_string($value)
            && str_starts_with(trim($value), '@')
            && $this->relativeDateBuilder->applyColumnToken(
                trim($value), $field, $pKey, $context, $conditions, $params
            )
        ) {
            return;
        }

        if (isset(self::UNARY_SQL_OPERATORS[$operator])) {
            $conditions[] = sprintf(self::UNARY_SQL_OPERATORS[$operator], $col);
        } elseif ($this->relativeDateBuilder->supports($operator)) {
            $this->relativeDateBuilder->apply($operator, $col, $pKey, $conditions, $params);
        } elseif (isset(self::SCALAR_COMPARISON_OPERATORS[$operator])) {
            $conditions[] = sprintf(self::SCALAR_COMPARISON_OPERATORS[$operator], $col, $pKey);
            $params[$pKey] = $value;
        } elseif (in_array($operator, ['contains', 'starts_with', 'ends_with'], true)) {
            $escaped = SqlParameterSanitizer::escapeLikeWildcards((string) $value);
            $conditions[] = sprintf(self::LIKE_FORMAT, $col, $pKey);
            $params[$pKey] = match ($operator) {
                'starts_with' => $escaped . '%',
                'ends_with'   => '%' . $escaped,
                default       => '%' . $escaped . '%',
            };
        } else {
            $this->dispatchRelationalOrActorCondition($operand, $field, $context, $conditions, $params);
        }
    }

    /**
     * @param array{operator: string, col: string, pKey: string, value: mixed} $operand
     * @param array<int, string> $conditions
     * @param array<string, mixed> $params
     */
    private function dispatchRelationalOrActorCondition(
        array $operand, FieldMetadata $field, PermissionContext $context, array &$conditions, array &$params
    ): void {
        [$col, $pKey, $value] = [$operand['col'], $operand['pKey'], $operand['value']];

        match ($operand['operator']) {
            'equals_current_user', 'current_user' => (function () use ($col, $pKey, $context, &$conditions, &$params) {
                $conditions[] = sprintf(self::EQUALS_FORMAT, $col, $pKey);
                $params[$pKey] = $context->actorUserId;
            })(),
            'not_equals_current_user' => (function () use ($col, $pKey, $context, &$conditions, &$params) {
                $conditions[] = sprintf(self::NOT_EQUALS_FORMAT, $col, $pKey);
                $params[$pKey] = $context->actorUserId;
            })(),
            'in' => $this->relationalBuilder->applyInFilter($field, $value, $pKey, $conditions, $params),
            'not_in', 'not in' => $this->relationalBuilder->applyNotInFilter(
                $field, $value, $pKey, $conditions, $params
            ),
            default => (function () use ($col, $pKey, $value, &$conditions, &$params) {
                $conditions[] = sprintf(self::EQUALS_FORMAT, $col, $pKey);
                $params[$pKey] = is_array($value) ? implode(',', $value) : $value;
            })(),
        };
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<int, string>        $conditions
     * @param array<string, mixed>      $params
     */
    public function applyColumnFilter(
        string $columnKey,
        string $searchValue,
        array $fields,
        array &$conditions,
        array &$params,
        ModuleMetadata $module,
        PermissionContext $context
    ): void {
        $cleanVal = trim($searchValue);
        $matchedField = $cleanVal !== '' ? $this->findFilterableField($fields, $columnKey) : null;
        if ($matchedField === null) {
            return;
        }

        $isSpecial = $this->applySpecialColumnFilter(
            $columnKey, $cleanVal, $matchedField, $conditions, $params, $module, $context
        );
        if (!$isSpecial) {
            $paramKey = ':filter_' . preg_replace(self::PARAM_SANITIZE_PATTERN, '_', $columnKey);
            if (preg_match('/^\d+(?:\s*,\s*\d+)+$/', $cleanVal)) {
                $this->relationalBuilder->applyInFilter($matchedField, $cleanVal, $paramKey, $conditions, $params);
            } elseif (
                !$this->applyTypedRangeOrOperatorFilter($matchedField, $cleanVal, $paramKey, $conditions, $params)
            ) {
                $this->applyTextOrRelationColumnFilter($matchedField, $cleanVal, $paramKey, $conditions, $params);
            }
        }
    }

    /**
     * @param array<int, string>   $conditions
     * @param array<string, mixed> $params
     */
    private function applySpecialColumnFilter(
        string $columnKey,
        string $cleanVal,
        FieldMetadata $matchedField,
        array &$conditions,
        array &$params,
        ModuleMetadata $module,
        PermissionContext $context
    ): bool {
        if ($columnKey === CoOwnerSnapshotColumn::COLUMN) {
            $this->coOwnerFilterBuilder->applyColumn(
                $cleanVal, $matchedField, $module, $context, $conditions, $params
            );
            return true;
        }
        $paramKey = ':filter_' . preg_replace(self::PARAM_SANITIZE_PATTERN, '_', $columnKey);
        if (
            $this->relativeDateBuilder->applyColumnToken(
                $cleanVal, $matchedField, $paramKey, $context, $conditions, $params
            )
            || $this->mmBadgesFilterBuilder->applyColumn(
                $matchedField, $cleanVal, $paramKey, $module, $conditions, $params
            )
        ) {
            return true;
        }
        $handled = false;
        if ($cleanVal === '__null__') {
            $safeCol = SqlIdentifierValidator::assertValidColumnExpression($matchedField->columnExpression);
            $conditions[] = sprintf('(%1$s IS NULL OR %1$s = 0)', $safeCol);
            $handled = true;
        } elseif ($columnKey === 'is_favorite' || $matchedField->uitypeName === 'favorite') {
            $favSpec = [
                'value' => $cleanVal, 'alias' => '_fav_col',
                'mod' => ':actor_fav_col_mod', 'usr' => ':actor_fav_col_user',
            ];
            $this->appendFavoriteCondition($favSpec, $conditions, $params, $context, $module);
            $handled = true;
        } elseif ($columnKey === 'is_pinned' || $matchedField->uitypeName === 'pin') {
            $isPin = in_array(strtolower($cleanVal), ['1', 'true', 'yes'], true) ? 1 : 0;
            $safeCol = SqlIdentifierValidator::assertValidColumnExpression($matchedField->columnExpression);
            $conditions[] = sprintf('%s = %d', $safeCol, $isPin);
            $handled = true;
        }

        return $handled
            || $this->multiSelectBuilder->applyColumn($matchedField, $cleanVal, $paramKey, $conditions, $params);
    }

    /**
     * @param array<int, string>   $conditions
     * @param array<string, mixed> $params
     */
    private function applyTypedRangeOrOperatorFilter(
        FieldMetadata $matchedField,
        string $cleanVal,
        string $paramKey,
        array &$conditions,
        array &$params
    ): bool {
        $safeCol = SqlIdentifierValidator::assertValidColumnExpression($matchedField->columnExpression);
        $normalized = null;
        if ($matchedField->isNumeric()) {
            $normalized = NumericFilterNormalizer::normalize($safeCol, $cleanVal, $paramKey);
        } elseif (DateFilterNormalizer::isTemporalField($matchedField)) {
            $normalized = DateFilterNormalizer::normalize($safeCol, $cleanVal, $paramKey);
        }
        if ($normalized === null) {
            return false;
        }

        $conditions[] = $normalized['sql'];
        foreach ($normalized['params'] as $pName => $pVal) {
            $params[$pName] = $pVal;
        }

        return true;
    }

    /**
     * @param array<int, string> $conditions
     * @param array<string, mixed> $params
     */
    private function applyTextOrRelationColumnFilter(
        FieldMetadata $matchedField,
        string $cleanVal,
        string $paramKey,
        array &$conditions,
        array &$params
    ): void {
        if (str_contains($cleanVal, ',')) {
            $this->relationalBuilder->applyInFilter($matchedField, $cleanVal, $paramKey, $conditions, $params);
            return;
        }

        if ($matchedField->hasRelation() && $matchedField->relationLabel !== null) {
            $this->relationalBuilder->applyRelationColumnFilter(
                $matchedField,
                $cleanVal,
                $paramKey,
                $conditions,
                $params
            );
            return;
        }

        $safeCol = SqlIdentifierValidator::assertValidColumnExpression($matchedField->columnExpression);
        if ($matchedField->isVirtual() || str_contains($safeCol, 'CONCAT')) {
            $tokens = preg_split('/\s+/', $cleanVal, -1, PREG_SPLIT_NO_EMPTY);
            if ($tokens !== false && count($tokens) > 1) {
                $tokenClauses = [];
                foreach ($tokens as $idx => $token) {
                    $tokenParam = $paramKey . '_' . $idx;
                    $tokenClauses[] = sprintf(self::LIKE_FORMAT, $safeCol, $tokenParam);
                    $params[$tokenParam] = '%' . SqlParameterSanitizer::escapeLikeWildcards($token) . '%';
                }
                $conditions[] = '(' . implode(' AND ', $tokenClauses) . ')';
                return;
            }
        }

        $conditions[] = sprintf(self::LIKE_FORMAT, $safeCol, $paramKey);
        $params[$paramKey] = '%' . SqlParameterSanitizer::escapeLikeWildcards($cleanVal) . '%';
    }

    /** @param array<int, FieldMetadata> $fields */
    public function findFilterableField(array $fields, string $columnKey): ?FieldMetadata
    {
        return array_find(
            $fields,
            static fn(FieldMetadata $field): bool => $field->fieldKey === $columnKey
                && $field->isFilterable
                && !\App\Core\Engine\Domain\Policy\SecretUiTypePolicy::isSecretField($field)
        );
    }
}
