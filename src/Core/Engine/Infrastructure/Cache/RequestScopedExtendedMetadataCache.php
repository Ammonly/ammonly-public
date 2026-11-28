<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Cache;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationGridMetadata;
use App\Core\Engine\Domain\Model\WidgetMetadata;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;

/**
 * Request-scoped in-memory cache for extended metadata: picklists, uitypes, relations, and widgets.
 *
 * @package App\Core\Engine\Infrastructure\Cache
 */
final class RequestScopedExtendedMetadataCache
{
    /** @var array<string|int, array<int, array<string, mixed>>> */
    private array $picklistOptionsCache = [];

    /** @var array<int, array{id: int, name: string, label: string}>|null */
    private ?array $uitypeOptionsCache = null;

    /** @var array<int, array<int, array<string, mixed>>> */
    private array $picklistValuesCache = [];

    /** @var array<int, array<int, \App\Core\Engine\Domain\Model\Relation1mMetadata>> */
    private array $relationsCache = [];

    /** @var array<int, array<int, \App\Core\Engine\Domain\Model\RelationMmMetadata>> */
    private array $mmRelationsCache = [];

    /** @var array<int, WidgetMetadata> */
    private array $widgetCache = [];

    /** @var array<int, WidgetMetadata>|null */
    private ?array $activeWidgetsCache = null;

    /** @var array<string, array<int, RelationGridMetadata>> */
    private array $gridRelationsByModuleCache = [];

    public function __construct(private readonly MetadataRepositoryInterface $inner)
    {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function findAllPicklistOptions(?int $moduleId = null): array
    {
        $cacheKey = $moduleId !== null ? (string) $moduleId : 'all';

        if (!isset($this->picklistOptionsCache[$cacheKey])) {
            $this->picklistOptionsCache[$cacheKey] = $this->inner->findAllPicklistOptions($moduleId);
        }

        return $this->picklistOptionsCache[$cacheKey];
    }

    /**
     * @return array<int, array{id: int, name: string, label: string}>
     */
    public function findAllUitypeOptions(): array
    {
        if ($this->uitypeOptionsCache === null) {
            $this->uitypeOptionsCache = $this->inner->findAllUitypeOptions();
        }

        return $this->uitypeOptionsCache;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function findPicklistValues(int $picklistId): array
    {
        if (!isset($this->picklistValuesCache[$picklistId])) {
            $this->picklistValuesCache[$picklistId] = $this->inner->findPicklistValues($picklistId);
        }

        return $this->picklistValuesCache[$picklistId];
    }

    public function findWidget(int $widgetId): ?WidgetMetadata
    {
        if (!isset($this->widgetCache[$widgetId])) {
            $widget = $this->inner->findWidget($widgetId);
            if ($widget !== null) {
                $this->widgetCache[$widgetId] = $widget;
            }
            return $widget;
        }

        return $this->widgetCache[$widgetId];
    }

    /**
     * @return array<int, WidgetMetadata>
     */
    public function findAllActiveWidgets(): array
    {
        if ($this->activeWidgetsCache === null) {
            $this->activeWidgetsCache = $this->inner->findAllActiveWidgets();
        }

        return $this->activeWidgetsCache;
    }

    /**
     * @return array<int, RelationGridMetadata>
     */
    public function findGridRelationsByModule(int $moduleId): array
    {
        if (!isset($this->gridRelationsByModuleCache[$moduleId])) {
            $this->gridRelationsByModuleCache[$moduleId] = $this->inner->findGridRelationsByModule(
                $moduleId
            );
        }

        return $this->gridRelationsByModuleCache[$moduleId];
    }

    /**
     * @return array<int, \App\Core\Engine\Domain\Model\Relation1mMetadata>
     */
    public function findRelationsBySourceModule(int $sourceModuleId): array
    {
        if (!isset($this->relationsCache[$sourceModuleId])) {
            $this->relationsCache[$sourceModuleId] = $this->inner->findRelationsBySourceModule($sourceModuleId);
        }

        return $this->relationsCache[$sourceModuleId];
    }

    /**
     * @return array<int, \App\Core\Engine\Domain\Model\RelationMmMetadata>
     */
    public function findMmRelationsBySourceModule(int $sourceModuleId): array
    {
        if (!isset($this->mmRelationsCache[$sourceModuleId])) {
            $this->mmRelationsCache[$sourceModuleId] = $this->inner->findMmRelationsBySourceModule($sourceModuleId);
        }

        return $this->mmRelationsCache[$sourceModuleId];
    }

    public function clearCache(?int $moduleId = null): void
    {
        if ($moduleId !== null) {
            unset($this->relationsCache[$moduleId]);
            unset($this->mmRelationsCache[$moduleId]);
            unset($this->picklistOptionsCache[(string) $moduleId]);
            unset($this->picklistOptionsCache['all']);
            $this->picklistValuesCache = [];
            $this->gridRelationsByModuleCache = [];
        } else {
            $this->relationsCache = [];
            $this->mmRelationsCache = [];
            $this->widgetCache = [];
            $this->activeWidgetsCache = null;
            $this->gridRelationsByModuleCache = [];
            $this->picklistOptionsCache = [];
            $this->picklistValuesCache = [];
            $this->uitypeOptionsCache = null;
        }
    }
}
