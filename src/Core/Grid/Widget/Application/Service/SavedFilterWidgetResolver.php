<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\Widget\Domain\Model\ResolvedSavedFilterTarget;
use App\Core\Grid\Widget\Infrastructure\Repository\SqlSavedFilterWidgetRepository;
use App\Core\Tier\Application\Service\Contract\TierPrefixResolverInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Shared\Utils\JsonArrayHelper;
use PDO;

/**
 * Resolves and authorizes saved filters from `<prefix>core_filter_records` in the active tier
 * for Gridstack dashboard mini-list and chart widgets.
 *
 * @package App\Core\Grid\Widget\Application\Service
 */
final readonly class SavedFilterWidgetResolver
{
    private TierPrefixResolverInterface $prefixResolver;
    private SqlSavedFilterWidgetRepository $filterRepository;

    public function __construct(
        PDO $pdo,
        private MetadataRepositoryInterface $metadataRepository,
        private ?PermissionGuard $guard = null,
        private ?string $tablePrefix = null,
        ?TierPrefixResolverInterface $prefixResolver = null,
        ?SqlSavedFilterWidgetRepository $filterRepository = null,
    ) {
        $this->prefixResolver = $prefixResolver ?? new TierPrefixResolver(pdo: $pdo);
        $this->filterRepository = $filterRepository ?? new SqlSavedFilterWidgetRepository($pdo);
    }

    /**
     * Resolves the active tier table prefix with strict SQL identifier validation.
     */
    public function resolveTablePrefix(?string $overridePrefix = null): string
    {
        $raw = $overridePrefix ?? $this->tablePrefix ?? $this->prefixResolver->resolvePrefix();

        return SqlIdentifierValidator::assertIdentifier($raw, 'table_prefix');
    }

    /**
     * Resolves module, saved filter, and readable fields for widget execution.
     *
     * @param array<string, mixed> $params  Widget runtime parameters.
     * @param PermissionContext    $context Actor security context.
     */
    public function resolve(array $params, PermissionContext $context): ?ResolvedSavedFilterTarget
    {
        if (!$context->isAuthenticated() || $this->guard === null) {
            return null;
        }

        $prefix = $this->resolveTablePrefix(
            isset($params['table_prefix']) && is_string($params['table_prefix']) ? $params['table_prefix'] : null
        );
        $rawFilterId = $params['filter_id'] ?? $params['source_filter_id'] ?? null;
        $filterId = ($rawFilterId !== null && $rawFilterId !== '' && (int) $rawFilterId > 0)
            ? (int) $rawFilterId
            : null;
        $filterName = trim((string) ($params['filter_name'] ?? ''));
        $moduleName = trim((string) ($params['source_module'] ?? $params['module'] ?? ''));

        $resolvedPair = $this->resolveModuleAndFilter($prefix, $moduleName, $filterId, $filterName, $context);
        if ($resolvedPair === null || !$this->authorizeModule($resolvedPair[0], $context)) {
            return null;
        }

        [$module, $filter] = $resolvedPair;
        $guard = $this->guard;
        $readableFields = array_values(array_filter(
            $this->metadataRepository->findFields($module->id),
            static fn(FieldMetadata $f): bool => $guard->canField($context, $module->name, $f->fieldKey, 'read')
        ));

        return new ResolvedSavedFilterTarget(
            module: $module,
            filter: $filter,
            readableFields: $readableFields,
            tablePrefix: $prefix,
        );
    }

    private function authorizeModule(ModuleMetadata $module, PermissionContext $context): bool
    {
        if ($this->guard === null) {
            return false;
        }
        CrossTierBoundaryGuard::assertModuleTierBoundary($module->name, $context);
        $this->guard->assertReadAccess($module, $context);

        return $this->guard->canView($context, $module->name, $module->name);
    }

    /**
     * @return array{0: ModuleMetadata, 1: FilterMetadata}|null
     */
    private function resolveModuleAndFilter(
        string $prefix,
        string $moduleName,
        ?int $filterId,
        string $filterName,
        PermissionContext $context,
    ): ?array {
        if ($filterId !== null) {
            return $this->resolveByExplicitFilterId($prefix, $moduleName, $filterId, $context);
        }
        if ($moduleName === '') {
            return null;
        }

        $module = $this->metadataRepository->findModule($moduleName);
        $filter = $filterName !== ''
            ? $this->loadNamedFilterMetadata($prefix, $module->id, $filterName, $context)
            : $this->loadDefaultFilterMetadata($module->id, $context);

        return $filter !== null ? [$module, $filter] : null;
    }

    private function loadNamedFilterMetadata(
        string $prefix,
        int $moduleId,
        string $filterName,
        PermissionContext $context,
    ): ?FilterMetadata {
        $row = $this->filterRepository->fetchFilterRowByName($prefix, $moduleId, $filterName);

        return ($row !== null && $this->isFilterRowAccessible($row, $context))
            ? FilterMetadata::fromRow($row)
            : null;
    }

    private function loadDefaultFilterMetadata(int $moduleId, PermissionContext $context): ?FilterMetadata
    {
        $filter = $this->metadataRepository->findFilter($moduleId, null, $context->actorUserId);

        return $this->isFilterMetadataAccessible($filter, $context) ? $filter : null;
    }

    /**
     * @return array{0: ModuleMetadata, 1: FilterMetadata}|null
     */
    private function resolveByExplicitFilterId(
        string $prefix,
        string $moduleName,
        int $filterId,
        PermissionContext $context,
    ): ?array {
        $row = $this->filterRepository->fetchFilterRowById($prefix, $filterId);
        if ($row !== null) {
            return $this->hydrateModuleAndFilterFromRow($row, $moduleName, $context);
        }
        if ($moduleName === '') {
            return null;
        }

        $module = $this->metadataRepository->findModule($moduleName);
        $filter = $this->metadataRepository->findFilter($module->id, $filterId, $context->actorUserId);
        $isValid = $filter->id === $filterId && $this->isFilterMetadataAccessible($filter, $context);

        return $isValid ? [$module, $filter] : null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: ModuleMetadata, 1: FilterMetadata}|null
     */
    private function hydrateModuleAndFilterFromRow(
        array $row,
        string $moduleName,
        PermissionContext $context,
    ): ?array {
        if (!$this->isFilterRowAccessible($row, $context)) {
            return null;
        }
        $filterModuleId = (int) ($row['module_id'] ?? 0);
        $module = $moduleName !== ''
            ? $this->metadataRepository->findModule($moduleName)
            : $this->metadataRepository->findModuleById($filterModuleId);

        return $module->id === $filterModuleId ? [$module, FilterMetadata::fromRow($row)] : null;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function isFilterRowAccessible(array $row, PermissionContext $context): bool
    {
        $isActive = (!isset($row['special_access']) || (int) $row['special_access'] === 1)
            && (!isset($row['status']) || strtolower(trim((string) $row['status'])) !== 'inactive');
        if (!$isActive) {
            return false;
        }

        $scope = strtolower(trim((string) ($row['scope'] ?? 'public')));
        $isPublicOrAdmin = !empty($row['is_system'])
            || $scope === 'public'
            || ($this->guard !== null && $this->guard->canView($context, 'all_filters', 'engine'));
        if ($isPublicOrAdmin) {
            return true;
        }

        return $this->matchesScopedFilterActor($scope, $row, $context->actorUserId);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function matchesScopedFilterActor(string $scope, array $row, int $actorId): bool
    {
        if ($actorId <= 0) {
            return false;
        }
        $ownerId = (int) ($row['owner'] ?? $row['created_by'] ?? 0);

        return match ($scope) {
            'private' => $ownerId === $actorId,
            'shared'  => $ownerId === $actorId
                || in_array($actorId, JsonArrayHelper::toIntList($row['co_owners'] ?? []), true)
                || in_array($actorId, JsonArrayHelper::toIntList($row['shared_with'] ?? []), true),
            default   => false,
        };
    }

    private function isFilterMetadataAccessible(FilterMetadata $filter, PermissionContext $context): bool
    {
        if ($filter->recordStatus !== 1) {
            return false;
        }
        $isPublic = $filter->isSystem
            || $filter->scope === 'public'
            || $filter->owner === null
            || ($this->guard !== null && $this->guard->canView($context, 'all_filters', 'engine'));

        return $isPublic
            || $filter->owner === $context->actorUserId
            || in_array($context->actorUserId, $filter->coOwners, true);
    }
}
