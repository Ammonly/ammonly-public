<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Relation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Security\Support\CompanyIsolationKeyPolicy;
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
        'first_name', 'last_name', 'name', 'title', 'subject', 'email', 'phone', 'username', 'tax_identifier',
        'code', 'sku', 'identifier', 'job_title', 'product_name', 'service_name', 'digital_name', 'sold_item_name',
        'ticket_number', 'invoice_number', 'order_number', 'single_order_number', 'quote_number', 'contract_number',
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
     * Builds escaped general search LIKE predicates across readable target fields with multi-word tokenization.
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
        $trimmed = trim($query);
        if ($trimmed === '') {
            return null;
        }

        $searchableKeys = $this->collectSearchableFieldKeys($tableName, $fields);
        $escapeSuffix = SqlParameterSanitizer::likeEscapeClause($this->pdo);
        $tokens = array_slice(preg_split('/\s+/u', $trimmed, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 8);

        if (count($tokens) <= 1) {
            $token = $tokens[0] ?? $trimmed;
            $searchClauses = ['t.`id` = :q_exact'];
            $params[':q_exact'] = is_numeric($token) ? (int) $token : 0;
            $escapedQuery = '%' . SqlParameterSanitizer::escapeLikeWildcards($token) . '%';
            foreach ($searchableKeys as $key) {
                $clauseParam = ':q_' . $key;
                $searchClauses[] = sprintf(
                    't.%s LIKE %s%s', SqlIdentifierValidator::quote($key), $clauseParam, $escapeSuffix
                );
                $params[$clauseParam] = $escapedQuery;
            }

            return '(' . implode(' OR ', $searchClauses) . ')';
        }

        $tokenGroups = [];
        foreach ($tokens as $tIdx => $token) {
            $tokenOrs = [];
            if (is_numeric($token)) {
                $exactParam = ":q_exact_{$tIdx}";
                $tokenOrs[] = "t.`id` = {$exactParam}";
                $params[$exactParam] = (int) $token;
            }
            $escapedToken = '%' . SqlParameterSanitizer::escapeLikeWildcards($token) . '%';
            foreach ($searchableKeys as $key) {
                $clauseParam = ":q_{$tIdx}_{$key}";
                $tokenOrs[] = sprintf(
                    't.%s LIKE %s%s', SqlIdentifierValidator::quote($key), $clauseParam, $escapeSuffix
                );
                $params[$clauseParam] = $escapedToken;
            }
            if ($tokenOrs === []) {
                $fallbackParam = ":q_exact_{$tIdx}";
                $tokenOrs[] = "t.`id` = {$fallbackParam}";
                $params[$fallbackParam] = 0;
            }
            $tokenGroups[] = '(' . implode(' OR ', $tokenOrs) . ')';
        }

        return '(' . implode(' AND ', $tokenGroups) . ')';
    }

    /**
     * @param array<FieldMetadata> $fields
     * @return list<string>
     */
    private function collectSearchableFieldKeys(string $tableName, array $fields): array
    {
        $keys = [];
        foreach ($fields as $field) {
            if ($field->isEncrypted() || $field->isVirtual() || !SqlIdentifierValidator::isValid($field->fieldKey)) {
                continue;
            }
            $isCandidate = $field->isTitleField()
                || $field->isGlobalSearch
                || in_array($field->fieldKey, self::SEARCHABLE_FIELD_KEYS, true)
                || str_ends_with($field->fieldKey, '_number')
                || str_ends_with($field->fieldKey, '_no')
                || str_ends_with($field->fieldKey, '_code');
            if ($isCandidate && SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, $field->fieldKey)) {
                $keys[] = $field->fieldKey;
            }
        }

        return array_values(array_unique($keys));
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
            || !TierAccessPolicy::hasCompanyIsolationForContext($context)
            || $this->guard->canView($context, 'all_companies', $module->name)
        ) {
            return true;
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            $conditions[] = '1 = 0';

            return false;
        }

        $hasCompanyField = array_any($fields, static fn(FieldMetadata $f): bool => $f->fieldKey === 'company_id')
            || SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'company_id');
        $tenantCol = CompanyIsolationKeyPolicy::tenantColumn(
            $module->name,
            $hasCompanyField
        );
        if ($tenantCol !== null) {
            $conditions[] = 't.' . SqlIdentifierValidator::quote($tenantCol) . ' = :_rel_hd_company_id';
            $params[':_rel_hd_company_id'] = $context->actorCompanyId;
        }

        return true;
    }
}
