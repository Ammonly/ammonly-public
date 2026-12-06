<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Infrastructure\Cache;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Model\AccessRule;
use App\Core\Access\Domain\Model\ModuleAccessLevel;
use App\Core\Access\Domain\Repository\AccessRepositoryInterface;
use App\Core\Memory\Domain\Contract\RequestMemoryResettableInterface;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use FilesystemIterator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Yiisoft\Cache\CacheInterface;

/**
 * High-performance Cached Decorator for AccessRepositoryInterface.
 *
 * Implements two-tier caching (in-memory request cache and optional persistent CacheInterface)
 * for module access tiers to eliminate SQL queries during standard user navigation.
 * Automatically invalidates cache strictly after write/recompilation completion.
 *
 * @package App\Core\Access\Infrastructure\Cache
 */
final class CachedAccessRepository implements AccessRepositoryInterface, RequestMemoryResettableInterface
{
    private const string CACHE_KEY_LEVELS = 'ammonly_access_module_levels';

    /** @var array<string, ModuleAccessLevel>|null */
    private ?array $memoryLevels = null;

    /** @var array<string, array{hit: true, val: ?bool}> */
    private array $memoryModuleActions = [];

    /** @var array<string, bool> Shared-owner verdicts; the same few owners repeat across every listed row. */
    private array $memorySharedOwner = [];

    private readonly string $cacheKey;

