<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\Widget\Application\WidgetMapDataServiceInterface;
use App\Core\Grid\Widget\Domain\Repository\WidgetCatalogAndLayoutRepositoryInterface;
use App\Core\Grid\Widget\Infrastructure\Repository\SqlWidgetCatalogAndLayoutRepository;
use App\Shared\Utils\JsonArrayHelper;
use PDO;

/**
 * Inspects readable categorical, numeric, date fields, batch filters, and geo sources for module widgets.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class WidgetModuleFieldInspector
{
    /**
     * Retrieves readable categorical, numeric, date fields, filters, and geo sources for a module.
     *
     * @param string                             $moduleName         Target module machine name.
     * @param PermissionContext                  $context            Actor security context.
     * @param MetadataRepositoryInterface        $metadataRepository System metadata repository.
     * @param PermissionGuard|null               $guard              Security permission guard (fail-closed if null).
     * @param WidgetMapDataServiceInterface|null $mapDataService     Optional geo map data service.
     * @return array<string, mixed>
     * @throws PermissionDeniedException
     */
    public function getFieldsAndFilters(
        string $moduleName,
        PermissionContext $context,
        MetadataRepositoryInterface $metadataRepository,
        ?PermissionGuard $guard = null,
        ?WidgetMapDataServiceInterface $mapDataService = null
    ): array {
        if (!$context->isAuthenticated() || $guard === null) {
            throw new PermissionDeniedException(sprintf('Access denied to module "%s".', $moduleName));
        }

        CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
        $module = $metadataRepository->findModule($moduleName);
        $guard->assertReadAccess($module, $context);
        if (!$guard->canView($context, $module->name, $module->name)) {
            throw new PermissionDeniedException(sprintf('Access denied to module "%s".', $module->name));
        }

        $fields = $metadataRepository->findFields($module->id);
        $filters = $metadataRepository->findModuleFilters($module->id, $context);

        $categorical = [];
        $numeric = [];
        $dates = [];

        foreach ($fields as $field) {
            if (!$this->isInspectableWidgetField($context, $module->name, $field->fieldKey, $guard)) {
                continue;
            }

            $uiType = strtolower($field->uitypeName);
            $isNum = in_array($uiType, ['integer', 'decimal', 'currency', 'percentage'], true);
            $isDate = in_array($uiType, ['date', 'datetime', 'time'], true);

            $fieldItem = [
                'key'           => $field->fieldKey,
                'column'        => $field->columnExpression,
                'label'         => $field->label !== '' ? $field->label : $field->fieldKey,
                'uitype'        => $field->uitypeName,
                'options'       => $field->filterOptions,
                'is_filterable' => $field->isFilterable,
            ];

            if ($isNum) {
                $numeric[] = $fieldItem;
            } elseif ($isDate) {
                $dates[] = $fieldItem;
            } else {
                $categorical[] = $fieldItem;
            }
        }
        $this->appendUserRelationDimensions($categorical, $fields, $module, $context, $guard);

        $filterList = array_map(static fn($f): array => [
            'id'         => $f->id,
            'name'       => $f->name,
            'label'      => $f->label !== '' ? $f->label : $f->name,
            'is_default' => $f->isDefault,
        ], $filters);

        $geoSources = $mapDataService !== null
            ? $mapDataService->resolveGeoSources($moduleName, $context)
            : [];

        return [
            'module_meta'        => [
                'id'           => $module->id,
                'name'         => $module->name,
                'label'        => $module->label,
                'api_endpoint' => $module->apiEndpoint,
                'route_url'    => $module->routeUrl,
            ],
            'categorical_fields' => $categorical,
            'numeric_fields'     => $numeric,
            'date_fields'        => $dates,
            'filters'            => $filterList,
            'geo_sources'        => $geoSources,
        ];
    }

    private function isInspectableWidgetField(
        PermissionContext $context,
        string $moduleName,
        string $fieldKey,
        PermissionGuard $guard,
    ): bool {
        return $fieldKey !== CoOwnerSnapshotColumn::COLUMN
            && $guard->canField($context, $moduleName, $fieldKey, 'read');
    }

    /**
     * @param list<array<string, mixed>>             $categorical
     * @param array<int, \App\Core\Engine\Domain\Model\FieldMetadata> $fields
     */
    private function appendUserRelationDimensions(
        array &$categorical,
        array $fields,
        ModuleMetadata $module,
        PermissionContext $context,
        PermissionGuard $guard,
    ): void {
        $fkCandidates = ['user_id', 'owner', 'actor_id'];
        $matchedFk = null;
        foreach ($fkCandidates as $candidate) {
            $exists = array_any($fields, static fn($f): bool => $f->fieldKey === $candidate);
            if ($exists && $guard->canField($context, $module->name, $candidate, 'read')) {
                $matchedFk = $candidate;
                break;
            }
        }
        if ($matchedFk === null) {
            return;
        }

        $virtualRelations = [
            'structure_id'   => 'User: Organizational Structure',
            'profile_id'     => 'User: Security Profile',
            'company_id'     => 'User: Company / Organization',
            'account_type'   => 'User: Account Type (B2B/B2C)',
            'is_mfa_enabled' => 'User: MFA Enrollment',
        ];
        foreach ($virtualRelations as $attr => $label) {
            $categorical[] = [
                'key'           => "rel:{$matchedFk}.{$attr}",
                'column'        => "rel:{$matchedFk}.{$attr}",
                'label'         => $label,
                'uitype'        => 'relation',
                'options'       => [],
                'is_filterable' => false,
            ];
        }
    }

    /**
     * Batch-loads visible filter descriptors for a set of modules in a single SQL query (zero N+1),
     * falling back to repository lookups only when the filter table is absent in simplified test schemas.
     *
     * @param list<ModuleMetadata> $modules
     * @return array<int, list<array<string, mixed>>>
     */
    public function batchFormatModuleFilters(
        PDO|WidgetCatalogAndLayoutRepositoryInterface $pdo,
        string $tablePrefix,
        array $modules,
        PermissionContext $context,
        MetadataRepositoryInterface $metadataRepository,
        PermissionGuard $guard,
    ): array {
        if ($modules === []) {
            return [];
        }

        $repo = $pdo instanceof WidgetCatalogAndLayoutRepositoryInterface
            ? $pdo
            : new SqlWidgetCatalogAndLayoutRepository($pdo);
        $moduleIds = array_values(array_unique(array_map(static fn(ModuleMetadata $m): int => $m->id, $modules)));
        $rows = $repo->fetchModuleFilterRowsBatch($tablePrefix, $moduleIds);
        if ($rows === null) {
            return $this->loadFiltersViaRepository($modules, $context, $metadataRepository);
        }

        return $this->groupAccessibleFilterRows($moduleIds, $rows, $context, $guard);
    }

    /**
     * @param list<ModuleMetadata> $modules
     * @return array<int, list<array<string, mixed>>>
     */
    private function loadFiltersViaRepository(
        array $modules,
        PermissionContext $context,
        MetadataRepositoryInterface $metadataRepository
    ): array {
        $result = [];
        foreach ($modules as $module) {
            $filters = $metadataRepository->findModuleFilters($module->id, $context);
            $items = [];
            foreach ($filters as $f) {
                $items[] = [
                    'id'         => $f->id,
                    'name'       => $f->name,
                    'label'      => $f->label !== '' ? $f->label : $f->name,
                    'is_default' => $f->isDefault,
                ];
            }
            $result[$module->id] = $items;
        }

        return $result;
    }

    /**
     * @param list<int> $moduleIds
     * @param list<array<string, mixed>> $rows
     * @return array<int, list<array<string, mixed>>>
     */
    private function groupAccessibleFilterRows(
        array $moduleIds,
        array $rows,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $grouped = array_fill_keys($moduleIds, []);
        $canViewAll = $guard->canView($context, 'all_filters', 'engine');
        foreach ($rows as $row) {
            if (!$canViewAll && !$this->isFilterRowAccessible($row, $context->actorUserId)) {
                continue;
            }
            $modId = (int) $row['module_id'];
            $name = (string) $row['name'];
            $label = (string) ($row['label'] ?? '');
            $grouped[$modId][] = [
                'id' => (int) $row['id'],
                'name' => $name,
                'label' => $label !== '' ? $label : $name,
                'is_default' => !empty($row['is_default']),
            ];
        }

        return $grouped;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function isFilterRowAccessible(array $row, int $actorUserId): bool
    {
        if (isset($row['special_access']) && (int) $row['special_access'] !== 1) {
            return false;
        }

        $scope = (string) ($row['scope'] ?? 'public');
        $ownerId = (int) ($row['created_by'] ?? $row['owner'] ?? 0);
        $isCoOwner = $scope !== 'private'
            && !empty($row['co_owners'])
            && in_array($actorUserId, JsonArrayHelper::toIntList($row['co_owners']), true);

        return $scope === 'public'
            || !empty($row['is_system'])
            || ($actorUserId > 0 && $ownerId === $actorUserId)
            || $isCoOwner;
    }
}
