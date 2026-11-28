<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Relation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * Builds fail-closed SQL security, lifecycle, exclusion, and LIKE predicates
 * for relation autocomplete option queries.
 *
 * @package App\Core\Engine\Application\Service\Relation
 */
final readonly class RelationOptionsQueryBuilder
{
    /** @var list<string> */
    private const array SEARCHABLE_FIELD_KEYS = [
        'first_name', 'last_name', 'name', 'title', 'email', 'tax_identifier',
        'job_title', 'product_name', 'service_name', 'digital_name', 'sold_item_name', 'sku', 'identifier',
    ];

    private SecurityFilterClauseBuilder $securityBuilder;

    public function __construct(
        private PDO $pdo,
        private ?PermissionGuard $guard = null,
        ?SecurityFilterClauseBuilder $securityBuilder = null,
    ) {
        $this->securityBuilder = $securityBuilder ?? new SecurityFilterClauseBuilder(null, null, $pdo);
    }

    /**
     * Appends active lifecycle (`special_access = 1`), Helpdesk company isolation,
     * and owner/hidden-record visibility predicates.
     *
     * @param array<FieldMetadata> $fields
     * @param list<string>         $conditions
     * @param array<string, mixed> $params
     */
    public function appendSecurityAndLifecycleConditions(
        string $tableName,
        ModuleMetadata $module,
        array $fields,
        PermissionContext $context,
        array &$conditions,
        array &$params,
    ): void {
        if ($this->guard === null || !$context->isAuthenticated()) {
            $conditions[] = '1 = 0';

            return;
        }

        $accessCol = $this->resolveLifecycleColumn($tableName, $fields);
        if ($accessCol !== null) {
            $conditions[] = 't.' . SqlIdentifierValidator::quote($accessCol) . ' = 1';
        }

        if (!$this->appendHelpdeskCompanyFilter($tableName, $module, $fields, $context, $conditions, $params)) {
            return;
        }

        $targetWithAlias = $module->withTableAlias('t');
        $hasOwner = array_any($fields, static fn(FieldMetadata $f): bool => $f->fieldKey === 'owner')
            || SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'owner');
        $effectiveAccessCol = $accessCol ?? 'special_access';

        if ($this->guard->shouldApplyOwnerScope($module, $context)) {
            $conditions[] = $this->securityBuilder->buildOwnerCondition(
                $targetWithAlias,
                $context,
                $params,
                $effectiveAccessCol
            );
        } elseif (!$this->guard->canView($context, 'hidden_record', $module->name)) {
            $conditions[] = $this->securityBuilder->buildPublicModuleHiddenProtectionCondition(
                $targetWithAlias,
                $context,
                $params,
                $effectiveAccessCol,
                $hasOwner
            );
        }
    }

    /**
     * Appends `t.id NOT IN (...)` exclusion predicate.
     *
     * @param array<int>           $excludedIds
     * @param list<string>         $conditions
     * @param array<string, mixed> $params
     */
    public function appendExcludedIdsCondition(array $excludedIds, array &$conditions, array &$params): void
    {
        if ($excludedIds === []) {
            return;
        }

        $inPlaceholders = [];
        foreach (array_values($excludedIds) as $idx => $exId) {
            $pName = ':ex_' . $idx;
            $inPlaceholders[] = $pName;
            $params[$pName] = (int) $exId;
        }
        $conditions[] = 't.`id` NOT IN (' . implode(', ', $inPlaceholders) . ')';
    }

    /**
     * Builds escaped general search LIKE predicates across readable target fields.
     *
     * @param array<FieldMetadata> $fields
     * @param array<string, mixed> $params
     */
    public function buildSearchQueryConditions(
        string $tableName,
        string $query,
        array $fields,
        array &$params,
    ): ?string {
        if ($query === '') {
            return null;
        }

        $searchClauses = ['t.`id` = :q_exact'];
        $params[':q_exact'] = is_numeric($query) ? (int) $query : 0;
        $escapedQuery = '%' . SqlParameterSanitizer::escapeLikeWildcards($query) . '%';
        $escapeSuffix = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? " ESCAPE '\\'" : '';

        foreach ($fields as $field) {
            if (
                ($field->isTitleField() || in_array($field->fieldKey, self::SEARCHABLE_FIELD_KEYS, true))
                && SqlIdentifierValidator::isValid($field->fieldKey)
                && SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, $field->fieldKey)
            ) {
                $clauseParam = ':q_' . $field->fieldKey;
                $searchClauses[] = sprintf(
                    't.%s LIKE %s%s',
                    SqlIdentifierValidator::quote($field->fieldKey),
                    $clauseParam,
                    $escapeSuffix
                );
                $params[$clauseParam] = $escapedQuery;
            }
        }

        return '(' . implode(' OR ', $searchClauses) . ')';
    }

    /**
     * @param array<FieldMetadata> $fields
     */
    private function resolveLifecycleColumn(string $tableName, array $fields): ?string
    {
        $hasSpecial = array_any($fields, static fn(FieldMetadata $f): bool => $f->fieldKey === 'special_access')
            || SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'special_access');
        if ($hasSpecial) {
            return 'special_access';
        }

        $hasRecordStatus = array_any($fields, static fn(FieldMetadata $f): bool => $f->fieldKey === 'record_status')
            || SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'record_status');

        return $hasRecordStatus ? 'record_status' : null;
    }

    /**
     * @param array<FieldMetadata> $fields
     * @param list<string>         $conditions
     * @param array<string, mixed> $params
     */
    private function appendHelpdeskCompanyFilter(
        string $tableName,
        ModuleMetadata $module,
        array $fields,
        PermissionContext $context,
        array &$conditions,
        array &$params,
    ): bool {
        if (
            $this->guard === null
            || $context->actorTierId !== 2
            || $this->guard->canView($context, 'all_companies', $module->name)
        ) {
            return true;
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            $conditions[] = '1 = 0';

            return false;
        }

        $hasCompanyField = array_any($fields, static fn(FieldMetadata $f): bool => $f->fieldKey === 'company_id');
        if ($hasCompanyField || SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'company_id')) {
            $conditions[] = 't.`company_id` = :_rel_hd_company_id';
            $params[':_rel_hd_company_id'] = $context->actorCompanyId;
        }

        return true;
    }
}
