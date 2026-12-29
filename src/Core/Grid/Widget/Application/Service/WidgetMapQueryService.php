<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Query\Clause\UniversalFilterClauseBuilder;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\GridRequest;
use App\Core\Grid\Widget\Domain\Repository\WidgetMapQueryRepositoryInterface;
use App\Core\Grid\Widget\Infrastructure\Repository\SqlWidgetMapQueryRepository;
use Exception;
use PDO;

/**
 * Executes map point SQL queries for direct and relational geo modules with CBAC/BOLA enforcement.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class WidgetMapQueryService
{
    private const string SOURCE_DIRECT = 'direct';
    private const string SQL_DENY_ALL = WidgetMapSecuritySqlBuilder::SQL_DENY_ALL;
    private const int DEFAULT_LIMIT = 250;
    private const int MAX_LIMIT = 1000;

    private WidgetMapQueryRepositoryInterface $mapRepository;
    private WidgetMapSecuritySqlBuilder $securitySqlBuilder;
    private WidgetMapIpGeoQueryHelper $ipGeoHelper;

    public function __construct(
        PDO|WidgetMapQueryRepositoryInterface $pdo,
        private MetadataRepositoryInterface  $metadataRepository,
        private UniversalFilterClauseBuilder $filterBuilder,
        private WidgetMapPointFormatter      $formatter,
        private ?PermissionGuard             $guard = null,
        ?WidgetMapSecuritySqlBuilder         $securitySqlBuilder = null,
    ) {
        $this->mapRepository = $pdo instanceof WidgetMapQueryRepositoryInterface
            ? $pdo
            : new SqlWidgetMapQueryRepository($pdo);
        $this->securitySqlBuilder = $securitySqlBuilder ?? new WidgetMapSecuritySqlBuilder($pdo);
        $this->ipGeoHelper = new WidgetMapIpGeoQueryHelper(
            $this->mapRepository,
            $this->formatter,
            $this->securitySqlBuilder
        );
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws PermissionDeniedException
     */
    public function dispatchMapQuery(string $moduleName, array $params, PermissionContext $context): array
    {
        $guard = $this->assertAuthenticatedWithGuard($context);
        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $module = $this->metadataRepository->findModule($moduleName);
        $guard->assertReadAccess($module, $context);
        if (!$guard->canView($context, $module->name, $module->name)) {
            throw new PermissionDeniedException(sprintf('Access denied to module "%s".', $module->name));
        }

        $allFields = $this->metadataRepository->findFields($module->id);
        $fields = array_values(array_filter(
            $allFields,
            static fn(FieldMetadata $f): bool => $guard->canField($context, $module->name, $f->fieldKey, 'read')
        ));
        $params['_security_fields'] = $allFields;
        $geoSource = (string) ($params['geo_source'] ?? self::SOURCE_DIRECT);
        $limit = max(1, min(self::MAX_LIMIT, (int) ($params['limit'] ?? self::DEFAULT_LIMIT)));

        return match ($geoSource) {
            self::SOURCE_DIRECT => $this->queryDirectMapPoints($module, $fields, $params, $context, $limit),
            WidgetMapSourceResolver::SOURCE_IP_GEO => $this->ipGeoHelper->queryIpGeoPoints(
                $module, $fields, $params, $context, $guard, $this, $limit
            ),
            default => $this->queryRelationalMapPoints($module, $fields, $geoSource, $params, $context, $limit),
        };
    }

    /**
     * Queries coordinates directly from the module's primary table.
     *
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $params
     * @return array<string, mixed>
     * @throws PermissionDeniedException
     */
    public function queryDirectMapPoints(
        ModuleMetadata    $module,
        array             $fields,
        array             $params,
        PermissionContext $context,
        int               $limit
    ): array {
        $guard = $this->assertAuthenticatedWithGuard($context);
        if (!$this->securitySqlBuilder->canReadCoordinates($guard, $context, $module->name)) {
            return $this->formatter->buildEmptyMapResult($module->name);
        }

        $alias = $module->tableAlias !== '' ? $module->tableAlias : 'main';
        $safeTable = SqlIdentifierValidator::quote($module->tableName);
        $safeAlias = SqlIdentifierValidator::quote($alias);
        $titleExpr = $this->resolveTitleExpression($alias, $fields, $params);
        $addressSelect = $this->securitySqlBuilder->buildAddressSelectSql($guard, $context, $module->name, $safeAlias);
        $routeUrl = $module->routeUrl !== '' ? $module->routeUrl : ('/' . str_replace('_', '-', $module->name));

        $sql = "SELECT {$safeAlias}.`id` AS `id`,
                       {$safeAlias}.`address_latitude` AS `latitude`,
                       {$safeAlias}.`address_longitude` AS `longitude`,
                       {$addressSelect},
                       {$titleExpr} AS `title`
                FROM {$safeTable} AS {$safeAlias}
                WHERE {$safeAlias}.`address_latitude` IS NOT NULL
                  AND {$safeAlias}.`address_latitude` != 0
                  AND {$safeAlias}.`address_longitude` IS NOT NULL
                  AND {$safeAlias}.`address_longitude` != 0";

        $bindings = [];
        $sql .= $this->buildFilterConditions($module, $fields, $params, $context, $bindings);
        $sql .= $this->securitySqlBuilder->buildDirectTableGuardsSql($module, $safeAlias, $context, $guard, $bindings);
        $sql .= ' LIMIT :query_limit';

        return $this->executeMapStatement($sql, $bindings, $limit, $module->name, $routeUrl, $params);
    }

    /**
     * Queries coordinates through a foreign key relationship to an address-bearing module.
     *
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $params
     * @return array<string, mixed>
     * @throws PermissionDeniedException
     */
    public function queryRelationalMapPoints(
        ModuleMetadata    $module,
        array             $fields,
        string            $fieldKey,
        array             $params,
        PermissionContext $context,
        int               $limit
    ): array {
        $guard = $this->assertAuthenticatedWithGuard($context);
        $relField = array_find($fields, static fn(FieldMetadata $f): bool => $f->fieldKey === $fieldKey);
        $relModule = ($relField !== null
            && $relField->relationTable !== null
            && $relField->relationModule !== null
            && $relField->relationModule !== ''
            && $guard->canField($context, $module->name, $relField->fieldKey, 'read'))
            ? $this->resolveAuthorizedRelatedModule($relField->relationModule, $context, $guard)
            : null;
        if ($relField === null || $relField->relationTable === null || $relModule === null) {
            return $this->formatter->buildEmptyMapResult($module->name);
        }

        $alias = $module->tableAlias !== '' ? $module->tableAlias : 'main';
        $safeMainTable = SqlIdentifierValidator::quote($module->tableName);
        $safeAlias = SqlIdentifierValidator::quote($alias);
        $safeRelTable = SqlIdentifierValidator::quote($relField->relationTable);
        $safeRelKey = SqlIdentifierValidator::quote($relField->relationKey ?? 'id');
        $safeFkCol = SqlIdentifierValidator::quote($relField->fieldKey);
        $titleExpr = $this->resolveTitleExpression($alias, $fields, $params);
        $addressSelect = $this->securitySqlBuilder->buildAddressSelectSql(
            $guard,
            $context,
            $relModule->name,
            SqlIdentifierValidator::quote('rel'),
            true
        );
        $routeUrl = $module->routeUrl !== '' ? $module->routeUrl : ('/' . str_replace('_', '-', $module->name));

        $sql = "SELECT {$safeAlias}.`id` AS `id`,
                       `rel`.`address_latitude` AS `latitude`,
                       `rel`.`address_longitude` AS `longitude`,
                       {$addressSelect},
                       {$titleExpr} AS `title`
                FROM {$safeMainTable} AS {$safeAlias}
                INNER JOIN {$safeRelTable} AS `rel` ON `rel`.{$safeRelKey} = {$safeAlias}.{$safeFkCol}
                WHERE `rel`.`address_latitude` IS NOT NULL
                  AND `rel`.`address_latitude` != 0
                  AND `rel`.`address_longitude` IS NOT NULL
                  AND `rel`.`address_longitude` != 0";

        $bindings = [];
        $sql .= $this->buildFilterConditions($module, $fields, $params, $context, $bindings);
        $sql .= $this->securitySqlBuilder->buildDirectTableGuardsSql($module, $safeAlias, $context, $guard, $bindings);
        $sql .= $this->securitySqlBuilder->buildRelationalSecuritySql(
            $relModule,
            $relField->relationTable,
            $context,
            $guard,
            $bindings
        );
        $sql .= ' LIMIT :query_limit';

        return $this->executeMapStatement($sql, $bindings, $limit, $module->name, $routeUrl, $params);
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $params
     */
    public function findTitleColumn(array $fields, array $params): ?string
    {
        $customTitleField = (string) ($params['title_field'] ?? '');
        if ($customTitleField !== '') {
            $matchedCustom = array_find(
                $fields,
                static fn(FieldMetadata $f): bool => $f->fieldKey === $customTitleField
            );
            if ($matchedCustom !== null) {
                return $matchedCustom->fieldKey;
            }
        }

        $fieldKeys = array_map(static fn(FieldMetadata $f): string => $f->fieldKey, $fields);
        $candidates = ['name', 'subject', 'title', 'ticket_no', 'company_name', 'number'];

        return array_find($candidates, static fn(string $cand): bool => in_array($cand, $fieldKeys, true));
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $params
     */
    public function resolveTitleExpression(string $tableAlias, array $fields, array $params): string
    {
        $safeAlias = SqlIdentifierValidator::quote($tableAlias);
        $matchedCol = $this->findTitleColumn($fields, $params);
        if ($matchedCol !== null) {
            return "COALESCE({$safeAlias}." . SqlIdentifierValidator::quote($matchedCol) . ", '')";
        }

        $fieldKeys = array_map(static fn(FieldMetadata $f): string => $f->fieldKey, $fields);
        if (in_array('first_name', $fieldKeys, true) && in_array('last_name', $fieldKeys, true)) {
            return "TRIM(CONCAT(COALESCE({$safeAlias}.`first_name`, ''), ' ', COALESCE({$safeAlias}.`last_name`, '')))";
        }

        return "CONCAT('#', {$safeAlias}.`id`)";
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $params
     * @param array<string, mixed>      &$bindings
     * @throws PermissionDeniedException
     */
    public function buildFilterConditions(
        ModuleMetadata    $module,
        array             $fields,
        array             $params,
        PermissionContext $context,
        array             &$bindings
    ): string {
        $guard = $this->assertAuthenticatedWithGuard($context);
        $rawFilterId = $params['source_filter_id'] ?? $params['filter_id'] ?? null;
        $filterId = $rawFilterId !== null ? (int) $rawFilterId : null;
        $alias = $module->tableAlias !== '' ? $module->tableAlias : 'main';
        $safeAlias = SqlIdentifierValidator::quote($alias);
        $applyOwner = $guard->shouldApplyOwnerScope($module, $context);

        try {
            $filterSql = $this->buildSavedFilterSql(
                $module, $fields, $filterId, $params, $context, $applyOwner, $bindings
            );
        } catch (Exception $e) {
            error_log($e->getMessage());
            $filterSql = $this->securitySqlBuilder->buildFallbackSecuritySql(
                $module,
                $safeAlias,
                $filterId,
                $applyOwner,
                $context,
                $guard,
                $bindings
            );
        }

        if ($filterSql === self::SQL_DENY_ALL) {
            return self::SQL_DENY_ALL;
        }

        if ((string) ($params['user_scope'] ?? 'all') === 'owner_only' && $context->actorUserId > 0) {
            $filterSql .= " AND {$safeAlias}.`owner` = :actor_owner_id";
            $bindings[':actor_owner_id'] = $context->actorUserId;
        }

        return $filterSql;
    }

    private function assertAuthenticatedWithGuard(PermissionContext $context): PermissionGuard
    {
        if (!$context->isAuthenticated() || $context->actorUserId <= 0 || $this->guard === null) {
            throw new PermissionDeniedException(
                'Authentication and permission guard are required for map queries.'
            );
        }

        return $this->guard;
    }

    private function resolveAuthorizedRelatedModule(
        string $relModuleName,
        PermissionContext $context,
        PermissionGuard $guard
    ): ?ModuleMetadata {
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($relModuleName, $context);
            $relModule = $this->metadataRepository->findModule($relModuleName);
            $canAccess = $guard->canReadModule($relModule, $context)
                && $guard->canView($context, $relModule->name, $relModule->name)
                && $this->securitySqlBuilder->canReadCoordinates($guard, $context, $relModule->name);

            return $canAccess ? $relModule : null;
        } catch (Exception $e) {
            error_log('[WidgetMapQueryService] Related module authorization failed: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * @param array<string, mixed> $bindings
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function executeMapStatement(
        string $sql,
        array $bindings,
        int $limit,
        string $moduleName,
        string $routeUrl,
        array $params
    ): array {
        $rows = $this->mapRepository->executeMapPointQuery($sql, $bindings, $limit);

        return $this->formatter->formatMapPoints($rows, $moduleName, $routeUrl, $params);
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @param array<string, mixed>      $params
     * @param array<string, mixed>      $bindings
     */
    private function buildSavedFilterSql(
        ModuleMetadata    $module,
        array             $fields,
        ?int              $filterId,
        array             $params,
        PermissionContext $context,
        bool              $applyOwner,
        array             &$bindings,
    ): string {
        $filter = $this->metadataRepository->findFilter($module->id, $filterId);
        if ($filter->scope === 'private' && $filter->owner !== null && $filter->owner !== $context->actorUserId) {
            return self::SQL_DENY_ALL;
        }

        $columnFilters = WidgetMapIpGeoQueryHelper::extractColumnFilters($params);
        $secFields = is_array($params['_security_fields'] ?? null) && $params['_security_fields'] !== []
            ? $params['_security_fields']
            : $fields;
        [$whereClause, $filterParams] = $this->filterBuilder->withSecurityFields($secFields)->buildWhere(
            $module,
            $fields,
            $filter,
            new GridRequest(1, 100, filters: $columnFilters),
            $context,
            $applyOwner
        );

        $whereClause = (string) preg_replace('/^WHERE\s+/i', '', trim($whereClause));
        if ($whereClause === '') {
            return '';
        }

        foreach ($filterParams as $k => $v) {
            $bindings[$k] = $v;
        }

        return ' AND (' . $whereClause . ')';
    }
}
