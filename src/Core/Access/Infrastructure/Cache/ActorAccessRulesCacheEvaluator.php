<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Infrastructure\Cache;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Model\AccessRule;
use App\Core\Access\Domain\Model\AccessRuleType;
use App\Core\Access\Domain\Model\ModuleAccessLevel;
use App\Core\Access\Domain\Repository\ActorAccessRulesBatchLoaderInterface;
use App\Core\Access\Infrastructure\Repository\AccessRuleEntityHydrator;
use Yiisoft\Cache\CacheInterface;

/**
 * Evaluates module CBAC rules from a single batch-loaded, two-tier cached actor rule map.
 */
final class ActorAccessRulesCacheEvaluator
{
    private const int CACHE_TTL_SECONDS = 3600;
    private const int MAX_PERSISTED_ACTOR_SCOPES = 128;

    /** @var array<string, array<string, list<AccessRule>>> */
    private array $memoryActorRules = [];

    public function __construct(
        private readonly ActorAccessRulesBatchLoaderInterface $batchLoader,
        private readonly ?CacheInterface $cache,
        private readonly string $cacheKey,
    ) {
    }

    public function resetMemory(): void
    {
        $this->memoryActorRules = [];
    }

    public function invalidatePersistent(): void
    {
        $this->memoryActorRules = [];
        $this->cache?->remove($this->cacheKey);
    }

    /**
     * @param array<int, int> $actorStructureIds
     * @return list<AccessRule>
     */
    public function findMatchingRules(
        string $moduleName,
        int $actorUserId,
        array $actorStructureIds = [],
        ?int $actorAccessId = null,
    ): array {
        if ($actorUserId <= 0 || ($actorAccessId !== null && $actorAccessId <= 0)) {
            return [];
        }

        $byModule = $this->loadActorRulesByModule($actorUserId, $actorStructureIds);
        $rules = $byModule[$moduleName] ?? [];
        if ($actorAccessId === null || $rules === []) {
            return $rules;
        }

        return array_values(
            array_filter($rules, static fn(AccessRule $rule): bool => $rule->accessId === $actorAccessId)
        );
    }

    /**
     * @param array<int, int> $actorStructureIds
     */
    public function hasModuleActionPermission(
        string $moduleName,
        int $actorUserId,
        array $actorStructureIds,
        string $action,
        ?int $actorAccessId = null,
    ): ?bool {
        $rules = $this->findMatchingRules($moduleName, $actorUserId, $actorStructureIds, $actorAccessId);
        foreach ($rules as $rule) {
            if ($rule->ruleType !== AccessRuleType::MODULE_ACTION) {
                continue;
            }
            $matches = match ($action) {
                'create'       => $rule->canCreate,
                'delete'       => $rule->canDelete,
                'view', 'read' => $rule->canRead,
                default        => $rule->canEdit,
            };
            if ($matches) {
                return !$rule->isDeny;
            }
        }

        return null;
    }

    /**
     * @param array<int, int> $actorStructureIds
     */
    public function canAccessNonCrudModule(
        ModuleAccessLevel $level,
        string $moduleName,
        int $actorUserId,
        array $actorStructureIds = [],
        ?int $actorAccessId = null,
    ): bool {
        if ($actorAccessId !== null && $actorAccessId <= 0) {
            return false;
        }
        $rules = $this->findMatchingRules($moduleName, $actorUserId, $actorStructureIds, $actorAccessId);
        if ($level->isPublic()) {
            return array_all(
                $rules,
                static fn(AccessRule $rule): bool => !($rule->isDeny && ($rule->canRead || !$rule->canCreate))
            );
        }

        $canRead = false;
        foreach ($rules as $rule) {
            if ($rule->isDeny && $rule->canRead) {
                $canRead = false;
                break;
            }
            if (!$rule->isDeny && $rule->canRead) {
                $canRead = true;
            }
        }

        return $canRead;
    }

    /**
     * @param array<int, int> $actorStructureIds
     * @return array<string, list<AccessRule>>
     */
    private function loadActorRulesByModule(int $actorUserId, array $actorStructureIds): array
    {
        $normalizedStructs = array_values(array_unique(array_map('intval', $actorStructureIds)));
        sort($normalizedStructs);
        $actorScopeKey = $actorUserId . ':' . implode(',', $normalizedStructs);

        if (isset($this->memoryActorRules[$actorScopeKey])) {
            return $this->memoryActorRules[$actorScopeKey];
        }
        if ($this->cache === null) {
            return $this->memoryActorRules[$actorScopeKey] = $this->batchLoader->findAllMatchingActorRules(
                $actorUserId,
                $normalizedStructs
            );
        }

        return $this->memoryActorRules[$actorScopeKey] = $this->loadOrPopulateCachedActorRules(
            $actorUserId,
            $normalizedStructs,
            $actorScopeKey
        );
    }

    /**
     * @param list<int> $normalizedStructs
     * @return array<string, list<AccessRule>>
     */
    private function loadOrPopulateCachedActorRules(
        int $actorUserId,
        array $normalizedStructs,
        string $actorScopeKey
    ): array {
        $psr = $this->cache->psr();
        $rawBundle = $psr->get($this->cacheKey);
        $actors = (is_array($rawBundle) && isset($rawBundle['__actors']) && is_array($rawBundle['__actors']))
            ? $rawBundle['__actors']
            : [];

        if (isset($actors[$actorScopeKey]) && is_array($actors[$actorScopeKey])) {
            return $this->deserializeModuleRules($actors[$actorScopeKey]);
        }

        $loaded = $this->batchLoader->findAllMatchingActorRules($actorUserId, $normalizedStructs);
        if (count($actors) >= self::MAX_PERSISTED_ACTOR_SCOPES) {
            array_shift($actors);
        }
        $actors[$actorScopeKey] = $this->serializeModuleRules($loaded);
        $psr->set($this->cacheKey, ['__actors' => $actors], self::CACHE_TTL_SECONDS);

        return $loaded;
    }

    /**
     * @param array<string, list<AccessRule>> $byModule
     * @return array<string, list<array<string, mixed>>>
     */
    private function serializeModuleRules(array $byModule): array
    {
        $serialized = [];
        foreach ($byModule as $mod => $rules) {
            $serialized[$mod] = array_map(static fn(AccessRule $r): array => $r->toArray(), $rules);
        }

        return $serialized;
    }

    /**
     * @param array<string, mixed> $rawByModule
     * @return array<string, list<AccessRule>>
     */
    private function deserializeModuleRules(array $rawByModule): array
    {
        $hydrated = [];
        foreach ($rawByModule as $mod => $rows) {
            if (!is_string($mod) || !is_array($rows)) {
                continue;
            }
            $list = [];
            foreach ($rows as $row) {
                if (is_array($row)) {
                    $list[] = AccessRuleEntityHydrator::hydrate($row);
                }
            }
            $hydrated[$mod] = $list;
        }

        return $hydrated;
    }
}
