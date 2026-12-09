<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Cache;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Service\Support\PicklistBadgeMetadataResolver;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\Relation1mMetadata;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\RelationMmMetadata;
use App\Core\Engine\Domain\Model\SectionMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use App\Core\Engine\Domain\Repository\MetadataCacheInvalidatorInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;

/**
 * Cached Metadata Repository (Zero-Query OPcache Architecture).
 *
 * Provides O(1) memory reads for system modules, sections, and fields
 * compiled into native OPcache-cached PHP arrays, eliminating database queries.
 *
 * @package App\Core\Engine\Infrastructure\Cache
 */
final class CachedMetadataRepository implements
    MetadataRepositoryInterface,
    MetadataCacheInvalidatorInterface,
    ResettableCacheInterface
{
    private const int MAX_HYDRATED_MODULES = 32;
    private const int MAX_SHARED_COMPILED_FILES = 8;

    /** @var array<string, array<string, mixed>> */
    private static array $sharedCompiledPayloads = [];

    /** @var array<string, mixed>|null */
    private ?array $compiledData = null;
    /** @var array<string, ModuleMetadata> */
    private array $modulesByName = [];
    /** @var array<int, ModuleMetadata> */
    private array $modulesById = [];
    /** @var array<int, array<int, FieldMetadata>> */
    private array $fieldsByModule = [];
    /** @var array<int, array<int, SectionMetadata>> */
    private array $sectionsByModule = [];
    /** @var array<int, FilterMetadata> */
    private array $defaultFiltersByModule = [];

    public static function resetMemoryState(): void
    {
        self::$sharedCompiledPayloads = [];
    }

    public function __construct(
        private readonly MetadataRepositoryInterface $fallback,
        private readonly string $compiledCacheFile
    ) {
    }

    /** {@inheritdoc} */
    public function findModule(string $moduleName): ModuleMetadata
    {
        if (isset($this->modulesByName[$moduleName])) {
            return $this->modulesByName[$moduleName];
        }

        $this->ensureLoaded();
        $row = $this->compiledData['modules'][$moduleName] ?? null;
        if ($row === null && str_contains($moduleName, '.')) {
            $baseName = explode('.', $moduleName, 2)[1];
            $row = $this->compiledData['modules'][$baseName] ?? null;
        }
        if ($row === null && str_starts_with($moduleName, 'system_')) {
            $row = $this->compiledData['modules'][substr($moduleName, 7)] ?? null;
        }
        if ($row !== null) {
            $mod = ModuleMetadata::fromRow($row);
            $this->modulesByName[$moduleName] = $mod;
            $this->modulesById[$mod->id] = $mod;
            return $mod;
        }

        return $this->fallback->findModule($moduleName);
    }

    /** {@inheritdoc} */
    public function findModuleById(int $moduleId): ModuleMetadata
    {
        if (isset($this->modulesById[$moduleId])) {
            return $this->modulesById[$moduleId];
        }

        $this->ensureLoaded();
        $row = $this->compiledData['modules_by_id'][$moduleId] ?? null;
        if ($row !== null) {
            $mod = ModuleMetadata::fromRow($row);
            $this->modulesById[$moduleId] = $mod;
            $this->modulesByName[$mod->name] = $mod;
            return $mod;
        }

        return $this->fallback->findModuleById($moduleId);
    }

    /** {@inheritdoc} */
    public function findAllActiveModules(): array
    {
        $this->ensureLoaded();
        $mods = $this->compiledData['modules'] ?? [];
        if (empty($mods)) {
            return $this->fallback->findAllActiveModules();
        }

        $result = [];
        foreach (array_keys($mods) as $name) {
            if (str_contains((string) $name, '.')) {
                continue;
            }
            $result[$name] = $this->findModule((string) $name);
        }

        return $result;
    }

    public function findFields(int $moduleId): array
    {
        if (isset($this->fieldsByModule[$moduleId])) {
            return BoundedLruMap::get($this->fieldsByModule, $moduleId, []);
        }

        $this->ensureLoaded();
        $rows = $this->compiledData['fields'][$moduleId] ?? null;
        if ($rows !== null) {
            $fields = $this->hydrateCompiledFields($rows);
            BoundedLruMap::put($this->fieldsByModule, $moduleId, $fields, self::MAX_HYDRATED_MODULES);
            return $fields;
        }

        return $this->fallback->findFields($moduleId);
    }

    public function findGlobalSearchFields(int $moduleId): array
    {
        $this->ensureLoaded();
        $rows = $this->compiledData['global_search_fields'][$moduleId] ?? null;
        if ($rows !== null) {
            return $this->hydrateCompiledFields($rows);
        }

        return $this->fallback->findGlobalSearchFields($moduleId);
    }

    public function findSections(int $moduleId): array
    {
        if (isset($this->sectionsByModule[$moduleId])) {
            return BoundedLruMap::get($this->sectionsByModule, $moduleId, []);
        }

        $this->ensureLoaded();
        $rows = $this->compiledData['sections'][$moduleId] ?? null;
        if ($rows !== null) {
            $sections = array_map([SectionMetadata::class, 'fromRow'], $rows);
            BoundedLruMap::put($this->sectionsByModule, $moduleId, $sections, self::MAX_HYDRATED_MODULES);
            return $sections;
        }

        return $this->fallback->findSections($moduleId);
    }

    public function findFilter(int $moduleId, ?int $filterId, ?int $userId = null): FilterMetadata
    {
        if ($filterId === null && $userId === null) {
            if (isset($this->defaultFiltersByModule[$moduleId])) {
                return $this->defaultFiltersByModule[$moduleId];
            }

            $this->ensureLoaded();
            $row = $this->compiledData['default_filters'][$moduleId] ?? null;
            if ($row !== null) {
                return $this->defaultFiltersByModule[$moduleId] = FilterMetadata::fromRow($row);
            }
        }

        return $this->fallback->findFilter($moduleId, $filterId, $userId);
    }

    public function findModuleFilters(int $moduleId, PermissionContext $context): array
    {
        return $this->fallback->findModuleFilters($moduleId, $context);
    }

    public function findWidget(int $widgetId): ?WidgetMetadata
    {
        return $this->fallback->findWidget($widgetId);
    }

    public function findAllActiveWidgets(): array
    {
        $this->ensureLoaded();
        return !empty($this->compiledData['widgets'])
            ? array_map([WidgetMetadata::class, 'fromRow'], $this->compiledData['widgets'])
            : $this->fallback->findAllActiveWidgets();
    }

    public function findGridRelationsByModule(int $moduleId): array
    {
        return $this->fallback->findGridRelationsByModule($moduleId);
    }

    public function findAllModuleOptions(): array
    {
        return $this->fallback->findAllModuleOptions();
    }

    public function findFacetedFilterOptions(ModuleMetadata $module, array $fields, PermissionContext $context): array
    {
        return $this->fallback->findFacetedFilterOptions($module, $fields, $context);
    }

    public function findAllUserOptions(?string $tablePrefix = null, ?PermissionContext $context = null): array
    {
        return $this->fallback->findAllUserOptions($tablePrefix, $context);
    }

    public function findAllStructureOptions(?string $tablePrefix = null, ?PermissionContext $context = null): array
    {
        return $this->fallback->findAllStructureOptions($tablePrefix, $context);
    }

    public function findAllPicklistOptions(?int $moduleId = null): array
    {
        return $this->fallback->findAllPicklistOptions($moduleId);
    }

    public function findAllUitypeOptions(): array
    {
        $this->ensureLoaded();
        return !empty($this->compiledData['uitypes'])
            ? $this->compiledData['uitypes']
            : $this->fallback->findAllUitypeOptions();
    }

    public function findPicklistValues(int $picklistId): array
    {
        $this->ensureLoaded();
        return $this->compiledData['picklist_values'][$picklistId] ?? $this->fallback->findPicklistValues($picklistId);
    }

    public function findRelationsBySourceModule(int $sourceModuleId): array
    {
        $this->ensureLoaded();
        return isset($this->compiledData['relations_1m'][$sourceModuleId])
            ? array_map([Relation1mMetadata::class, 'fromRow'], $this->compiledData['relations_1m'][$sourceModuleId])
            : $this->fallback->findRelationsBySourceModule($sourceModuleId);
    }

    public function findMmRelationsBySourceModule(int $sourceModuleId): array
    {
        return $this->fallback->findMmRelationsBySourceModule($sourceModuleId);
    }

    /** {@inheritdoc} */
    public function clearCache(?int $moduleId = null): void
    {
        $this->purgeCompiledCacheFile();
        CompiledMetadataFileCleaner::purgeCrossTierCaches(
            dirname($this->compiledCacheFile, 2),
            false,
            'CachedMetadataRepository'
        );
        $this->fallback->clearCache($moduleId);
    }

    /**
     * Releases hydrated DTO object graphs while keeping persistent compiled files untouched.
     */
    public function releaseHydratedDtos(): void
    {
        $this->compiledData = null;
        $this->modulesByName = [];
        $this->modulesById = [];
        $this->fieldsByModule = [];
        $this->sectionsByModule = [];
        $this->defaultFiltersByModule = [];
    }

    /** {@inheritdoc} */
    public function invalidateModule(string $moduleName, ?int $moduleId = null): void
    {
        $this->purgeCompiledCacheFile();
        if ($this->fallback instanceof MetadataCacheInvalidatorInterface) {
            $this->fallback->invalidateModule($moduleName, $moduleId);
        }
    }

    /** {@inheritdoc} */
    public function invalidateAll(): void
    {
        $this->clearCache();
        if ($this->fallback instanceof MetadataCacheInvalidatorInterface) {
            $this->fallback->invalidateAll();
        }
    }

    /** {@inheritdoc} */
    public function invalidatePicklists(?int $moduleId = null): void
    {
        $this->purgeCompiledCacheFile();
        if ($this->fallback instanceof MetadataCacheInvalidatorInterface) {
            $this->fallback->invalidatePicklists($moduleId);
        }
    }

    /** {@inheritdoc} */
    public function invalidateFilters(int $moduleId, ?int $filterId = null, ?int $userId = null): void
    {
        $this->purgeCompiledCacheFile();
        if ($this->fallback instanceof MetadataCacheInvalidatorInterface) {
            $this->fallback->invalidateFilters($moduleId, $filterId, $userId);
        }
    }

    private function purgeCompiledCacheFile(): void
    {
        $this->releaseHydratedDtos();
        self::$sharedCompiledPayloads = [];
        CompiledMetadataFileCleaner::removeFile($this->compiledCacheFile, true, 'CachedMetadataRepository');
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, FieldMetadata>
     */
    private function hydrateCompiledFields(array $rows): array
    {
        $pvs = is_array($this->compiledData['picklist_values'] ?? null)
            ? $this->compiledData['picklist_values']
            : [];
        $enriched = PicklistBadgeMetadataResolver::enrichCompiledFieldRows($rows, $pvs);

        return array_map([FieldMetadata::class, 'fromRow'], $enriched);
    }

    private function ensureLoaded(): void
    {
        if ($this->compiledData !== null) {
            return;
        }
        if (is_file($this->compiledCacheFile) && is_readable($this->compiledCacheFile)) {
            $rawMtime = filemtime($this->compiledCacheFile);
            $sharedKey = $this->compiledCacheFile . ':' . ($rawMtime !== false ? $rawMtime : 0);
            if (isset(self::$sharedCompiledPayloads[$sharedKey])) {
                $this->compiledData = BoundedLruMap::get(self::$sharedCompiledPayloads, $sharedKey, []);
                return;
            }
            $data = include $this->compiledCacheFile;
            if (is_array($data)) {
                BoundedLruMap::put(
                    self::$sharedCompiledPayloads,
                    $sharedKey,
                    $data,
                    self::MAX_SHARED_COMPILED_FILES,
                    self::class
                );
                $this->compiledData = $data;
                return;
            }
        }
        $this->compiledData = [];
    }
}
