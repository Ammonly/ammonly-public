<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query\Clause\Filter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Application\Security\Support\RecordCapabilityEvaluator;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * Builds indexed EXISTS / NOT EXISTS predicates against the module co-owner table
 * when filtering DataGrid lists or advanced rules by the relational `co_owners` field.
 */
final readonly class CoOwnerFilterConditionBuilder
{
    private const string PARAM_SANITIZE = '/\W/';
    private const string FALSE_SQL = '1 = 0';

    public function __construct(
        private ?PDO $pdo = null,
    ) {
    }

    /**
     * @param array<string, mixed> $condRule
     * @param array<int, string>   $conditions
     * @param array<string, mixed> $params
     */
    public function applyAdvanced(
        array $condRule,
        int $index,
        FieldMetadata $field,
        ModuleMetadata $module,
        PermissionContext $context,
        array &$conditions,
        array &$params,
    ): void {
        $operator = strtolower(trim((string) ($condRule['operator'] ?? 'eq')));
        $value = $condRule['value'] ?? '';
        $prefix = 'co_adv_' . $index;
        $base = $this->resolveSubqueryBase($module, $prefix, $params);
        if ($base === null) {
            $conditions[] = in_array($operator, ['is_null', 'is_empty', 'neq', 'not_equals', 'not_in'], true)
                ? '1 = 1'
                : self::FALSE_SQL;
            return;
        }

        if (in_array($operator, ['is_null', 'is_empty'], true)) {
            $conditions[] = sprintf(
                'NOT EXISTS (SELECT 1 FROM `%s` AS `%s` WHERE %s)',
                $base['table'],
                $base['alias'],
                $base['where']
            );
        } elseif (in_array($operator, ['is_not_null', 'is_not_empty'], true)) {
            $conditions[] = sprintf(
                'EXISTS (SELECT 1 FROM `%s` AS `%s` WHERE %s)',
                $base['table'],
                $base['alias'],
                $base['where']
            );
        } elseif (in_array($operator, ['equals_current_user', 'current_user', 'not_equals_current_user'], true)) {
            $negate = $operator === 'not_equals_current_user';
            $this->appendActorCondition($base, $module, $context, $negate, $conditions, $params);
        } else {
            $negate = in_array($operator, ['neq', 'not_equals', 'not_in', 'not in'], true);
            $this->appendValueCondition($base, $field, $value, $negate, $conditions, $params);
        }
    }

    /**
     * @param array<int, string>   $conditions
     * @param array<string, mixed> $params
     */
    public function applyColumn(
        string $cleanVal,
        FieldMetadata $field,
        ModuleMetadata $module,
        PermissionContext $context,
        array &$conditions,
        array &$params,
    ): void {
        if ($cleanVal === '@current_user') {
            $this->applyAdvanced(
                ['operator' => 'equals_current_user'],
                0,
                $field,
                $module,
                $context,
                $conditions,
                $params
            );
            return;
        }
        $base = $this->resolveSubqueryBase($module, 'co_col', $params);
        if ($base === null) {
            $conditions[] = $cleanVal === '__null__' ? '1 = 1' : self::FALSE_SQL;
            return;
        }
        if ($cleanVal === '__null__') {
            $conditions[] = sprintf(
                'NOT EXISTS (SELECT 1 FROM `%s` AS `%s` WHERE %s)',
                $base['table'],
                $base['alias'],
                $base['where']
            );
            return;
        }

        $this->appendValueCondition($base, $field, $cleanVal, false, $conditions, $params);
    }

    /**
     * @param array<string, mixed> $params
     * @return array{table: string, alias: string, where: string, prefix: string}|null
     */
    private function resolveSubqueryBase(ModuleMetadata $module, string $prefix, array &$params): ?array
    {
        $coTable = (new CoOwnerClauseBuilder($this->pdo))->resolveTable($module);
        if (!SqlIdentifierValidator::isValid($coTable)) {
            return null;
        }
        if ($this->pdo !== null && !SqlTableSchemaHelper::tableExists($this->pdo, $coTable)) {
            return null;
        }
        $subAlias = '_' . preg_replace(self::PARAM_SANITIZE, '_', $prefix);
        $safeParent = SqlIdentifierValidator::assertIdentifier($module->tableAlias);
        $safePk = SqlIdentifierValidator::assertIdentifier($module->primaryKey ?: 'id');
        $where = sprintf('`%s`.`record_id` = `%s`.`%s`', $subAlias, $safeParent, $safePk);
        if (str_ends_with($coTable, 'core_record_co_owners')) {
            $modParam = ':' . $prefix . '_mod';
            $params[$modParam] = $module->name;
            $where = sprintf('`%s`.`module_name` = %s AND %s', $subAlias, $modParam, $where);
        }

        return ['table' => $coTable, 'alias' => $subAlias, 'where' => $where, 'prefix' => $prefix];
    }

    /**
     * @param array{table: string, alias: string, where: string, prefix: string} $base
     * @param array<int, string>                                                 $conditions
     * @param array<string, mixed>                                               $params
     */
    private function appendActorCondition(
        array $base,
        ModuleMetadata $module,
        PermissionContext $context,
        bool $negate,
        array &$conditions,
        array &$params,
    ): void {
        $prefix = $base['prefix'];
        $userParam = ':' . $prefix . '_uid';
        $params[$userParam] = $context->actorUserId;
        $modParam = str_ends_with($base['table'], 'core_record_co_owners') ? ':' . $prefix . '_mod' : null;
        if ($modParam !== null) {
            $params[$modParam] = $module->name;
        }
        $structPh = [];
        foreach ($context->actorStructureIds as $idx => $sid) {
            $sp = ':' . $prefix . '_sid_' . $idx;
            $structPh[] = $sp;
            $params[$sp] = $sid;
        }
        $exists = (new CoOwnerClauseBuilder($this->pdo))->buildSubquery(
            $base['table'],
            SqlIdentifierValidator::assertIdentifier($module->tableAlias),
            $base['alias'],
            $userParam,
            $modParam,
            $structPh !== [] ? implode(', ', $structPh) : null
        );
        $conditions[] = $negate ? 'NOT ' . $exists : $exists;
    }

    /**
     * @param array{table: string, alias: string, where: string, prefix: string} $base
     * @param array<int, string>                                                 $conditions
     * @param array<string, mixed>                                               $params
     */
    private function appendValueCondition(
        array $base,
        FieldMetadata $field,
        mixed $rawValue,
        bool $negate,
        array &$conditions,
        array &$params,
    ): void {
        $parsed = RecordCapabilityEvaluator::extractCoOwnerNamespaces($rawValue);
        if ($parsed['users'] !== [] || $parsed['structures'] !== []) {
            $matchSql = $this->buildTargetIdsMatch($base, $parsed, $params);
            $op = $negate ? 'NOT EXISTS' : 'EXISTS';
            $conditions[] = sprintf(
                '%s (SELECT 1 FROM `%s` AS `%s` WHERE %s AND (%s))',
                $op,
                $base['table'],
                $base['alias'],
                $base['where'],
                $matchSql
            );
            return;
        }
        $text = is_scalar($rawValue) ? trim((string) $rawValue) : '';
        if ($text === '' || !$field->hasRelation() || $field->relationLabel === null) {
            return;
        }
        $this->appendUserLabelSearch($base, $field, $text, $negate, $conditions, $params);
    }

    /**
     * @param array{table: string, alias: string, where: string, prefix: string} $base
     * @param array{users: list<int>, structures: list<int>}                     $parsed
     * @param array<string, mixed>                                               $params
     */
    private function buildTargetIdsMatch(array $base, array $parsed, array &$params): string
    {
        $parts = [];
        $subAlias = $base['alias'];
        $prefix = $base['prefix'];
        if ($parsed['users'] !== []) {
            $uPh = [];
            foreach ($parsed['users'] as $i => $uid) {
                $k = ':' . $prefix . '_u_' . $i;
                $uPh[] = $k;
                $params[$k] = $uid;
            }
            $parts[] = sprintf('`%s`.`user_id` IN (%s)', $subAlias, implode(', ', $uPh));
        }
        $hasStruct = $this->pdo === null || SqlTableSchemaHelper::hasColumn($this->pdo, $base['table'], 'structure_id');
        if ($parsed['structures'] !== [] && $hasStruct) {
            $sPh = [];
            foreach ($parsed['structures'] as $i => $sid) {
                $k = ':' . $prefix . '_s_' . $i;
                $sPh[] = $k;
                $params[$k] = $sid;
            }
            $parts[] = sprintf(
                "(`%s`.`owner_type` = 'structure' AND `%s`.`structure_id` IN (%s))",
                $subAlias,
                $subAlias,
                implode(', ', $sPh)
            );
        }

        return $parts !== [] ? implode(' OR ', $parts) : self::FALSE_SQL;
    }

    /**
     * @param array{table: string, alias: string, where: string, prefix: string} $base
     * @param array<int, string>                                                 $conditions
     * @param array<string, mixed>                                               $params
     */
    private function appendUserLabelSearch(
        array $base,
        FieldMetadata $field,
        string $text,
        bool $negate,
        array &$conditions,
        array &$params,
    ): void {
        $validRel = SqlIdentifierValidator::isValid($field->relationTable)
            && SqlIdentifierValidator::isValid($field->relationKey);
        if (!$validRel) {
            return;
        }
        $uAlias = $base['alias'] . '_u';
        $cols = array_values(array_filter(
            array_map('trim', explode(',', (string) $field->relationLabel)),
            static fn(string $c): bool => SqlIdentifierValidator::isValid($c)
        ));
        if ($cols === []) {
            return;
        }
        $parts = array_map(
            static fn(string $c): string => sprintf("COALESCE(`%s`.`%s`, '')", $uAlias, $c),
            $cols
        );
        $expr = count($cols) > 1
            ? sprintf("TRIM(CONCAT_WS(' ', %s))", implode(', ', $parts))
            : sprintf('`%s`.`%s`', $uAlias, $cols[0]);
        $pKey = ':' . $base['prefix'] . '_lbl';
        $params[$pKey] = SqlParameterSanitizer::likeContains($text);
        $likeEscape = $this->pdo !== null ? SqlParameterSanitizer::likeEscapeClause($this->pdo) : '';
        $op = $negate ? 'NOT EXISTS' : 'EXISTS';
        $conditions[] = sprintf(
            '%s (SELECT 1 FROM `%s` AS `%s` INNER JOIN `%s` AS `%s` ON `%s`.`%s` = `%s`.`user_id` '
            . 'WHERE %s AND %s LIKE %s%s)',
            $op,
            $base['table'],
            $base['alias'],
            $field->relationTable,
            $uAlias,
            $uAlias,
            $field->relationKey,
            $base['alias'],
            $base['where'],
            $expr,
            $pKey,
            $likeEscape
        );
    }
}
