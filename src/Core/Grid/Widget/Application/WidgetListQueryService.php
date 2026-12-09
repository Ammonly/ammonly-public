<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Query\UniversalQueryBuilder;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\GridRequest;
use App\Core\Grid\GridResult;
use App\Core\Grid\Widget\Application\Service\WidgetDimensionResolver;
use Exception;

/**
 * Widget List Query Service.
 *
 * Fetches structured record sets for custom mini-list dashboard and grid tiles.
 *
 * @package App\Core\Grid\Widget\Application
 */
final readonly class WidgetListQueryService implements WidgetListQueryServiceInterface
{
    public const int MAX_PAGE = 200;
    public const int DEFAULT_LIMIT = 5;
    public const int MAX_LIMIT = 25;

    /**
     * WidgetListQueryService constructor.
     *
     * @param MetadataRepositoryInterface $metadataRepository Metadata repository.
     * @param UniversalQueryBuilder       $queryBuilder       Universal query builder.
     * @param PermissionGuard|null        $guard              Security permission guard (fail-closed when null).
     */
    public function __construct(
        private MetadataRepositoryInterface $metadataRepository,
        private UniversalQueryBuilder       $queryBuilder,
        private ?PermissionGuard            $guard = null
    ) {
    }

    /**
     * Executes query and returns records with metadata for widget list rendering.
     *
     * @param array<string, mixed> $params  Widget parameters.
     * @param PermissionContext    $context Security context.
     * @return array{
     *     records: list<array<string, mixed>>,
     *     total: int,
     *     columns: list<FieldMetadata>,
     *     module_name: string,
     *     route_url: string
     * }
     */
    public function fetchListWidgetData(array $params, PermissionContext $context): array
    {
        $moduleName = (string) ($params['source_module'] ?? $params['module'] ?? '');
        if ($moduleName === '' || !$context->isAuthenticated() || $this->guard === null) {
            return $this->emptyListResult();
        }

        try {
            return $this->executeListWidgetQuery($moduleName, $params, $context);
        } catch (Exception) {
            return $this->emptyListResult();
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array{
     *     records: list<array<string, mixed>>,
     *     total: int,
     *     columns: list<FieldMetadata>,
     *     module_name: string,
     *     route_url: string
     * }
     */
    private function executeListWidgetQuery(string $moduleName, array $params, PermissionContext $context): array
    {
        if (!$context->isAuthenticated() || $this->guard === null) {
            return $this->emptyListResult($moduleName);
        }

        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $module = $this->metadataRepository->findModule($moduleName);
        $this->guard->assertReadAccess($module, $context);

        $filterId = isset($params['filter_id']) ? (int) $params['filter_id'] : null;
        $filter = $this->metadataRepository->findFilter($module->id, $filterId);
        if (
            !$this->guard->canView($context, $module->name, $module->name)
            || !$this->isFilterAccessibleToActor($filter, $context)
        ) {
            return $this->emptyListResult($module->name);
        }

        $rawFields = $this->metadataRepository->findFields($module->id);
        $allFields = array_values(array_filter(
            $rawFields,
            fn(FieldMetadata $f): bool => $this->guard->canField($context, $module->name, $f->fieldKey, 'read')
        ));

        $limit = max(1, min(self::MAX_LIMIT, (int) ($params['limit'] ?? self::DEFAULT_LIMIT)));
        $page = max(1, min(self::MAX_PAGE, (int) ($params['page'] ?? 1)));
        $columnFilters = $this->extractColumnFilters($params);
        $sortCol = isset($params['sort_by']) && is_string($params['sort_by']) && trim($params['sort_by']) !== ''
            ? trim($params['sort_by'])
            : null;
        $rawDir = strtoupper(trim((string) ($params['sort_order'] ?? 'DESC')));
        $sortDir = in_array($rawDir, ['ASC', 'DESC'], true) ? $rawDir : 'DESC';
        $gridRequest = new GridRequest(
            page:                $page,
            limit:               $limit,
            sortColumn:          $sortCol,
            sortDirection:       $sortDir,
            filters:             $columnFilters,
            hasExplicitSort:     $sortCol !== null,
            hasExplicitDirection: isset($params['sort_order'])
        );
        $userScope = (string) ($params['user_scope'] ?? 'all');
        $applyOwner = $this->guard->shouldApplyOwnerScope($module, $context)
            || ($userScope === 'current_user' || $userScope === 'owner_and_co_owners');
        $filter = $this->applyOwnerOnlyCondition($filter, $userScope, $context->actorUserId);

        /** @var GridResult $gridResult */
        $gridResult = $this->queryBuilder->buildAndExecute(
            $module, $allFields, $filter, $gridRequest, $context, $applyOwner, $rawFields
        );
        $selectedFields = $this->selectVisibleColumns($allFields, $filter, $params);
        $routeUrl = $this->resolveListRouteUrl($module, $filterId, $columnFilters);

        return [
            'records'     => $gridResult->rows,
            'total'       => $gridResult->totalRecords,
            'columns'     => $selectedFields,
            'module_name' => $module->name,
            'route_url'   => $routeUrl,
        ];
    }

    private function applyOwnerOnlyCondition(FilterMetadata $filter, string $userScope, int $userId): FilterMetadata
    {
        if ($userScope !== 'owner_only') {
            return $filter;
        }
        $conditions = $filter->conditions;
        $conditions[] = ['field' => 'owner', 'operator' => 'eq', 'value' => $userId];

        return new FilterMetadata(
            id: $filter->id, moduleId: $filter->moduleId, name: $filter->name, label: $filter->label,
            visibleFields: $filter->visibleFields, defaultSort: $filter->defaultSort,
            defaultOrder: $filter->defaultOrder, perPage: $filter->perPage, isDefault: $filter->isDefault,
            isSystem: $filter->isSystem, scope: $filter->scope, owner: $filter->owner,
            coOwners: $filter->coOwners, conditions: $conditions, iconClass: $filter->iconClass,
            recordStatus: $filter->recordStatus
        );
    }

    /** @param array<string, string> $columnFilters */
    private function resolveListRouteUrl(ModuleMetadata $module, ?int $filterId, array $columnFilters): string
    {
        $baseRoute = $module->routeUrl !== '' ? $module->routeUrl : ('/' . str_replace('_', '-', $module->name));
        if ($columnFilters === [] && ($filterId === null || $filterId <= 0)) {
            return $baseRoute;
        }

        return (new WidgetDimensionResolver())->buildDrilldownUrl($module->name, $filterId, $columnFilters, $baseRoute);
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
                $cleanKey = trim($key);
                $cleanVal = trim((string) $val);
                if ($cleanKey !== '' && $cleanVal !== '' && preg_match('/^\w+$/', $cleanKey) === 1) {
                    $filters[$cleanKey] = $cleanVal;
                }
            }
        }

        return $filters;
    }

    /**
     * @param list<FieldMetadata>  $allFields
     * @param array<string, mixed> $params
     * @return list<FieldMetadata>
     */
    private function selectVisibleColumns(array $allFields, FilterMetadata $filter, array $params): array
    {
        $visibleColKeys = is_array($params['columns'] ?? null) && !empty($params['columns'])
            ? $params['columns']
            : array_slice($filter->visibleFields, 0, 4);
        $selected = array_values(array_filter(
            $allFields,
            static fn(FieldMetadata $f): bool => in_array($f->fieldKey, $visibleColKeys, true)
        ));

        return $selected !== [] ? $selected : array_slice($allFields, 0, 3);
    }

    /**
     * @return array{
     *     records: list<array<string, mixed>>,
     *     total: int,
     *     columns: list<FieldMetadata>,
     *     module_name: string,
     *     route_url: string
     * }
     */
    private function emptyListResult(string $moduleName = ''): array
    {
        return [
            'records'     => [],
            'total'       => 0,
            'columns'     => [],
            'module_name' => $moduleName,
            'route_url'   => '',
        ];
    }

    private function isFilterAccessibleToActor(FilterMetadata $filter, PermissionContext $context): bool
    {
        if ($filter->scope !== 'private' || $filter->owner === null) {
            return true;
        }

        return $filter->owner === $context->actorUserId
            || in_array($context->actorUserId, $filter->coOwners, true);
    }
}