    /**
     * CachedAccessRepository constructor.
     *
     * @param AccessRepositoryInterface $inner               Concrete access repository (e.g. SqlAccessRepository).
     * @param CacheInterface|null       $cache               Persistent cache interface (optional).
     * @param string|null               $tierPrefix          Optional tier table prefix for cache isolation.
     * @param string|null               $runtimeCacheBaseDir Optional runtime cache base directory override.
     */
    public function __construct(
        private readonly AccessRepositoryInterface $inner,
        private readonly ?CacheInterface           $cache = null,
        ?string $tierPrefix = null,
        private readonly ?string $runtimeCacheBaseDir = null,
    ) {
        $resolved = $tierPrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolved);
        $canonicalPrefix = TierRegistry::findByPrefix($resolved)->prefix ?? $tier?->prefix();
        if ($canonicalPrefix !== $resolved) {
            throw new InvalidArgumentException(sprintf('Invalid tier table prefix: "%s".', $resolved));
        }
        $cleanPrefix = trim($canonicalPrefix, '_');
        $this->cacheKey = self::CACHE_KEY_LEVELS . '_' . $cleanPrefix;
    }

    public function getModuleLevel(string $moduleName): ModuleAccessLevel
    {
        $levels = $this->loadAllLevels();

        return $levels[$moduleName] ?? ModuleAccessLevel::PRIVATE;
    }

    public function getAllModuleLevels(): array
    {
        return $this->loadAllLevels();
    }

    public function setModuleLevel(string $moduleName, ModuleAccessLevel $level, ?int $updatedBy = null): void
    {
        try {
            $this->inner->setModuleLevel($moduleName, $level, $updatedBy);
        } finally {
            $this->invalidateCache();
        }
    }

    public function setModuleLevelsBatch(array $moduleNames, ModuleAccessLevel $level, ?int $updatedBy = null): void
    {
        try {
            $this->inner->setModuleLevelsBatch($moduleNames, $level, $updatedBy);
        } finally {
            $this->invalidateCache();
        }
    }

    public function findRulesByModule(string $moduleName): array
    {
        return $this->inner->findRulesByModule($moduleName);
    }

    public function findRulesByAccessId(int $accessId, ?string $moduleName = null): array
    {
        return $this->inner->findRulesByAccessId($accessId, $moduleName);
    }

    public function countRulesByModule(): array
    {
        return $this->inner->countRulesByModule();
    }

    public function findRuleById(int $id): ?AccessRule
    {
        return $this->inner->findRuleById($id);
    }

    public function saveRule(AccessRule $rule): int
    {
        try {
            return $this->inner->saveRule($rule);
        } finally {
            $this->invalidateCache();
        }
    }

    public function deleteRule(int $id): bool
    {
        try {
            return $this->inner->deleteRule($id);
        } finally {
            $this->invalidateCache();
        }
    }

    public function findMatchingRules(
        string $moduleName,
        int $actorUserId,
        array $actorStructureIds = [],
        ?int $actorAccessId = null
    ): array {
        return $this->inner->findMatchingRules($moduleName, $actorUserId, $actorStructureIds, $actorAccessId);
    }

    public function canAccessNonCrudModule(
        string $moduleName,
        int $actorUserId,
        array $actorStructureIds = [],
        ?int $actorAccessId = null
    ): bool {
        return $this->inner->canAccessNonCrudModule($moduleName, $actorUserId, $actorStructureIds, $actorAccessId);
    }

    public function recompileModule(string $moduleName): void
    {
        try {
            $this->inner->recompileModule($moduleName);
        } finally {
            $this->invalidateCache();
        }
    }

    public function recompileModulesBatch(array $moduleNames): void
    {
        try {
            $this->inner->recompileModulesBatch($moduleNames);
        } finally {
            $this->invalidateCache();
        }
    }

    public function recompileUser(int $userId): void
    {
        try {
            $this->inner->recompileUser($userId);
        } finally {
            $this->invalidateCache();
        }
    }

    public function recompileAll(): void
    {
        try {
            $this->inner->recompileAll();
        } finally {
            $this->invalidateCache();
        }
    }

    public function hasSharedOwnerAccess(
        string $moduleName,
        int    $actorUserId,
        string $ownerType,
        int    $ownerId,
        string $action = 'read'
    ): bool {
        $key = $moduleName . ':' . $actorUserId . ':' . $ownerType . ':' . $ownerId . ':' . $action;

        return $this->memorySharedOwner[$key]
            ??= $this->inner->hasSharedOwnerAccess($moduleName, $actorUserId, $ownerType, $ownerId, $action);
    }

    public function hasModuleActionPermission(
        string $moduleName,
        int    $actorUserId,
        array  $actorStructureIds,
        string $action,
        ?int   $actorAccessId = null
    ): ?bool {
        $accessKey = $actorAccessId !== null ? (string) $actorAccessId : 'any';
        $key = $moduleName . ':' . $actorUserId . ':' . implode(',', $actorStructureIds)
            . ':' . $action . ':' . $accessKey;
        if (isset($this->memoryModuleActions[$key])) {
            return $this->memoryModuleActions[$key]['val'];
        }
        $val = $this->inner->hasModuleActionPermission(
            $moduleName,
            $actorUserId,
            $actorStructureIds,
            $action,
            $actorAccessId
        );
        $this->memoryModuleActions[$key] = ['hit' => true, 'val' => $val];

        return $val;
    }

    public function resetRequestMemory(): void
    {
        $this->memoryLevels = null;
        $this->memoryModuleActions = [];
        $this->memorySharedOwner = [];
    }

    /**
     * Loads all module levels from memory, persistent cache, or inner repository.
     *
     * @return array<string, ModuleAccessLevel>
     */
    private function loadAllLevels(): array
    {
        if ($this->memoryLevels !== null) {
            return $this->memoryLevels;
        }

        if ($this->cache !== null) {
            /** @var mixed $cachedRaw */
            $cachedRaw = $this->cache->getOrSet(
                $this->cacheKey,
                fn(): array => $this->serializeLevels($this->inner->getAllModuleLevels()),
                3600
            );

            if (is_array($cachedRaw)) {
                $this->memoryLevels = $this->deserializeLevels($cachedRaw);

                return $this->memoryLevels;
            }
        }

        $this->memoryLevels = $this->inner->getAllModuleLevels();

        return $this->memoryLevels;
    }

    /**
     * Invalidates in-memory cache, targeted persistent cache key, and sandboxed security `.bin` files.
     */
    public function invalidateCache(): void
    {
        $this->memoryLevels = null;
        $this->memoryModuleActions = [];
        $this->memorySharedOwner = [];
        if ($this->cache !== null) {
            $this->cache->remove($this->cacheKey);
        }
        $baseCacheDir = $this->runtimeCacheBaseDir ?? (dirname(__DIR__, 5) . '/storage/runtime/cache');
        $this->purgeSecurityBinDirectories($baseCacheDir);
    }

    private function purgeSecurityBinDirectories(string $baseCacheDir): void
    {
        if ($baseCacheDir === '' || is_link($baseCacheDir)) {
            return;
        }
        $realBase = realpath($baseCacheDir);
        if ($realBase === false || !is_dir($realBase)) {
            return;
        }
        $tierDirs = array_map(static fn(string $n): string => $n . '/security', TierRegistry::names());
        $relativeDirs = ['security', ...$tierDirs];
        foreach ($relativeDirs as $relDir) {
            $candidateDir = $realBase . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relDir);
            if (!is_dir($candidateDir) || is_link($candidateDir)) {
                continue;
            }
            $realSecDir = realpath($candidateDir);
            if ($realSecDir !== false && SafeStoragePathResolver::isWithinBoundary($realBase, $realSecDir)) {
                $this->purgeSecurityBinDirectory($realSecDir);
            }
        }
    }

    private function purgeSecurityBinDirectory(string $realSecurityDir): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($realSecurityDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        /** @var SplFileInfo $item */
        foreach ($iterator as $item) {
            if ($item->isLink() || !$item->isFile() || !str_ends_with($item->getFilename(), '.bin')) {
                continue;
            }
            $pathname = $item->getPathname();
            $relativePath = ltrim(substr($pathname, strlen($realSecurityDir)), '/\\');
            $safeTarget = SafeStoragePathResolver::resolveWritable($realSecurityDir, $relativePath);
            if ($safeTarget !== null) {
                $this->unlinkBinFileSafely($safeTarget);
            }
        }
    }

    private function unlinkBinFileSafely(string $safeTarget): void
    {
        if (!is_file($safeTarget) || is_link($safeTarget)) {
            return;
        }
        $lastError = null;
        set_error_handler(static function (int $severity, string $message) use (&$lastError): bool {
            unset($severity);
            $lastError = $message;

            return true;
        });
        try {
            $deleted = unlink($safeTarget);
        } finally {
            restore_error_handler();
        }
        if (!$deleted) {
            error_log(sprintf(
                'CachedAccessRepository: failed to unlink cache file "%s": %s',
                $safeTarget,
                $lastError ?? 'unknown filesystem error'
            ));
        }
    }

    /**
     * @param array<string, ModuleAccessLevel> $levels
     * @return array<string, string>
     */
    private function serializeLevels(array $levels): array
    {
        $raw = [];
        foreach ($levels as $mod => $lvl) {
            $raw[$mod] = $lvl->value;
        }

        return $raw;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, ModuleAccessLevel>
     */
    private function deserializeLevels(array $raw): array
    {
        $levels = [];
        foreach ($raw as $mod => $val) {
            if (is_string($val)) {
                $levels[$mod] = ModuleAccessLevel::tryFrom($val) ?? ModuleAccessLevel::PRIVATE;
            }
        }

        return $levels;
    }
}
