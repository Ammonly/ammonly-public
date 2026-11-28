<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Model\AccessEntity;
use App\Core\Access\Domain\Model\AccessRule;
use App\Core\Access\Domain\Model\AccessRuleType;
use App\Core\Access\Domain\Model\AccessScopeType;
use App\Core\Access\Domain\Model\AccessSubjectType;
use App\Core\Access\Domain\Model\ModuleAccessLevel;
use App\Core\Access\Domain\Repository\AccessDefinitionRepositoryInterface;
use App\Core\Access\Domain\Repository\AccessRepositoryInterface;
use App\Core\Access\Infrastructure\Cache\CachedAccessRepository;
use App\Core\Access\Infrastructure\Repository\SqlAccessDefinitionRepository;
use App\Core\Access\Infrastructure\Repository\SqlAccessRepository;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Closure;
use Exception;
use PDO;
use Yiisoft\Cache\CacheInterface;

/**
 * Access Definition Application Service.
 *
 * Implements operations for managing named access definitions, module access levels, and scoping rules.
 *
 * @package App\Core\Access\Application\Service
 */
final readonly class AccessDefinitionService implements AccessDefinitionServiceInterface
{
    private AccessDefinitionRepositoryInterface $definitionRepo;
    private AccessRepositoryInterface $accessRepo;
    private bool $hasCustomRepos;

    public function __construct(
        private PDO $pdo,
        ?AccessDefinitionRepositoryInterface $definitionRepo = null,
        ?AccessRepositoryInterface $accessRepo = null,
        ?bool $hasCustomRepos = null,
        private ?Closure $cacheInvalidator = null,
        private ?CacheInterface $cache = null,
        ?string $tablePrefix = null,
        private ?string $runtimeCacheBaseDir = null,
    ) {
        $this->hasCustomRepos = $hasCustomRepos ?? ($definitionRepo !== null || $accessRepo !== null);
        $prefix = $tablePrefix ?? (new SystemLevelResolver())->resolvePrefix('');
        $this->definitionRepo = $definitionRepo ?? new SqlAccessDefinitionRepository($this->pdo, $prefix);
        $this->accessRepo = $accessRepo ?? new CachedAccessRepository(
            new SqlAccessRepository($this->pdo, tablePrefix: $prefix),
            $this->cache,
            $prefix,
            $this->runtimeCacheBaseDir
        );
    }

    /**
     * Returns a tier-scoped instance of the service when backed by default SQL repositories.
     * Preserves `$this->hasCustomRepos = false` so chained `forTier('crm')->forTier('helpdesk')` works cleanly.
     */
    public function forTier(?string $tier): self
    {
        if ($this->hasCustomRepos || $tier === null || trim($tier) === '') {
            return $this;
        }
        $prefix = AppTier::tryFromProfile($tier)?->prefix()
            ?? (new SystemLevelResolver())->resolvePrefix($tier);

        return new self(
            pdo:                 $this->pdo,
            definitionRepo:      new SqlAccessDefinitionRepository($this->pdo, $prefix),
            accessRepo:          new CachedAccessRepository(
                new SqlAccessRepository($this->pdo, tablePrefix: $prefix),
                $this->cache,
                $prefix,
                $this->runtimeCacheBaseDir
            ),
            hasCustomRepos:      false,
            cacheInvalidator:    $this->cacheInvalidator,
            cache:               $this->cache,
            tablePrefix:         $prefix,
            runtimeCacheBaseDir: $this->runtimeCacheBaseDir,
        );
    }

    public function getAllDefinitions(): array
    {
        return $this->definitionRepo->findAll();
    }

    public function getDefinitionById(int $id): ?AccessEntity
    {
        return $this->definitionRepo->findById($id);
    }

    public function createDefinition(array $data, int $userId): AccessEntity
    {
        $created = $this->definitionRepo->create($data, $userId);
        $this->notifyCacheInvalidation();

        return $created;
    }

    public function updateDefinition(int $id, array $data): AccessEntity
    {
        $updated = $this->definitionRepo->update($id, $data);
        $this->notifyCacheInvalidation();

        return $updated;
    }

    public function deleteDefinition(int $id): bool
    {
        $moduleNames = array_keys($this->definitionRepo->getAccessModules($id));
        $rules = $this->accessRepo->findRulesByAccessId($id);
        foreach ($rules as $rule) {
            $moduleNames[] = $rule->moduleName;
        }
        $affectedModules = array_values(array_unique(array_filter(
            $moduleNames,
            static fn(string $m): bool => $m !== ''
        )));

        $deleted = $this->definitionRepo->delete($id);
        if ($deleted) {
            $this->cleanupDeletedDefinitionState($rules, $affectedModules);
        }

        return $deleted;
    }

    public function getAccessModules(int $accessId): array
    {
        return $this->definitionRepo->getAccessModules($accessId);
    }

    public function setAccessModuleLevel(
        int $accessId,
        string $moduleName,
        string $levelValue,
        ?int $userId = null
    ): void {
        $level = ModuleAccessLevel::tryFrom($levelValue) ?? ModuleAccessLevel::PRIVATE;
        $this->definitionRepo->setAccessModuleLevel($accessId, $moduleName, $level, $userId);
        $this->accessRepo->recompileModule($moduleName);
        $this->notifyCacheInvalidation();
    }

    public function setAccessModuleLevelsBatch(
        int $accessId,
        array $moduleNames,
        string $level,
        ?int $actorId = null
    ): void {
        $cleanModules = array_values(array_unique(array_filter(
            $moduleNames,
            static fn(string $m): bool => $m !== ''
        )));
        if ($cleanModules === []) {
            return;
        }

        $parsedLevel = ModuleAccessLevel::tryFrom($level) ?? ModuleAccessLevel::PRIVATE;
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $this->definitionRepo->setAccessModuleLevelsBatch($accessId, $cleanModules, $parsedLevel, $actorId);
            $this->accessRepo->recompileModulesBatch($cleanModules);
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
            $this->notifyCacheInvalidation();
        } catch (Exception $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function getAccessRules(int $accessId, ?string $moduleName = null): array
    {
        return $this->accessRepo->findRulesByAccessId($accessId, $moduleName);
    }

    public function getAccessRuleById(int $ruleId): ?AccessRule
    {
        return $this->accessRepo->findRuleById($ruleId);
    }

    public function createAccessRule(array $payload, int $userId): AccessRule
    {
        $accessId = isset($payload['access_id']) ? (int) $payload['access_id'] : 1;
        $moduleName = (string) ($payload['module_name'] ?? '');
        $scopeType = AccessScopeType::tryFrom((string) ($payload['scope_type'] ?? ''))
            ?? AccessScopeType::MY_STRUCTURE;
        $ruleType = AccessRuleType::tryFrom((string) ($payload['rule_type'] ?? ''))
            ?? AccessRuleType::RECORD_SHARING;

        $targetStructureId = !empty($payload['target_structure_id']) ? (int) $payload['target_structure_id'] : null;
        $targetUserId = !empty($payload['target_user_id']) ? (int) $payload['target_user_id'] : null;
        $subjectType = AccessSubjectType::tryFrom((string) ($payload['subject_type'] ?? ''))
            ?? AccessSubjectType::USER;
        $subjectId = isset($payload['subject_id']) ? (int) $payload['subject_id'] : $userId;
        $targetType = AccessSubjectType::tryFrom((string) ($payload['target_type'] ?? ''))
            ?? match ($scopeType) {
                AccessScopeType::STRUCTURE => AccessSubjectType::STRUCTURE,
                AccessScopeType::ALL       => AccessSubjectType::ALL,
                default                    => AccessSubjectType::USER,
            };
        $targetId = !empty($payload['target_id'])
            ? (int) $payload['target_id']
            : ($targetStructureId ?? ($targetUserId ?? 0));

        $rule = new AccessRule(
            id:                null,
            moduleName:        $moduleName,
            ruleType:          $ruleType,
            subjectType:       $subjectType,
            subjectId:         $subjectId,
            targetType:        $targetType,
            targetId:          $targetId,
            canCreate:         (bool) ($payload['can_create'] ?? false),
            canRead:           (bool) ($payload['can_read'] ?? true),
            canEdit:           (bool) ($payload['can_edit'] ?? false),
            canDelete:         (bool) ($payload['can_delete'] ?? false),
            isDeny:            (bool) ($payload['is_deny'] ?? false),
            description:       isset($payload['description']) ? (string) $payload['description'] : null,
            createdAt:         null,
            updatedAt:         null,
            createdBy:         $userId,
            accessId:          $accessId,
            scopeType:         $scopeType,
            targetStructureId: $targetStructureId,
            targetUserId:      $targetUserId,
        );

        $newId = $this->accessRepo->saveRule($rule);
        $this->notifyCacheInvalidation();

        return $this->accessRepo->findRuleById($newId) ?? $rule;
    }

    public function deleteAccessRule(int $ruleId, ?int $expectedAccessId = null): bool
    {
        if ($expectedAccessId !== null) {
            $rule = $this->accessRepo->findRuleById($ruleId);
            if ($rule === null || $rule->accessId !== $expectedAccessId) {
                return false;
            }
        }
        $deleted = $this->accessRepo->deleteRule($ruleId);
        if ($deleted) {
            $this->notifyCacheInvalidation();
        }

        return $deleted;
    }

    /**
     * @param list<AccessRule> $rules
     * @param list<string>     $affectedModules
     */
    private function cleanupDeletedDefinitionState(array $rules, array $affectedModules): void
    {
        if (!$this->definitionRepo instanceof SqlAccessDefinitionRepository) {
            foreach ($rules as $rule) {
                if ($rule->id !== null && $rule->id > 0) {
                    $this->accessRepo->deleteRule($rule->id);
                }
            }
        }
        if ($affectedModules !== []) {
            $this->accessRepo->recompileModulesBatch($affectedModules);
        }
        $this->notifyCacheInvalidation();
    }

    private function notifyCacheInvalidation(): void
    {
        if ($this->accessRepo instanceof CachedAccessRepository) {
            $this->accessRepo->invalidateCache();
        }
        if ($this->cacheInvalidator !== null) {
            ($this->cacheInvalidator)();
        }
    }
}
