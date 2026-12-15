<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Cache;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use App\Core\Engine\Domain\Repository\DefaultModuleFilterMaterializerInterface;
use App\Core\Engine\Domain\Repository\MetadataCacheInvalidatorInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Memory\Domain\Contract\RequestMemoryResettableInterface;

/**
 * Request-Scoped Metadata Cache.
 *
 * Decorator for MetadataRepositoryInterface that caches metadata results
 * in PHP array memory for the duration of a single HTTP request.
 * Prevents redundant DB queries when the same module/filter is accessed
 * multiple times in a single request (e.g., list + schema calls).
 *
 * This is the ONLY approved caching mechanism for the engine.
 * APCu, OPcache cross-request caching is NOT used per project rules.
 *
 * @package App\Core\Engine\Infrastructure\Cache
 */
final class RequestScopedMetadataCache implements
    MetadataRepositoryInterface,
    MetadataCacheInvalidatorInterface,
    DefaultModuleFilterMaterializerInterface,
    RequestMemoryResettableInterface
{
    /** @var array<string, ModuleMetadata> */
    private array $moduleCache = [];

    /** @var array<int, array<int, \App\Core\Engine\Domain\Model\FieldMetadata>> */
    private array $fieldCache = [];

    /** @var array<int, array<int, \App\Core\Engine\Domain\Model\FieldMetadata>> */
    private array $globalSearchFieldsCache = [];

    /** @var array<int, array<int, \App\Core\Engine\Domain\Model\SectionMetadata>> */
    private array $sectionCache = [];

    /** @var array<string, FilterMetadata> */
    private array $filterCache = [];

    /** @var array<int, array{id: int, name: string, label: string}>|null */
    private ?array $moduleOptionsCache = null;

    /** @var array<string, array<int, array{id: int, label: string, is_active?: int}>> */
    private array $userOptionsCache = [];

    /** @var array<string, array<int, array{id: int, label: string, is_active?: int}>> */
    private array $structureOptionsCache = [];

    /** @var array<string, ModuleMetadata>|null */
    private ?array $activeModulesCache = null;

    /** @var array<string, array<int, FilterMetadata>> */
    private array $moduleFiltersCache = [];

    /** @var array<string, array<string, array<int, array{id: int|string, label: string, is_active?: int}>>> */
    private array $facetedCache = [];

    private RequestScopedExtendedMetadataCache $extendedCache;

    public function __construct(
        private readonly MetadataRepositoryInterface $inner,
        ?RequestScopedExtendedMetadataCache $extendedCache = null
    ) {
        $this->extendedCache = $extendedCache ?? new RequestScopedExtendedMetadataCache($this->inner);
    }

    /** {@inheritdoc} */
    public function findModule(string $moduleName): ModuleMetadata
    {
        if (!isset($this->moduleCache[$moduleName])) {
            $this->moduleCache[$moduleName] = $this->inner->findModule($moduleName);
        }

        return $this->moduleCache[$moduleName];
    }

    /** {@inheritdoc} */
    public function findModuleById(int $moduleId): ModuleMetadata
    {
        $cacheKey = "id:{$moduleId}";
        if (!isset($this->moduleCache[$cacheKey])) {
            $this->moduleCache[$cacheKey] = $this->inner->findModuleById($moduleId);
        }

        return $this->moduleCache[$cacheKey];
    }

    /** {@inheritdoc} */
    public function findAllActiveModules(): array
    {
        if ($this->activeModulesCache === null) {
            $this->activeModulesCache = $this->inner->findAllActiveModules();
        }

        return $this->activeModulesCache;
    }

    /** {@inheritdoc} */
    public function findFields(int $moduleId): array
    {
        if (!isset($this->fieldCache[$moduleId])) {
            $this->fieldCache[$moduleId] = $this->inner->findFields($moduleId);
        }

        return $this->fieldCache[$moduleId];
    }

    /** {@inheritdoc} */
    public function findGlobalSearchFields(int $moduleId): array
    {
        if (!isset($this->globalSearchFieldsCache[$moduleId])) {
            $this->globalSearchFieldsCache[$moduleId] = $this->inner->findGlobalSearchFields($moduleId);
        }

        return $this->globalSearchFieldsCache[$moduleId];
    }

    /** {@inheritdoc} */
    public function findSections(int $moduleId): array
    {
        if (!isset($this->sectionCache[$moduleId])) {
            $this->sectionCache[$moduleId] = $this->inner->findSections($moduleId);
        }

        return $this->sectionCache[$moduleId];
    }

    /** {@inheritdoc} */
    public function findFilter(int $moduleId, ?int $filterId, ?int $userId = null): FilterMetadata
    {
        $cacheKey = $moduleId . '_' . ($filterId ?? 'default') . '_' . ($userId ?? 'anon');

        if (!isset($this->filterCache[$cacheKey])) {
            $this->filterCache[$cacheKey] = $this->inner->findFilter($moduleId, $filterId, $userId);
        }

        return $this->filterCache[$cacheKey];
    }

    /** {@inheritdoc} */
    public function findModuleFilters(int $moduleId, PermissionContext $context): array
    {
        $actorKey = $context->getCacheScopeKey();
        $cacheKey = $moduleId . '_' . $actorKey;

        if (!isset($this->moduleFiltersCache[$cacheKey])) {
            $this->moduleFiltersCache[$cacheKey] = $this->inner->findModuleFilters($moduleId, $context);
        }

        return $this->moduleFiltersCache[$cacheKey];
    }

    /** {@inheritdoc} */
    public function findAllModuleOptions(): array
    {
        if ($this->moduleOptionsCache === null) {
            $this->moduleOptionsCache = $this->inner->findAllModuleOptions();
        }

        return $this->moduleOptionsCache;
    }

    /** {@inheritdoc} */
    public function findFacetedFilterOptions(
        ModuleMetadata    $module,
        array             $fields,
        PermissionContext $context
    ): array {
        $actorKey = $context->getCacheScopeKey('all', '');
        $cacheKey = $module->id . '_' . $actorKey;

        if (!isset($this->facetedCache[$cacheKey])) {
            $this->facetedCache[$cacheKey] = $this->inner->findFacetedFilterOptions($module, $fields, $context);
        }

        return $this->facetedCache[$cacheKey];
    }

    /** {@inheritdoc} */
    public function findAllPicklistOptions(?int $moduleId = null): array
    {
        return $this->extendedCache->findAllPicklistOptions($moduleId);
    }

    /** {@inheritdoc} */
    public function findAllUitypeOptions(): array
    {
        return $this->extendedCache->findAllUitypeOptions();
    }

    /** {@inheritdoc} */
    public function findPicklistValues(int $picklistId): array
    {
        return $this->extendedCache->findPicklistValues($picklistId);
    }

    public function findWidget(int $widgetId): ?WidgetMetadata
    {
        return $this->extendedCache->findWidget($widgetId);
    }

    /** {@inheritdoc} */
    public function findAllActiveWidgets(): array
    {
        return $this->extendedCache->findAllActiveWidgets();
    }

    /** {@inheritdoc} */
    public function findGridRelationsByModule(int $moduleId): array
    {
        return $this->extendedCache->findGridRelationsByModule($moduleId);
    }

    /** {@inheritdoc} */
    public function findRelationsBySourceModule(int $sourceModuleId): array
    {
        return $this->extendedCache->findRelationsBySourceModule($sourceModuleId);
    }

    /** {@inheritdoc} */
    public function findMmRelationsBySourceModule(int $sourceModuleId): array
    {
        return $this->extendedCache->findMmRelationsBySourceModule($sourceModuleId);
    }

    /** {@inheritdoc} */
    public function findAllUserOptions(?string $tablePrefix = null, ?PermissionContext $context = null): array
    {
        $key = ($tablePrefix ?? 'default') . self::buildContextSuffix($context);
        if (!isset($this->userOptionsCache[$key])) {
            $this->userOptionsCache[$key] = $this->inner->findAllUserOptions($tablePrefix, $context);
        }

        return $this->userOptionsCache[$key];
    }

    /** {@inheritdoc} */
    public function findAllStructureOptions(?string $tablePrefix = null, ?PermissionContext $context = null): array
    {
        $key = ($tablePrefix ?? 'default') . self::buildContextSuffix($context);
        if (!isset($this->structureOptionsCache[$key])) {
            $this->structureOptionsCache[$key] = $this->inner->findAllStructureOptions($tablePrefix, $context);
        }

        return $this->structureOptionsCache[$key];
    }

    private static function buildContextSuffix(?PermissionContext $context): string
    {
        if ($context === null) {
            return '';
        }
        $ownerFlag = $context->ownerScopeEnabled ? '1' : '0';

        return '_' . $context->getCacheScopeKey() . '_p' . ($context->actorProfileId ?? 0) . '_o' . $ownerFlag;
    }

    /** {@inheritdoc} */
    public function invalidateModule(string $moduleName, ?int $moduleId = null): void
    {
        if ($this->inner instanceof MetadataCacheInvalidatorInterface) {
            $this->inner->invalidateModule($moduleName, $moduleId);
        }
        $this->clearCache($moduleId);
        unset($this->moduleCache[$moduleName]);
    }

    /** {@inheritdoc} */
    public function invalidateAll(): void
    {
        if ($this->inner instanceof MetadataCacheInvalidatorInterface) {
            $this->inner->invalidateAll();
        }
        $this->clearCache(null);
    }

    /** {@inheritdoc} */
    public function invalidatePicklists(?int $moduleId = null): void
    {
        $this->extendedCache->clearCache($moduleId);
        if ($moduleId !== null) {
            unset($this->fieldCache[$moduleId], $this->globalSearchFieldsCache[$moduleId]);
            foreach (array_keys($this->facetedCache) as $k) {
                if (str_starts_with((string) $k, "{$moduleId}_")) {
                    unset($this->facetedCache[$k]);
                }
            }
        } else {
            $this->fieldCache = [];
            $this->globalSearchFieldsCache = [];
            $this->facetedCache = [];
        }
        if ($this->inner instanceof MetadataCacheInvalidatorInterface) {
            $this->inner->invalidatePicklists($moduleId);
        }
    }

    /** {@inheritdoc} */
    public function invalidateFilters(int $moduleId, ?int $filterId = null, ?int $userId = null): void
    {
        if ($this->inner instanceof MetadataCacheInvalidatorInterface) {
            $this->inner->invalidateFilters($moduleId, $filterId, $userId);
        }
        foreach (array_keys($this->filterCache) as $k) {
            if (str_starts_with((string) $k, "{$moduleId}_")) {
                unset($this->filterCache[$k]);
            }
        }
        foreach (array_keys($this->moduleFiltersCache) as $k) {
            if (str_starts_with((string) $k, "{$moduleId}_")) {
                unset($this->moduleFiltersCache[$k]);
            }
        }
    }

    /** {@inheritdoc} */
    public function clearCache(?int $moduleId = null): void
    {
        if ($moduleId !== null) {
            unset($this->fieldCache[$moduleId]);
            unset($this->globalSearchFieldsCache[$moduleId]);
            unset($this->moduleCache["id:{$moduleId}"]);
            $this->activeModulesCache = null;
            $this->moduleOptionsCache = null;
            $this->structureOptionsCache = [];
            foreach (array_keys($this->filterCache) as $k) {
                if (str_starts_with((string) $k, "{$moduleId}_")) {
                    unset($this->filterCache[$k]);
                }
            }
            foreach (array_keys($this->moduleFiltersCache) as $k) {
                if (str_starts_with((string) $k, "{$moduleId}_")) {
                    unset($this->moduleFiltersCache[$k]);
                }
            }
        } else {
            $this->resetLocalArrays();
        }

        $this->extendedCache->clearCache($moduleId);
        $this->inner->clearCache($moduleId);
    }

    /** {@inheritdoc} */
    public function ensureDefaultModuleFilterId(int $moduleId, int $actorUserId = 1): int
    {
        if (!($this->inner instanceof DefaultModuleFilterMaterializerInterface)) {
            return $this->findFilter($moduleId, null, $actorUserId)->id;
        }
        $resolvedId = $this->inner->ensureDefaultModuleFilterId($moduleId, $actorUserId);
        $this->clearCache($moduleId);

        return $resolvedId;
    }

    /** {@inheritdoc} */
    public function resetRequestMemory(): void
    {
        $this->resetLocalArrays();
        $this->extendedCache->clearCache(null);
    }

    private function resetLocalArrays(): void
    {
        $this->moduleCache = [];
        $this->fieldCache = [];
        $this->globalSearchFieldsCache = [];
        $this->filterCache = [];
        $this->moduleOptionsCache = null;
        $this->userOptionsCache = [];
        $this->structureOptionsCache = [];
        $this->activeModulesCache = null;
        $this->facetedCache = [];
        $this->moduleFiltersCache = [];
        $this->sectionCache = [];
    }
}
