<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use PDO;
use App\Core\Engine\Domain\Model\{FieldMetadata, ModuleMetadata, PermissionContext};
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Builds and executes security-scoped relational, user, and structure faceted option queries
 * enforcing `special_access = 1`, CBAC `canView()`, Helpdesk `company_id` isolation, and owner scope.
 *
 * @package App\Core\Engine\Infrastructure\Repository
 */
final readonly class SqlFacetedRelationQueryHelper
{
    private const string COL_COMPANY_ID = 'company_id';
    private const string COL_SPECIAL_ACCESS = 'special_access';
    private const string COL_OWNER = 'owner';
    private const string COND_REL_AVAILABLE = 'rel.`special_access` = 1';
    private const string COND_AVAILABLE = '`special_access` = 1';
    private const string COND_FAIL_CLOSED = '1 = 0';
    private const string SQL_AND = ' AND ';

    private const int MAX_FACET_OPTIONS = 50;

    private SecurityFilterClauseBuilder $securityFilterBuilder;

    public function __construct(
        private PDO $pdo,
        private string $tablePrefix,
        private ?PermissionGuard $guard = null,
        ?SecurityFilterClauseBuilder $securityFilterBuilder = null,
    ) {
        $this->securityFilterBuilder = $securityFilterBuilder ?? new SecurityFilterClauseBuilder(pdo: $pdo);
    }

    /** @return array<int, array{id: int, label: string, is_active?: int}> */
    public function resolveRelationOptions(
        FieldMetadata $field, ?ModuleMetadata $module, ?PermissionContext $context
    ): array {
        $relTable = (string) ($field->relationTable ?? '');
        $relKey = (string) ($field->relationKey ?? '');
        if (
            $context === null || !$context->isAuthenticated() || $this->guard === null
            || ($module !== null && $module->name === '')
            || !$this->isRelationTableAllowed($relTable, $relKey, $context)
        ) {
            return [];
        }
        $targetModuleName = self::extractModuleNameFromTable($relTable);

        return $this->guard->canView($context, 'module', $targetModuleName)
            ? $this->queryScopedRelationRows($field, $relTable, $relKey, $targetModuleName, $context)
            : [];
    }

    /** @return array{0: string, 1: array<string, int>, 2: bool} */
    public function buildDirectoryScopeClause(
        string $table, string $effectivePrefix, string $moduleName,
        ?PermissionContext $context, bool $matchSelfById = false
    ): array {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $where = ($cols === [] || isset($cols[self::COL_SPECIAL_ACCESS])) ? [self::COND_AVAILABLE] : [];
        $params = [];

        if ($context === null) {
            return TierAccessPolicy::hasCompanyIsolationForPrefix($effectivePrefix)
                ? [self::COND_FAIL_CLOSED, [], false]
                : [implode(self::SQL_AND, $where), [], true];
        }
        $canViewDir = ($context->isAuthenticated() && $this->guard !== null)
            ? $this->guard->canView($context, 'module', $moduleName)
            : null;
        if ($canViewDir === null || (!$canViewDir && !$matchSelfById)) {
            return [self::COND_FAIL_CLOSED, [], false];
        }

        return $this->resolveAuthenticatedDirectoryScope(
            $cols, $where, $effectivePrefix, $moduleName, $context, $canViewDir, $matchSelfById
        );
    }

    /**
     * @param array<string, mixed> $cols
     * @param list<string>         $where
     * @return array{0: string, 1: array<string, int>, 2: bool}
     */
    private function resolveAuthenticatedDirectoryScope(
        array $cols, array $where, string $effectivePrefix,
        string $moduleName, PermissionContext $context, bool $canViewDir, bool $matchSelfById
    ): array {
        $params = [];
        $isIsolated = TierAccessPolicy::hasCompanyIsolationForPrefix($effectivePrefix)
            || TierAccessPolicy::hasCompanyIsolationForContext($context);
        if ($isIsolated) {
            if (!$canViewDir) {
                $this->appendOwnerDirectoryFilter($cols, $where, $params, $context, true);
            }
            return $this->applyHelpdeskDirectoryScope($cols, $where, $params, $moduleName, $context);
        }
        $restrictToSelf = (!$canViewDir || $context->ownerScopeEnabled)
            && $this->guard !== null
            && !$this->guard->canTool($context, 'global_directory_scope');
        if ($restrictToSelf) {
            $this->appendOwnerDirectoryFilter($cols, $where, $params, $context, $matchSelfById);
        }

        return [implode(self::SQL_AND, $where), $params, true];
    }

    /**
     * @param array<string, mixed> $cols
     * @param list<string>         $where
     * @param array<string, int>   $params
     * @return array{0: string, 1: array<string, int>, 2: bool}
     */
    private function applyHelpdeskDirectoryScope(
        array $cols, array $where, array $params, string $moduleName, PermissionContext $context
    ): array {
        if ($this->guard !== null && $this->guard->canView($context, 'all_companies', $moduleName)) {
            return [implode(self::SQL_AND, $where), $params, true];
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0 || !isset($cols[self::COL_COMPANY_ID])) {
            return [self::COND_FAIL_CLOSED, [], false];
        }
        $where[] = '`company_id` = :hd_company_id';
        $params[':hd_company_id'] = $context->actorCompanyId;

        return [implode(self::SQL_AND, $where), $params, true];
    }

    /** @param array<string, mixed> $cols @param list<string> $where @param array<string, int> $params */
    private function appendOwnerDirectoryFilter(
        array $cols, array &$where, array &$params, PermissionContext $context, bool $matchSelfById
    ): void {
        if ($matchSelfById) {
            $where[] = isset($cols[self::COL_OWNER]) ? '(`id` = :dir_uid OR `owner` = :dir_oid)' : '`id` = :dir_uid';
            $params[':dir_uid'] = $context->actorUserId;
            if (isset($cols[self::COL_OWNER])) {
                $params[':dir_oid'] = $context->actorUserId;
            }
            return;
        }
        if (isset($cols[self::COL_OWNER])) {
            $where[] = '`owner` = :dir_oid';
            $params[':dir_oid'] = $context->actorUserId;
        }
    }

    /** @return array<int, array{id: int, label: string, is_active?: int}> */
    private function queryScopedRelationRows(
        FieldMetadata $field, string $relTable, string $relKey, string $targetModuleName, PermissionContext $context
    ): array {
        $labelExpr = $this->resolveRelationLabelExpression($field);
        if ($labelExpr === null) {
            return [];
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $relTable);
        [$whereSql, $params, $allowed] = $this->buildRelationWhereClause($relTable, $targetModuleName, $cols, $context);
        if (!$allowed) {
            return [];
        }
        $isUserOrStructure = str_ends_with($relTable, 'mod_users_records')
            || str_ends_with($relTable, 'mod_structure_records');
        $hasStatusAndAccess = isset($cols['status'], $cols[self::COL_SPECIAL_ACCESS]);
        $activeSelect = ($isUserOrStructure && $hasStatusAndAccess)
            ? ', (CASE WHEN rel.`status` = \'active\' AND rel.`special_access` = 1 THEN 1 ELSE 0 END) AS `is_active`'
            : '';
        $sortExpr = $this->resolveSargableOrderExpression($field, $labelExpr, $cols);
        $orderBy = ($activeSelect !== '' ? 'ORDER BY `is_active` DESC, ' : 'ORDER BY ') . $sortExpr;
        $sql = sprintf(
            'SELECT rel.%s AS `id`, %s AS `label`%s FROM %s rel%s %s LIMIT %d',
            SqlIdentifierValidator::quote($relKey),
            $labelExpr,
            $activeSelect,
            SqlIdentifierValidator::quote($relTable),
            $whereSql !== '' ? ' WHERE ' . $whereSql : '',
            $orderBy,
            self::MAX_FACET_OPTIONS
        );

        return $this->executePreparedRelationQuery($sql, $params);
    }

    /** @param array<string, mixed> $cols */
    private function resolveSargableOrderExpression(FieldMetadata $field, string $labelExpr, array $cols): string
    {
        $rawLabel = (string) ($field->relationLabel ?? '');
        if (!str_contains($rawLabel, ',')) {
            return $labelExpr . ' ASC';
        }
        $orderParts = [];
        foreach (array_map('trim', explode(',', $rawLabel)) as $col) {
            if (SqlIdentifierValidator::isValid($col) && ($cols === [] || isset($cols[$col]))) {
                $orderParts[] = 'rel.' . SqlIdentifierValidator::quote($col) . ' ASC';
            }
        }

        return $orderParts !== [] ? implode(', ', $orderParts) : ($labelExpr . ' ASC');
    }

    /**
     * @param array<string, mixed> $cols
     * @return array{0: string, 1: array<string, mixed>, 2: bool}
     */
    private function buildRelationWhereClause(
        string $relTable, string $targetModuleName, array $cols, PermissionContext $context
    ): array {
        $where = ($cols === [] || isset($cols[self::COL_SPECIAL_ACCESS])) ? [self::COND_REL_AVAILABLE] : [];
        $params = [];
        $isIsolatedScope = TierAccessPolicy::hasCompanyIsolationForContext($context)
            || TierAccessPolicy::hasCompanyIsolationForTable($relTable);
        if (
            $isIsolatedScope
            && !$this->appendHelpdeskRelationFilter($relTable, $cols, $targetModuleName, $context, $where, $params)
        ) {
            return [self::COND_FAIL_CLOSED, [], false];
        }
        $this->appendOwnerRelationFilter($relTable, $targetModuleName, $cols, $context, $where, $params);

        return [implode(self::SQL_AND, $where), $params, true];
    }

    /** @param array<string, mixed> $cols @param list<string> $where @param array<string, mixed> $params */
    private function appendHelpdeskRelationFilter(
        string $relTable, array $cols, string $targetModuleName,
        PermissionContext $context, array &$where, array &$params
    ): bool {
        if ($this->guard !== null && $this->guard->canView($context, 'all_companies', $targetModuleName)) {
            return true;
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            return false;
        }
        $filterCol = null;
        if (isset($cols[self::COL_COMPANY_ID])) {
            $filterCol = self::COL_COMPANY_ID;
        } elseif (str_ends_with($relTable, 'mod_companies_records')) {
            $filterCol = 'id';
        }
        if ($filterCol !== null) {
            $where[] = sprintf('rel.%s = :hd_rel_company_id', SqlIdentifierValidator::quote($filterCol));
            $params[':hd_rel_company_id'] = $context->actorCompanyId;
        }

        return $filterCol !== null;
    }

    /** @param array<string, mixed> $cols @param list<string> $where @param array<string, mixed> $params */
    private function appendOwnerRelationFilter(
        string $relTable, string $targetModuleName, array $cols,
        PermissionContext $context, array &$where, array &$params
    ): void {
        if (!$context->ownerScopeEnabled || $this->guard === null) {
            return;
        }
        $targetModule = $this->synthesizeTargetModule($relTable, $targetModuleName);
        $skipUserGlobal = str_ends_with($relTable, 'mod_users_records')
            && $this->guard->canTool($context, 'global_directory_scope');
        if (!$this->guard->shouldApplyOwnerScope($targetModule, $context) || $skipUserGlobal) {
            return;
        }

        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $userOwnersTable = $this->resolveTargetPrefix($relTable) . 'core_access_user_owners';
        if (
            $driver !== 'sqlite'
            && isset($cols[self::COL_OWNER], $cols[self::COL_SPECIAL_ACCESS])
            && SqlTableSchemaHelper::hasColumn($this->pdo, $userOwnersTable, 'user_id')
        ) {
            $where[] = '(' . $this->securityFilterBuilder->buildOwnerCondition($targetModule, $context, $params) . ')';
            return;
        }

        $this->appendDirectOwnerFallback($relTable, $cols, $context, $where, $params);
    }

    /** @param array<string, mixed> $cols @param list<string> $where @param array<string, mixed> $params */
    private function appendDirectOwnerFallback(
        string $relTable, array $cols, PermissionContext $context, array &$where, array &$params
    ): void {
        if (!isset($cols[self::COL_OWNER])) {
            if (str_ends_with($relTable, 'mod_users_records')) {
                $where[] = 'rel.`id` = :rel_owner_uid';
                $params[':rel_owner_uid'] = $context->actorUserId;
            }
            return;
        }
        $parts = ['rel.`owner` = :rel_owner_uid'];
        $params[':rel_owner_uid'] = $context->actorUserId;
        if (isset($cols['owner_type']) && $context->actorStructureIds !== []) {
            $placeholders = [];
            foreach (array_values($context->actorStructureIds) as $idx => $sid) {
                $ph = ":rel_sid_{$idx}";
                $placeholders[] = $ph;
                $params[$ph] = $sid;
            }
            $parts[] = "(rel.`owner_type` = 'structure' AND rel.`owner` IN (" . implode(', ', $placeholders) . '))';
        }
        $where[] = '(' . implode(' OR ', $parts) . ')';
    }

    private function isRelationTableAllowed(string $relTable, string $relKey, PermissionContext $context): bool
    {
        if (!SqlIdentifierValidator::isValid($relTable) || !SqlIdentifierValidator::isValid($relKey)) {
            return false;
        }
        $actorTier = $context->actorTierId > 0 ? AppTier::tryFromTierId($context->actorTierId) : null;
        $relPrefix = TierRegistry::extractTablePrefix($relTable);
        $tierAllowed = ($actorTier === null || $actorTier->isControlPlane() || $relPrefix === null)
            || $relPrefix === $actorTier->prefix();

        return $tierAllowed && SqlTableSchemaHelper::tableExists($this->pdo, $relTable);
    }

    private function resolveRelationLabelExpression(FieldMetadata $field): ?string
    {
        $rawLabel = (string) ($field->relationLabel ?? '');
        if (!str_contains($rawLabel, ',')) {
            $relCol = trim($rawLabel);
            return SqlIdentifierValidator::isValid($relCol) ? 'rel.' . SqlIdentifierValidator::quote($relCol) : null;
        }
        $validCols = array_values(array_filter(
            array_map('trim', explode(',', $rawLabel)),
            [SqlIdentifierValidator::class, 'isValid']
        ));
        if ($validCols === []) {
            return null;
        }
        $concatParts = array_map(
            static fn(string $c): string => 'COALESCE(rel.' . SqlIdentifierValidator::quote($c) . ", '')",
            $validCols
        );

        return strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite'
            ? 'TRIM(' . implode(" || ' ' || ", $concatParts) . ')'
            : sprintf("TRIM(CONCAT_WS(' ', %s))", implode(', ', $concatParts));
    }

    /** @param array<string, mixed> $params @return array<int, array{id: int, label: string, is_active?: int}> */
    private function executePreparedRelationQuery(string $sql, array $params): array
    {
        $rows = [];
        try {
            $stmt = $this->pdo->prepare($sql);
            if ($stmt !== false) {
                $stmt->execute($params);
                /** @var array<int, array{id: int, label: string, is_active?: int}> $rows */
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $stmt->closeCursor();
            }
        } catch (Exception $e) {
            error_log('Relation query failed: ' . $e->getMessage());
        }

        return $rows;
    }

    private function resolveTargetPrefix(string $relTable): string
    {
        return TierRegistry::extractTablePrefix(strtolower($relTable)) ?? $this->tablePrefix;
    }

    private function synthesizeTargetModule(string $relTable, string $targetModuleName): ModuleMetadata
    {
        $tier = AppTier::tryFromPrefix($this->resolveTargetPrefix($relTable)) ?? AppTier::controlPlane();

        return new ModuleMetadata(
            id: 0, type: 'crud', name: $targetModuleName, label: $targetModuleName,
            routeUrl: '/' . $targetModuleName, apiEndpoint: '/api/v1/engine/' . $targetModuleName,
            iconClass: ModuleMetadata::DEFAULT_ICON, version: '1.0.0', isActive: true,
            description: '', tableName: $relTable, tableAlias: 'rel', primaryKey: 'id', tier: $tier->value
        );
    }

    private static function extractModuleNameFromTable(string $tableName): string
    {
        $prefix = TierRegistry::extractTablePrefix($tableName);
        $rest = $prefix !== null ? substr($tableName, strlen($prefix)) : $tableName;
        $stripped = (string) preg_replace('/^(?:mod|core|logs)_/', '', $rest);

        return (string) preg_replace('/_records$/', '', $stripped);
    }
}
