<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query\Clause;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Service\CardViewConfigResolver;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Grid\GridRequest;
use App\Core\Engine\Domain\Model\ModuleMetadata;

/**
 * UniversalJoinClauseBuilder.
 *
 * Resolves relational JOIN dependencies, visible SELECT expressions, and ORDER BY sort expressions.
 *
 * @package App\Core\Engine\Application\Query\Clause
 */
final readonly class UniversalJoinClauseBuilder
{
    /**
     * Filters relational fields to those required by visible columns, WHERE filters, or ORDER BY.
     *
     * @param array<int, FieldMetadata> $fields        All field definitions for the module.
     * @param array<int, FieldMetadata> $visibleFields Visible field definitions in active filter.
     * @param string                    $whereSql      Generated WHERE SQL snippet.
     * @param string                    $sortColumn    Resolved sort column expression.
     * @return array<int, FieldMetadata> Filtered list of required relational fields.
     */
    public function filterRequiredRelationalFields(
        array  $fields,
        array  $visibleFields,
        string $whereSql,
        string $sortColumn
    ): array {
        $visibleKeys = array_map(static fn(FieldMetadata $f): string => $f->fieldKey, $visibleFields);

        return array_values(array_filter(
            $fields,
            static function (FieldMetadata $f) use ($visibleKeys, $whereSql, $sortColumn): bool {
                if (!$f->hasRelation() || $f->fieldKey === CoOwnerSnapshotColumn::COLUMN) {
                    return false;
                }
                $joinAlias = 'rel_' . $f->fieldKey;
                return in_array($f->fieldKey, $visibleKeys, true)
                    || str_contains($whereSql, $joinAlias)
                    || str_contains($sortColumn, $joinAlias);
            }
        ));
    }

    /**
     * Filters the field list to include fields visible in the active filter (plus card slots when enabled).
     *
     * @param array<int, FieldMetadata> $fields All module fields.
     * @param FilterMetadata            $filter Active filter configuration.
     * @param ModuleMetadata|null       $module Optional module metadata for card-slot projection.
     * @return array<int, FieldMetadata> Filtered list of visible fields.
     */
    public function filterVisible(array $fields, FilterMetadata $filter, ?ModuleMetadata $module = null): array
    {
        $extraCardKeys = $this->resolveExtraCardFieldKeys($fields, $filter, $module);
        $targetKeys = array_merge($filter->visibleFields, $extraCardKeys);
        if ($targetKeys !== []) {
            $ordered = $this->collectOrderedFields($fields, $targetKeys);
            if ($ordered !== []) {
                return $ordered;
            }
        }

        return array_values(array_filter(
            $fields,
            static fn(FieldMetadata $f): bool => $filter->isFieldVisible($f->fieldKey)
        ));
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @return list<string>
     */
    private function resolveExtraCardFieldKeys(
        array $fields,
        FilterMetadata $filter,
        ?ModuleMetadata $module,
    ): array {
        if ($module !== null && $module->supportsCards()) {
            return (new CardViewConfigResolver())->resolve($module, $filter, $fields)->getAllFieldKeys();
        }

        return $filter->cardConfig !== null ? $filter->cardConfig->getAllFieldKeys() : [];
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<int, string>        $targetKeys
     * @return list<FieldMetadata>
     */
    private function collectOrderedFields(array $fields, array $targetKeys): array
    {
        $map = [];
        foreach ($fields as $f) {
            $map[$f->fieldKey] = $f;
        }
        $ordered = [];
        $seen = [];
        foreach ($targetKeys as $key) {
            if (isset($map[$key]) && !isset($seen[$key])) {
                $ordered[] = $map[$key];
                $seen[$key] = true;
            }
        }

        return $ordered;
    }

    /**
     * Builds the SELECT expressions for the visible fields.
     *
     * @param array<int, FieldMetadata> $fields Visible field definitions.
     * @return array<int, string> Array of SQL SELECT expressions.
     */
    public function buildSelectExpressions(array $fields): array
    {
        $expressions = [];
        foreach ($fields as $field) {
            if (
                $field->fieldKey === 'is_favorite'
                || $field->uitypeName === 'favorite'
                || $field->isRelationMmBadges()
                || $field->fieldKey === CoOwnerSnapshotColumn::COLUMN
            ) {
                continue;
            }
            $safeKey = SqlIdentifierValidator::assertIdentifier($field->fieldKey);
            $safeCol = SqlIdentifierValidator::assertValidColumnExpression($field->columnExpression);
            $expressions[] = sprintf('%s AS `%s`', $safeCol, $safeKey);
        }

        return $expressions;
    }

    /**
     * Resolves the sort column SQL expression safely.
     *
     * @param ModuleMetadata            $module      Module metadata.
     * @param array<int, FieldMetadata> $fields      Module field definitions.
     * @param FilterMetadata            $filter      Active filter.
     * @param GridRequest               $gridRequest Pagination request.
     * @return string Validated SQL sort column expression.
     */
    public function resolveSortColumn(
        ModuleMetadata $module,
        array          $fields,
        FilterMetadata $filter,
        GridRequest    $gridRequest
    ): string {
        $requested = ($gridRequest->sortColumn !== null && $gridRequest->sortColumn !== '')
            ? $gridRequest->sortColumn
            : $filter->defaultSort;

        foreach ($fields as $field) {
            if (
                $field->fieldKey === $requested
                && $field->isSortable
                && !\App\Core\Engine\Domain\Policy\SecretUiTypePolicy::isSecretField($field)
            ) {
                if ($field->fieldKey === CoOwnerSnapshotColumn::COLUMN || $field->isRelationMmBadges()) {
                    break;
                }
                if ($field->fieldKey === 'is_favorite' || $field->uitypeName === 'favorite') {
                    return '`is_favorite`';
                }
                return SqlIdentifierValidator::assertValidColumnExpression($field->columnExpression);
            }
        }

        $safeAlias = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        return sprintf('`%s`.`id`', $safeAlias);
    }

    /**
     * Resolves the sort order direction ('ASC' or 'DESC').
     *
     * @param FilterMetadata $filter      Active filter.
     * @param GridRequest    $gridRequest Grid pagination request.
     * @return string Upper-case sort order ('ASC' or 'DESC').
     */
    public function resolveSortOrder(FilterMetadata $filter, GridRequest $gridRequest): string
    {
        $fallbackOrder = $filter->defaultOrder !== '' ? $filter->defaultOrder : 'ASC';
        $rawOrder = $gridRequest->sortDirection !== '' ? $gridRequest->sortDirection : $fallbackOrder;

        return strtoupper($rawOrder) === 'ASC' ? 'ASC' : 'DESC';
    }
}
