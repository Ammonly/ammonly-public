<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Cache;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Repository\MetadataCacheInvalidatorInterface;
use Exception;

/**
 * Trait providing cache invalidation logic for PersistentMetadataCache.
 *
 * @package App\Core\Engine\Infrastructure\Cache
 */
trait PersistentMetadataInvalidatorTrait
{
    /** {@inheritdoc} */
    public function invalidateModule(string $moduleName, ?int $moduleId = null): void
    {
        try {
            $this->cache->remove(self::KEY_PREFIX . 'mod_name_' . $moduleName);
            $resolvedId = $moduleId;

            if ($resolvedId === null) {
                try {
                    $mod = $this->inner->findModule($moduleName);
                    $resolvedId = (int) $mod->id;
                } catch (Exception) {
                    $resolvedId = null;
                }
            }

            if ($resolvedId !== null && $resolvedId > 0) {
                $this->removeModuleSpecificKeys($resolvedId);
            }

            $this->cache->remove(self::KEY_PREFIX . 'all_active_mods');
            $this->cache->remove(self::KEY_PREFIX . 'all_mod_opts');
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        $this->purgeCrossTierRuntimeCaches();
        $this->inner->clearCache($moduleId);
    }

    /** {@inheritdoc} */
    public function invalidateAll(): void
    {
        try {
            $this->cache->psr()->clear();
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        $this->purgeCrossTierRuntimeCaches();
        $this->inner->clearCache(null);
    }

    /** {@inheritdoc} */
    public function invalidatePicklists(?int $moduleId = null): void
    {
        try {
            $this->bumpEpoch(self::KEY_PREFIX . 'picklists_epoch');
            $this->cache->remove(self::KEY_PREFIX . 'all_pkl_opts_all');
            if ($moduleId !== null) {
                $this->cache->remove(self::KEY_PREFIX . 'all_pkl_opts_' . $moduleId);
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        if ($this->inner instanceof MetadataCacheInvalidatorInterface) {
            $this->inner->invalidatePicklists($moduleId);
        }
    }

    /** {@inheritdoc} */
    public function invalidateFilters(int $moduleId, ?int $filterId = null, ?int $userId = null): void
    {
        try {
            $this->bumpEpoch(self::KEY_PREFIX . 'filters_epoch_' . $moduleId);
            if ($filterId !== null) {
                $this->cache->remove(self::KEY_PREFIX . 'filter_mod_' . $moduleId . '_' . $filterId);
                if ($userId !== null) {
                    $this->cache->remove(
                        self::KEY_PREFIX . 'filter_mod_' . $moduleId . '_' . $filterId . '_u' . $userId
                    );
                }
            }
            $this->cache->remove(self::KEY_PREFIX . 'filter_mod_' . $moduleId . '_default');
            if ($userId !== null) {
                $this->cache->remove(self::KEY_PREFIX . 'filter_mod_' . $moduleId . '_default_u' . $userId);
                $this->cache->remove(self::KEY_PREFIX . 'mod_filters_' . $moduleId . '_u' . $userId);
            }
            $this->cache->remove(self::KEY_PREFIX . 'mod_filters_' . $moduleId . '_su');
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        if ($this->inner instanceof MetadataCacheInvalidatorInterface) {
            $this->inner->invalidateFilters($moduleId, $filterId, $userId);
        }
    }

    /** {@inheritdoc} */
    public function clearCache(?int $moduleId = null): void
    {
        if ($moduleId !== null) {
            try {
                $this->removeModuleSpecificKeys($moduleId);
                $this->cache->remove(self::KEY_PREFIX . 'all_active_mods');
                $this->cache->remove(self::KEY_PREFIX . 'all_mod_opts');
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
            $this->inner->clearCache($moduleId);
            return;
        }

        $this->invalidateAll();
    }

    private function getFilterEpoch(int $moduleId): int
    {
        return $this->readEpoch(self::KEY_PREFIX . 'filters_epoch_' . $moduleId);
    }

    private function getPicklistsEpoch(): int
    {
        return $this->readEpoch(self::KEY_PREFIX . 'picklists_epoch');
    }

    private function readEpoch(string $epochKey): int
    {
        try {
            $stored = $this->cache->psr()->get($epochKey);

            return is_int($stored) && $stored > 0 ? $stored : 1;
        } catch (Exception $e) {
            error_log($e->getMessage());

            return 1;
        }
    }

    private function bumpEpoch(string $epochKey): void
    {
        $next = $this->readEpoch($epochKey) + 1;
        $epochTtl = max($this->ttl * 2, 86400);
        $this->cache->psr()->set($epochKey, $next, $epochTtl);
    }

    private function removeModuleSpecificKeys(int $moduleId): void
    {
        $this->cache->remove(self::KEY_PREFIX . 'fields_mod_' . $moduleId);
        $this->cache->remove(self::KEY_PREFIX . 'search_fields_mod_' . $moduleId);
        $this->cache->remove(self::KEY_PREFIX . 'sections_mod_' . $moduleId);
        $this->cache->remove(self::KEY_PREFIX . 'mod_id_' . $moduleId);
        $this->cache->remove(self::KEY_PREFIX . 'relations_mod_' . $moduleId);
        $this->cache->remove(self::KEY_PREFIX . 'relations_mm_mod_' . $moduleId);
        $this->cache->remove(self::KEY_PREFIX . 'all_pkl_opts_' . $moduleId);
        $this->cache->remove(self::KEY_PREFIX . 'all_active_widgets');
        $this->bumpEpoch(self::KEY_PREFIX . 'picklists_epoch');
        $this->invalidateFilters($moduleId);
    }

    private function purgeCrossTierRuntimeCaches(): void
    {
        CompiledMetadataFileCleaner::purgeCrossTierCaches(
            dirname(__DIR__, 5) . '/storage/runtime/cache',
            true,
            'PersistentMetadataCache'
        );
    }
}
