<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Query\Clause\UniversalFilterClauseBuilder;
use App\Core\Engine\Application\Query\RelationResolver;
use App\Core\Engine\Application\Query\UniversalQueryBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\GridRequest;
use App\Core\Grid\Widget\Application\Service\SavedFilterWidgetResolver;
use App\Core\Grid\Widget\Application\Service\WidgetDimensionResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Executes saved-filter mini-list queries for `FilterMiniListWidget` with strict tier scoping,
 * configurable columns, row limits, owner/ACL enforcement, and per-record quick links.
 *
 * @package App\Core\Grid\Widget\Application
 */
final readonly class FilterMiniListQueryService
{
    public const int DEFAULT_LIMIT = 10;
    public const int MAX_LIMIT = 50;
    public const int MAX_PAGE = 200;

    private SavedFilterWidgetResolver $filterResolver;
    private UniversalQueryBuilder $queryBuilder;

    public function __construct(
        private PDO $pdo,
        private MetadataRepositoryInterface $metadataRepository,
        private ?PermissionGuard $guard = null,
        ?UniversalQueryBuilder $queryBuilder = null,
        private ?string $tablePrefix = null,
        ?SavedFilterWidgetResolver $filterResolver = null,
    ) {
        $this->filterResolver = $filterResolver ?? new SavedFilterWidgetResolver(
            $this->pdo,
            $this->metadataRepository,
            $this->guard,
            $tablePrefix,
        );
        $this->queryBuilder = $queryBuilder ?? new UniversalQueryBuilder(
            $this->pdo,
            new RelationResolver($this->pdo),
            new UniversalFilterClauseBuilder(pdo: $this->pdo, guard: $this->guard),
        );
    }

    /**
     * Fetches live records, column definitions, total count, and quick record URLs from a saved filter.
     *
     * @param array<string, mixed> $params  Widget parameters.
     * @param PermissionContext    $context Active user security context.
     * @return array{
     *     records: list<array<string, mixed>>,
     *     total: int,
     *     columns: list<FieldMetadata>,
     *     module_name: string,
     *     filter_id: int,
     *     filter_label: string,
     *     route_url: string,
     *     record_base_url: string,
     *     record_urls: array<int, string>
     * }
     */
    public function fetchMiniListData(array $params, PermissionContext $context): array
    {
        $this->assertSafeRequestIdentifiers($params);

        try {
            $target = $this->filterResolver->resolve($params, $context);
            if ($target === null || $this->guard === null) {
                return $this->emptyResult();
            }

            return $this->executeTargetQuery(
                $target->module,
                $target->filter,
                $target->readableFields,
                $params,
                $context,
                $target->allFields,
            );
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (Exception) {
            return $this->emptyResult();
        }
    }

    /**
     * @param list<FieldMetadata>  $readableFields
     * @param array<string, mixed> $params
     * @param list<FieldMetadata>  $allFields
     * @return array{
     *     records: list<array<string, mixed>>,
     *     total: int,
     *     columns: list<FieldMetadata>,
     *     module_name: string,
     *     filter_id: int,
     *     filter_label: string,
     *     route_url: string,
     *     record_base_url: string,
     *     record_urls: array<int, string>
     * }
     */
    private function executeTargetQuery(
        ModuleMetadata $module,
        FilterMetadata $filter,
        array $readableFields,
        array $params,
        PermissionContext $context,
        array $allFields = [],
    ): array {
        $defaultLimit = $filter->perPage > 0 ? min(self::DEFAULT_LIMIT, $filter->perPage) : self::DEFAULT_LIMIT;
        $limit = max(1, min(self::MAX_LIMIT, (int) ($params['limit'] ?? $defaultLimit)));
        $page = max(1, min(self::MAX_PAGE, (int) ($params['page'] ?? 1)));
        $columnFilters = $this->extractColumnFilters($params);
        [$sortCol, $sortDir, $hasSort, $hasDir] = $this->resolveSorting($params, $filter);

        $gridRequest = new GridRequest(
            page: $page,
            limit: $limit,
            sortColumn: $sortCol,
            sortDirection: $sortDir,
            filters: $columnFilters,
            hasExplicitSort: $hasSort,
            hasExplicitDirection: $hasDir,
        );

        $userScope = (string) ($params['user_scope'] ?? 'all');
        $applyOwner = ($this->guard !== null && $this->guard->shouldApplyOwnerScope($module, $context))
            || $userScope === 'current_user'
            || $userScope === 'owner_and_co_owners';
        $effectiveFilter = $this->applyOwnerOnlyCondition($filter, $userScope, $context->actorUserId);

        $securityFields = $allFields !== [] ? $allFields : $this->metadataRepository->findFields($module->id);
        $gridResult = $this->queryBuilder->buildAndExecuteWithoutFacets(
            $module,
            $readableFields,
            $effectiveFilter,
            $gridRequest,
            $context,
            $applyOwner,
            $securityFields,
        );

        $selectedColumns = $this->selectOrderedColumns($readableFields, $filter, $params);
        $recordBaseUrl = $this->resolveRecordBaseUrl($module, $params);
        $filterId = $filter->id > 0 ? $filter->id : null;
        $routeUrl = (new WidgetDimensionResolver())->buildDrilldownUrl(
            $module->name,
            $filterId,
            $columnFilters,
            $recordBaseUrl,
        );

        $recordUrls = [];
        foreach ($gridResult->rows as $row) {
            if (isset($row['id']) && (int) $row['id'] > 0) {
                $id = (int) $row['id'];
                $recordUrls[$id] = $recordBaseUrl . '/' . $id;
            }
        }

        return [
            'records'         => $gridResult->rows,
            'total'           => $gridResult->totalRecords,
            'columns'         => $selectedColumns,
            'module_name'     => $module->name,
            'filter_id'       => $filter->id,
            'filter_label'    => $filter->label,
            'route_url'       => $routeUrl,
            'record_base_url' => $recordBaseUrl,
            'record_urls'     => $recordUrls,
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function assertSafeRequestIdentifiers(array $params): void
    {
        if (isset($params['table_prefix']) && is_string($params['table_prefix']) && $params['table_prefix'] !== '') {
            SqlIdentifierValidator::assertIdentifier($params['table_prefix'], 'table_prefix');
        }
        if (isset($params['sort_by']) && is_string($params['sort_by']) && trim($params['sort_by']) !== '') {
            SqlIdentifierValidator::assertIdentifier(trim($params['sort_by']), 'sort_by');
        }
        foreach ($this->parseRequestedColumnKeys($params['columns'] ?? null) as $colKey) {
            SqlIdentifierValidator::assertIdentifier($colKey, 'column');
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array{0: string|null, 1: string, 2: bool, 3: bool}
     */
    private function resolveSorting(array $params, FilterMetadata $filter): array
    {
        $rawSort = isset($params['sort_by']) && is_string($params['sort_by']) ? trim($params['sort_by']) : '';
        $hasSort = $rawSort !== '';
        $sortCol = $hasSort ? SqlIdentifierValidator::assertIdentifier($rawSort, 'sort_by') : null;
        $rawOrderParam = isset($params['sort_order']) && is_string($params['sort_order'])
            ? trim($params['sort_order'])
            : '';
        $hasDir = $rawOrderParam !== '';
        $rawDir = strtoupper($hasDir ? $rawOrderParam : $filter->defaultOrder);
        $sortDir = in_array($rawDir, ['ASC', 'DESC'], true) ? $rawDir : 'DESC';

        return [$sortCol, $sortDir, $hasSort, $hasDir];
    }

    /**
     * @param list<FieldMetadata>  $readableFields
     * @param array<string, mixed> $params
     * @return list<FieldMetadata>
     */
    private function selectOrderedColumns(array $readableFields, FilterMetadata $filter, array $params): array
    {
        $requestedKeys = $this->parseRequestedColumnKeys($params['columns'] ?? null);
        $targetKeys = $requestedKeys !== [] ? $requestedKeys : array_slice($filter->visibleFields, 0, 6);

        $byKey = [];
        foreach ($readableFields as $field) {
            $byKey[$field->fieldKey] = $field;
        }

        $ordered = [];
        foreach ($targetKeys as $key) {
            if (isset($byKey[$key])) {
                $ordered[] = $byKey[$key];
            }
        }

        return $ordered !== [] ? $ordered : array_slice($readableFields, 0, 4);
    }

    /**
     * @return list<string>
     */
    private function parseRequestedColumnKeys(mixed $rawColumns): array
    {
        if (is_string($rawColumns) && trim($rawColumns) !== '') {
            $trimmed = trim($rawColumns);
            if (str_starts_with($trimmed, '[')) {
                $decoded = json_decode($trimmed, true);
                $rawColumns = is_array($decoded) ? $decoded : [];
            } else {
                $rawColumns = array_map('trim', explode(',', $trimmed));
            }
        }
        if (!is_array($rawColumns)) {
            return [];
        }

        $keys = [];
        foreach ($rawColumns as $col) {
            if (is_string($col) && trim($col) !== '') {
                $keys[] = trim($col);
            }
        }

        return $keys;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, string>
     */
    private function extractColumnFilters(array $params): array
    {
        $raw = $params['column_filters'] ?? [];
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            return [];
        }

        $filters = [];
        foreach ($raw as $key => $val) {
            if (is_string($key) && (is_string($val) || is_numeric($val))) {
                $cleanKey = SqlIdentifierValidator::assertIdentifier(trim($key), 'column_filter');
                $cleanVal = trim((string) $val);
                if ($cleanVal !== '') {
                    $filters[$cleanKey] = $cleanVal;
                }
            }
        }

        return $filters;
    }

    private function applyOwnerOnlyCondition(FilterMetadata $filter, string $userScope, int $userId): FilterMetadata
    {
        if ($userScope !== 'owner_only') {
            return $filter;
        }
        $conditions = $filter->conditions;
        $conditions[] = ['field' => 'owner', 'operator' => 'eq', 'value' => $userId];

        return new FilterMetadata(
            id: $filter->id,
            moduleId: $filter->moduleId,
            name: $filter->name,
            label: $filter->label,
            visibleFields: $filter->visibleFields,
            defaultSort: $filter->defaultSort,
            defaultOrder: $filter->defaultOrder,
            perPage: $filter->perPage,
            isDefault: $filter->isDefault,
            isSystem: $filter->isSystem,
            scope: $filter->scope,
            owner: $filter->owner,
            coOwners: $filter->coOwners,
            conditions: $conditions,
            iconClass: $filter->iconClass,
            recordStatus: $filter->recordStatus,
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    private function resolveRecordBaseUrl(ModuleMetadata $module, array $params): string
    {
        $baseRoute = $module->routeUrl !== ''
            ? '/' . ltrim($module->routeUrl, '/')
            : '/' . str_replace('_', '-', $module->name);
        $tierRoutePrefix = trim((string) ($params['route_prefix'] ?? ''), '/');
        if ($tierRoutePrefix === '' && $this->tablePrefix !== null && $this->tablePrefix !== '') {
            $tier = AppTier::tryFromPrefix($this->tablePrefix);
            if ($tier !== null && !$tier->isControlPlane()) {
                $tierRoutePrefix = $tier->folderName();
            }
        }
        if (
            $tierRoutePrefix !== ''
            && $baseRoute !== '/' . $tierRoutePrefix
            && !str_starts_with($baseRoute, '/' . $tierRoutePrefix . '/')
        ) {
            return '/' . $tierRoutePrefix . $baseRoute;
        }

        return $baseRoute;
    }

    /**
     * @return array{
     *     records: list<array<string, mixed>>,
     *     total: int,
     *     columns: list<FieldMetadata>,
     *     module_name: string,
     *     filter_id: int,
     *     filter_label: string,
     *     route_url: string,
     *     record_base_url: string,
     *     record_urls: array<int, string>
     * }
     */
    private function emptyResult(): array
    {
        return [
            'records'         => [],
            'total'           => 0,
            'columns'         => [],
            'module_name'     => '',
            'filter_id'       => 0,
            'filter_label'    => '',
            'route_url'       => '',
            'record_base_url' => '',
            'record_urls'     => [],
        ];
    }
}
