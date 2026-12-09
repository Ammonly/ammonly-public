<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Cache;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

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
use Yiisoft\Cache\CacheInterface;

/**
 * Persistent Metadata Cache Decorator.
 *
 * Decorates MetadataRepositoryInterface using Yiisoft CacheInterface for
 * cross-request persistent caching of schemas, fields, picklists and filters.
 *
 * @package App\Core\Engine\Infrastructure\Cache
 */
final readonly class PersistentMetadataCache implements MetadataRepositoryInterface, MetadataCacheInvalidatorInterface
{
    use PersistentCacheHelperTrait;
    use PersistentMetadataInvalidatorTrait;

    private const string KEY_PREFIX = 'ammonly_meta_';
    private const int DEFAULT_TTL = 3600;

    /**
     * PersistentMetadataCache constructor.
     *
     * @param MetadataRepositoryInterface $inner Decorated metadata repository.
     * @param CacheInterface              $cache Yiisoft Cache implementation.
     * @param int                         $ttl   Time to live in seconds.
     */
    public function __construct(
        private MetadataRepositoryInterface $inner,
        private CacheInterface $cache,
        private int $ttl = self::DEFAULT_TTL,
    ) {
    }

    /** {@inheritdoc} */
    public function findModule(string $moduleName): ModuleMetadata
    {
        $key = self::KEY_PREFIX . 'mod_name_' . $moduleName;

        /** @var ModuleMetadata */
        return $this->safeGetOrSet(
            $this->cache,
            $key,
            fn(): ModuleMetadata => $this->inner->findModule($moduleName),
            $this->ttl
        );
    }

    /** {@inheritdoc} */
    public function findModuleById(int $moduleId): ModuleMetadata
    {
        $key = self::KEY_PREFIX . 'mod_id_' . $moduleId;

        /** @var ModuleMetadata */
        return $this->safeGetOrSet(
            $this->cache,
            $key,
            fn(): ModuleMetadata => $this->inner->findModuleById($moduleId),
            $this->ttl
        );
    }

    /** {@inheritdoc} */
    public function findAllActiveModules(): array
    {
        $key = self::KEY_PREFIX . 'all_active_mods';

        /** @var array<string, ModuleMetadata>|null $cached */
        $cached = $this->safeGetOrSet(
            $this->cache,
            $key,
            fn(): array => $this->inner->findAllActiveModules(),
            $this->ttl
        );

        return $cached ?? [];
    }

    /** {@inheritdoc} */
    public function findFields(int $moduleId): array
    {
        $key = self::KEY_PREFIX . 'fields_mod_' . $moduleId;

        /** @var array<int, FieldMetadata> */
        return $this->safeGetOrSet(
            $this->cache,
            $key,
            fn(): array => $this->inner->findFields($moduleId),
            $this->ttl
        );
    }

    /** {@inheritdoc} */
    public function findGlobalSearchFields(int $moduleId): array
    {
        $key = self::KEY_PREFIX . 'search_fields_mod_' . $moduleId;

        /** @var array<int, FieldMetadata> */
        return $this->safeGetOrSet(
            $this->cache,
            $key,
            fn(): array => $this->inner->findGlobalSearchFields($moduleId),
            $this->ttl
        );
    }

    /** {@inheritdoc} */
    public function findSections(int $moduleId): array
    {
        $key = self::KEY_PREFIX . 'sections_mod_' . $moduleId;

        /** @var array<int, SectionMetadata> */
        return $this->safeGetOrSet(
            $this->cache,
            $key,
            fn(): array => $this->inner->findSections($moduleId),
            $this->ttl
        );
    }

    /** {@inheritdoc} */
    public function findFilter(int $moduleId, ?int $filterId, ?int $userId = null): FilterMetadata
    {
        $epoch = $this->getFilterEpoch($moduleId);
        $userSuffix = $userId !== null ? '_u' . $userId : '_anon';
        $key = self::KEY_PREFIX . 'filter_mod_' . $moduleId . '_e' . $epoch . '_' . ($filterId ?? 'default')
            . $userSuffix;

        /** @var FilterMetadata */
        return $this->safeGetOrSet(
            $this->cache,
            $key,
            fn(): FilterMetadata => $this->inner->findFilter($moduleId, $filterId, $userId),
            $this->ttl
        );
    }

    /** {@inheritdoc} */
    public function findModuleFilters(int $moduleId, PermissionContext $context): array
    {
        $epoch    = $this->getFilterEpoch($moduleId);
        $actorKey = $context->getCacheScopeKey();
        $key      = self::KEY_PREFIX . 'mod_filters_' . $moduleId . '_e' . $epoch . '_' . $actorKey;

        /** @var array<int, FilterMetadata> */
        return $this->safeGetOrSet(
            $this->cache,
            $key,
            fn(): array => $this->inner->findModuleFilters($moduleId, $context),
            $this->ttl
        );
    }

    /** {@inheritdoc} */
    public function findAllModuleOptions(): array
    {
        $key = self::KEY_PREFIX . 'all_mod_opts';

        /** @var array<int, array{id: int, name: string, label: string}> */
        return $this->safeGetOrSet(
            $this->cache,
            $key,
            fn(): array => $this->inner->findAllModuleOptions(),
            $this->ttl
        );
    }

    /** {@inheritdoc} */
    public function findFacetedFilterOptions(
        ModuleMetadata    $module,
        array             $fields,
        PermissionContext $context
    ): array {
        $filterEpoch = $this->getFilterEpoch($module->id);
        $picklistEpoch = $this->getPicklistsEpoch();
        $actorKey = $context->getCacheScopeKey();
        $key = self::KEY_PREFIX . 'faceted_' . $module->id . '_e' . $filterEpoch . '_' . $picklistEpoch . '_'
            . $actorKey;

        /** @var array<string, array<int, array{id: int|string, label: string, is_active?: int}>> */
        return $this->safeGetOrSet(
            $this->cache,
            $key,
            fn(): array => $this->inner->findFacetedFilterOptions($module, $fields, $context),
            $this->ttl
        );
    }

    /** {@inheritdoc} */
    public function findAllUserOptions(?string $tablePrefix = null, ?PermissionContext $context = null): array
    {
        $key = self::KEY_PREFIX . 'all_usr_opts_' . ($tablePrefix ?? 'def') . self::buildContextSuffix($context);

        /** @var array<int, array{id: int, label: string, is_active?: int}> */
        return $this->safeGetOrSet(
            $this->cache,
            $key,
            fn(): array => $this->inner->findAllUserOptions($tablePrefix, $context),
            $this->ttl
        );
    }

    /** {@inheritdoc} */
    public function findAllStructureOptions(?string $tablePrefix = null, ?PermissionContext $context = null): array
    {
        $key = self::KEY_PREFIX . 'all_str_opts_' . ($tablePrefix ?? 'def') . self::buildContextSuffix($context);

        /** @var array<int, array{id: int, label: string, is_active?: int}> */
        return $this->safeGetOrSet(
            $this->cache,
            $key,
            fn(): array => $this->inner->findAllStructureOptions($tablePrefix, $context),
            $this->ttl
        );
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
    public function findAllPicklistOptions(?int $moduleId = null): array
    {
        $epoch = $this->getPicklistsEpoch();
        $key = self::KEY_PREFIX . 'all_pkl_opts_e' . $epoch . '_' . ($moduleId ?? 'all');

        /** @var array<int, array<string, mixed>> */
        return $this->safeGetOrSet(
            $this->cache,
            $key,
            fn(): array => $this->inner->findAllPicklistOptions($moduleId),
            $this->ttl
        );
    }

    /** {@inheritdoc} */
    public function findAllUitypeOptions(): array
    {
        $key = self::KEY_PREFIX . 'all_uitype_opts';

        /** @var array<int, array{id: int, name: string, label: string}> */
        return $this->safeGetOrSet(
            $this->cache,
            $key,
            fn(): array => $this->inner->findAllUitypeOptions(),
            $this->ttl
        );
    }

    /** {@inheritdoc} */
    public function findPicklistValues(int $picklistId): array
    {
        $epoch = $this->getPicklistsEpoch();
        $key = self::KEY_PREFIX . 'pkl_vals_e' . $epoch . '_' . $picklistId;

        /** @var array<int, array<string, mixed>> */
        return $this->safeGetOrSet(
            $this->cache,
            $key,
            fn(): array => $this->inner->findPicklistValues($picklistId),
            $this->ttl
        );
    }

    /** {@inheritdoc} */
    public function findWidget(int $widgetId): ?WidgetMetadata
    {
        $key = self::KEY_PREFIX . 'widget_id_' . $widgetId;

        /** @var WidgetMetadata|null */
        return $this->safeGetOrSet(
            $this->cache,
            $key,
            fn(): ?WidgetMetadata => $this->inner->findWidget($widgetId),
            $this->ttl
        );
    }

    /** {@inheritdoc} */
    public function findAllActiveWidgets(): array
    {
        $key = self::KEY_PREFIX . 'all_active_widgets';

        /** @var array<int, WidgetMetadata> */
        return $this->safeGetOrSet(
            $this->cache,
            $key,
            fn(): array => $this->inner->findAllActiveWidgets(),
            $this->ttl
        );
    }

    /** {@inheritdoc} */
    public function findGridRelationsByModule(int $moduleId): array
    {
        $key = self::KEY_PREFIX . 'grid_rels_mod_' . $moduleId;

        /** @var array<int, RelationGridMetadata> */
        return $this->safeGetOrSet(
            $this->cache,
            $key,
            fn(): array => $this->inner->findGridRelationsByModule($moduleId),
            $this->ttl
        );
    }

    /** {@inheritdoc} */
    public function findRelationsBySourceModule(int $sourceModuleId): array
    {
        $key = self::KEY_PREFIX . 'relations_mod_' . $sourceModuleId;

        /** @var array<int, Relation1mMetadata> */
        return $this->safeGetOrSet(
            $this->cache,
            $key,
            fn(): array => $this->inner->findRelationsBySourceModule($sourceModuleId),
            $this->ttl
        );
    }

    /** {@inheritdoc} */
    public function findMmRelationsBySourceModule(int $sourceModuleId): array
    {
        $key = self::KEY_PREFIX . 'relations_mm_mod_' . $sourceModuleId;

        /** @var array<int, RelationMmMetadata> */
        return $this->safeGetOrSet(
            $this->cache,
            $key,
            fn(): array => $this->inner->findMmRelationsBySourceModule($sourceModuleId),
            $this->ttl
        );
    }
}
