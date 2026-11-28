<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Search\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Search\Application\Service\SearchQueryParser;
use App\Core\Search\Domain\Exception\SearchException;
use App\Core\Search\Domain\Model\SearchQuery;
use App\Core\Search\Domain\Model\SearchResultGroup;
use App\Core\Search\Domain\Repository\SearchRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL Implementation of Search Persistence Repository with fail-closed BOLA & field-level CBAC.
 *
 * @package App\Core\Search\Infrastructure\Repository
 */
final readonly class SqlSearchRepository implements SearchRepositoryInterface
{
    private string $tablePrefix;
    private SecurityFilterClauseBuilder $securityFilterBuilder;
    private SearchResultHydrator $hydrator;

    public function __construct(
        private PDO $pdo,
        private SearchQueryParser $parser,
        ?string $tablePrefix = null,
        private ?PermissionGuard $guard = null,
        ?SecurityFilterClauseBuilder $securityFilterBuilder = null,
        ?SearchResultHydrator $hydrator = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? '';
        $this->securityFilterBuilder = $securityFilterBuilder
            ?? new SecurityFilterClauseBuilder(null, null, $this->pdo);
        $this->hydrator = $hydrator ?? new SearchResultHydrator();
    }

    public function searchModule(
        ModuleMetadata $module,
        array $fields,
        SearchQuery $query,
        PermissionContext $context
    ): SearchResultGroup {
        $guard = $this->guard;
        $plan = $guard !== null ? $this->prepareSearchPlan($guard, $module, $fields, $context) : null;
        if ($guard === null || $plan === null) {
            return new SearchResultGroup($module->name, $module->label, $module->getIconClass(), 0, []);
        }

        $rows = $this->executeSearchQuery($guard, $plan, $query, $context);
        $results = [];
        foreach ($rows as $row) {
            $item = $this->hydrator->hydrate(
                $guard,
                $plan['scoped'],
                $row,
                $plan['titleField'],
                $plan['readable'],
                $query->term,
                $context
            );
            if ($item !== null) {
                $results[] = $item;
            }
        }

        return new SearchResultGroup($module->name, $module->label, $module->getIconClass(), count($results), $results);
    }

    /**
     * @param array{scoped: ModuleMetadata, table: string, readable: list<FieldMetadata>,
     *     titleField: FieldMetadata, searchExprs: list<string>, selectCols: list<string>} $plan
     * @return list<array<string, mixed>>
     */
    private function executeSearchQuery(
        PermissionGuard $guard,
        array $plan,
        SearchQuery $query,
        PermissionContext $context
    ): array {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $escapeClause = $driver === 'sqlite' ? "ESCAPE '\\'" : "ESCAPE '\\\\'";
        $params = [];
        $whereParts = $this->buildSecurityWhereClauses($guard, $plan['scoped'], $plan['table'], $context, $params);
        $whereParts[] = $this->parser->buildCondition(
            $plan['searchExprs'],
            $query->term,
            $query->mode,
            $params,
            'sr_',
            $driver
        );

        $assignedExpr = $this->buildAssignedSelectExpression($plan['scoped'], $context, $params, $driver);
        $titleExpr = $this->resolveFieldSqlExpression($plan['titleField']) ?: '`t`.`id`';
        $trimmedTerm = trim($query->term);
        $params[':sr_rel_exact'] = $trimmedTerm;
        $params[':sr_rel_prefix'] = SqlParameterSanitizer::escapeLikeWildcards($trimmedTerm) . '%';
        $scoreExpr = sprintf(
            '(CASE WHEN %s = :sr_rel_exact THEN 100 WHEN %s LIKE :sr_rel_prefix %s THEN 50 ELSE 10 END)',
            $titleExpr,
            $titleExpr,
            $escapeClause
        );

        $sql = sprintf(
            'SELECT `t`.`id`, %s AS `_title`, %s%s, %s AS `_is_assigned`, 1 AS `_is_accessible`, %s AS `_score` '
            . 'FROM %s AS `t` WHERE %s ORDER BY `_is_assigned` DESC, `_score` DESC, `t`.`id` DESC LIMIT %d',
            $titleExpr,
            implode(', ', $plan['selectCols']),
            $this->buildOwnershipVerificationColumns($plan['table']),
            $assignedExpr,
            $scoreExpr,
            SqlIdentifierValidator::quote($plan['table']),
            implode(' AND ', $whereParts),
            max(1, min(100, $query->limitPerModule))
        );

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log(sprintf(
                '[SqlSearchRepository] Query failed for module "%s": %s',
                $plan['scoped']->name,
                $e->getMessage()
            ));
            throw SearchException::queryFailed($plan['scoped']->name, $e);
        }
    }

    /**
     * @param list<FieldMetadata> $fields
     * @return array{scoped: ModuleMetadata, table: string, readable: list<FieldMetadata>,
     *     titleField: FieldMetadata, searchExprs: list<string>, selectCols: list<string>}|null
     */
    private function prepareSearchPlan(
        PermissionGuard $guard,
        ModuleMetadata $module,
        array $fields,
        PermissionContext $context
    ): ?array {
        if (!$context->isAuthenticated() || $module->tableName === '' || $fields === []) {
            return null;
        }
        $scoped = $module->withTableAlias('t');
        if ($this->tablePrefix !== '' && preg_match('/^[phcsau]_/', $scoped->tableName) !== 1) {
            $scoped = $scoped->withTableName($this->tablePrefix . $scoped->tableName);
        }
        $readable = SqlIdentifierValidator::isValid($scoped->tableName)
            ? $this->filterReadableValidFields($guard, $fields, $module, $context)
            : [];

        $searchExprs = [];
        $selectCols = [];
        foreach ($readable as $f) {
            $expr = $this->resolveFieldSqlExpression($f);
            if ($expr !== '') {
                $searchExprs[] = $expr;
                $qKey = SqlIdentifierValidator::quote($f->fieldKey);
                $selectCols[] = $expr === '`t`.' . $qKey ? $expr : sprintf('%s AS %s', $expr, $qKey);
            }
        }

        return $searchExprs === [] ? null : [
            'scoped'      => $scoped,
            'table'       => $scoped->tableName,
            'readable'    => $readable,
            'titleField'  => $this->hydrator->resolveTitleField($readable),
            'searchExprs' => $searchExprs,
            'selectCols'  => $selectCols,
        ];
    }

    /**
     * @param list<FieldMetadata> $fields
     * @return list<FieldMetadata>
     */
    private function filterReadableValidFields(
        PermissionGuard $guard,
        array $fields,
        ModuleMetadata $module,
        PermissionContext $ctx
    ): array {
        return array_values(array_filter(
            $fields,
            fn(FieldMetadata $f): bool => $this->isReadableSearchField($guard, $f, $module->name, $ctx)
        ));
    }

    private function isReadableSearchField(
        PermissionGuard $guard,
        FieldMetadata $field,
        string $moduleName,
        PermissionContext $ctx
    ): bool {
        if (
            !SqlIdentifierValidator::isValid($field->fieldKey)
            || !$guard->canField($ctx, $moduleName, $field->fieldKey, 'read')
        ) {
            return false;
        }
        foreach ($field->isVirtual() ? $field->getCompositeFields() : [] as $col) {
            if (!SqlIdentifierValidator::isValid($col) || !$guard->canField($ctx, $moduleName, $col, 'read')) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $params
     * @return list<string>
     */
    private function buildSecurityWhereClauses(
        PermissionGuard $guard,
        ModuleMetadata $scopedModule,
        string $effectiveTable,
        PermissionContext $context,
        array &$params
    ): array {
        $where = [];
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $effectiveTable);
        if ($cols === [] || isset($cols['special_access'])) {
            $where[] = '`t`.`special_access` = 1';
        } elseif (isset($cols['deleted'])) {
            $where[] = '`t`.`deleted` = 0';
        }

        $isHelpdesk = str_starts_with($effectiveTable, 'h_') || $context->actorTierId === 2;
        if ($isHelpdesk && ($cols === [] || isset($cols['company_id']))) {
            if ($context->actorCompanyId !== null && $context->actorCompanyId > 0) {
                $where[] = '`t`.`company_id` = :sr_hd_cid';
                $params[':sr_hd_cid'] = $context->actorCompanyId;
            } elseif (
                !$guard->canRecord($context, ['company_id' => -1, 'module_name' => $scopedModule->name], 'read')
            ) {
                $where[] = '1 = 0';
            }
        }

        $canViewHidden = $guard->canView($context, 'hidden_record', $scopedModule->name);
        if ($guard->shouldApplyOwnerScope($scopedModule, $context)) {
            $where[] = $this->securityFilterBuilder->buildOwnerCondition($scopedModule, $context, $params);
        } elseif ($scopedModule->hasOwnerScope() && !$canViewHidden) {
            $where[] = $this->securityFilterBuilder->buildPublicModuleHiddenProtectionCondition(
                $scopedModule,
                $context,
                $params
            );
        }

        return $where;
    }

    private function buildOwnershipVerificationColumns(string $effectiveTable): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $effectiveTable);
        $extra = [];
        foreach (['owner', 'co_owners', 'company_id', 'special_access', 'updated_at'] as $col) {
            if (isset($cols[$col])) {
                $extra[] = '`t`.' . SqlIdentifierValidator::quote($col);
            }
        }

        return $extra !== [] ? ', ' . implode(', ', $extra) : '';
    }

    private function resolveFieldSqlExpression(FieldMetadata $field): string
    {
        if ($field->isVirtual()) {
            $parts = [];
            foreach ($field->getCompositeFields() as $col) {
                if (SqlIdentifierValidator::isValid($col)) {
                    $parts[] = sprintf("NULLIF(`t`.%s, '')", SqlIdentifierValidator::quote($col));
                }
            }
            if ($parts !== []) {
                return "CONCAT_WS(' ', " . implode(', ', $parts) . ')';
            }
            if ($field->columnExpression !== '' && SqlIdentifierValidator::isValid($field->columnExpression)) {
                return '`t`.' . SqlIdentifierValidator::quote($field->columnExpression);
            }
        }

        return SqlIdentifierValidator::isValid($field->fieldKey)
            ? '`t`.' . SqlIdentifierValidator::quote($field->fieldKey)
            : '';
    }

    /** @param array<string, mixed> $params */
    private function buildAssignedSelectExpression(
        ModuleMetadata $module,
        PermissionContext $context,
        array &$params,
        string $driver
    ): string {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $module->tableName);
        if (!$context->isAuthenticated() || !$module->hasOwnerScope() || ($cols !== [] && !isset($cols['owner']))) {
            return '0';
        }
        if ($driver === 'sqlite') {
            $params[':dir_owner_uid1'] = $context->actorUserId;

            return '(CASE WHEN `t`.`owner` = :dir_owner_uid1 THEN 1 ELSE 0 END)';
        }
        $cond = $this->securityFilterBuilder->buildDirectOwnerOnlyCondition($module, $context, $params);

        return sprintf('(CASE WHEN %s THEN 1 ELSE 0 END)', $cond);
    }
}
