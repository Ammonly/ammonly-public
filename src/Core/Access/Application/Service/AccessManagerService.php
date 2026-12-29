<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Model\AccessRule;
use App\Core\Access\Domain\Model\AccessRuleType;
use App\Core\Access\Domain\Model\AccessScopeType;
use App\Core\Access\Domain\Model\AccessSubjectType;
use App\Core\Access\Domain\Model\ModuleAccessLevel;
use App\Core\Access\Domain\Repository\AccessRepositoryInterface;
use App\Core\Access\Infrastructure\Repository\SqlAccessDefinitionRepository;
use App\Core\Access\Infrastructure\Repository\SqlAccessMatrixQueryRepository;
use App\Core\Access\Infrastructure\Repository\SqlAccessRepository;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Profiles\Infrastructure\Repository\SqlProfilePermissionRepository;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Access Management Application Service.
 *
 * Coordinates module permission matrix, explicit rule lifecycles,
 * and fast-lookup cache across all Ammonly tiers (`panel`, `workspace`, `cms`).
 *
 * @package App\Core\Access\Application\Service
 */
final readonly class AccessManagerService implements AccessManagerServiceInterface
{
    private const string DEFAULT_ICON_CLASS = 'bi bi-box';

    private string $tablePrefix;
    private UserAccessMatrixCompiler $matrixCompiler;

    public function __construct(
        private AccessRepositoryInterface $accessRepo,
        private PDO $pdo,
        private ?AccessRepositoryInterface $userAccessRepo = null,
        private ?PDO $userPdo = null,
        ?UserAccessMatrixCompiler $matrixCompiler = null,
        ?PermissionGuard $permissionGuard = null,
        ?string $tablePrefix = null
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolved);
        if ($tier === null || $tier->prefix() !== $resolved) {
            throw new InvalidArgumentException(sprintf('Invalid tier table prefix: "%s".', $resolved));
        }
        $this->tablePrefix = $tier->prefix();
        $effectiveGuard = $permissionGuard ?? new PermissionGuard(
            accessRepo: $this->accessRepo,
            profileRepo: new SqlProfilePermissionRepository($this->pdo, tablePrefix: $this->tablePrefix),
        );
        $this->matrixCompiler = $matrixCompiler ?? new UserAccessMatrixCompiler(
            $this->pdo,
            $this->accessRepo,
            $this->tablePrefix,
            $effectiveGuard
        );
    }

    private function resolveTier(?string $scope = null): ?AppTier
    {
        if ($scope === null || trim($scope) === '') {
            return null;
        }
        $clean = strtolower(trim($scope));

        return ctype_digit($clean)
            ? AppTier::tryFromTierId((int) $clean)
            : AppTier::tryFromProfile($clean);
    }

    private function resolvePrefix(?string $scope = null): string
    {
        return $this->resolveTier($scope)?->prefix() ?? $this->tablePrefix;
    }

    private function resolvePdo(?string $scope = null): PDO
    {
        if ($this->resolveTier($scope)?->hasCapability('workspace') === true && $this->userPdo !== null) {
            return $this->userPdo;
        }

        return $this->pdo;
    }

    private function resolveRepo(?string $scope = null): AccessRepositoryInterface
    {
        $tier = $this->resolveTier($scope);
        if ($tier === null || $tier->prefix() === $this->tablePrefix) {
            return $this->accessRepo;
        }
        if ($tier->hasCapability('workspace') && $this->userAccessRepo !== null) {
            return $this->userAccessRepo;
        }

        return new SqlAccessRepository($this->resolvePdo($scope), tablePrefix: $tier->prefix());
    }

    public function getModuleMatrix(?string $scope = null): array
    {
        $repo = $this->resolveRepo($scope);
        $pdo = $this->resolvePdo($scope);

        $levels = $repo->getAllModuleLevels();
        $rows = SqlAccessMatrixQueryRepository::fetchModulesForMatrix($pdo, $scope);
        $rulesCounts = $repo->countRulesByModule();
        $matrix = [];

        foreach ($rows as $row) {
            $name = (string) $row['name'];
            $tierId = (int) ($row['tier_id'] ?? 1);
            if (!$this->matchesScope($scope, $tierId)) {
                continue;
            }
            $type = (string) $row['type'];
            $level = $levels[$name] ?? ModuleAccessLevel::PRIVATE;

            $matrix[] = [
                'id'           => (int) $row['id'],
                'name'         => $name,
                'label'        => (string) $row['label'],
                'type'         => $type,
                'tier_id'      => $tierId,
                'is_crud'      => $type === 'crud',
                'icon_class'   => (string) ($row['icon_class'] ?? self::DEFAULT_ICON_CLASS),
                'access_level' => $level->value,
                'level_label'  => $level->label(),
                'rules_count'  => $rulesCounts[$name] ?? 0,
            ];
        }

        return $matrix;
    }

    private function matchesScope(?string $scope, int $tierId = 1): bool
    {
        if ($scope === null || trim($scope) === '' || strtolower(trim($scope)) === 'all') {
            return true;
        }
        $clean = strtolower(trim($scope));
        if ($clean === 'panel') {
            return true;
        }
        $resolved = $this->resolveTier($clean);

        return $resolved === null || $tierId === $resolved->tierId();
    }

    public function updateModuleLevel(
        string $moduleName,
        string $levelValue,
        ?int $userId = null,
        ?string $scope = null
    ): ModuleAccessLevel {
        $level = ModuleAccessLevel::tryFrom($levelValue) ?? ModuleAccessLevel::PRIVATE;
        $this->resolveRepo($scope)->setModuleLevel($moduleName, $level, $userId);

        return $level;
    }

    public function bulkUpdateModuleLevels(
        string $levelValue,
        array $moduleNames = [],
        ?int $userId = null,
        ?string $scope = null
    ): int {
        $level = ModuleAccessLevel::tryFrom($levelValue) ?? ModuleAccessLevel::PRIVATE;
        if ($moduleNames === []) {
            $matrix = $this->getModuleMatrix($scope);
            $moduleNames = array_map(static fn(array $m): string => (string) $m['name'], $matrix);
        }

        $cleanModules = array_values(array_unique(array_filter(
            $moduleNames,
            static fn(string $m): bool => $m !== ''
        )));
        if ($cleanModules === []) {
            return 0;
        }

        $pdo = $this->resolvePdo($scope);
        $repo = $this->resolveRepo($scope);
        $this->runInTransaction($pdo, static fn() => $repo->setModuleLevelsBatch($cleanModules, $level, $userId));

        return count($cleanModules);
    }

    public function setAccessModuleLevelsBatch(
        int $accessId,
        array $moduleNames,
        string $level,
        ?int $actorId = null,
        ?string $scope = null
    ): void {
        $cleanModules = array_values(array_unique(array_filter(
            $moduleNames,
            static fn(string $m): bool => $m !== ''
        )));
        if ($cleanModules === []) {
            return;
        }

        $parsedLevel = ModuleAccessLevel::tryFrom($level) ?? ModuleAccessLevel::PRIVATE;
        $pdo = $this->resolvePdo($scope);
        $repo = $this->resolveRepo($scope);
        $defRepo = new SqlAccessDefinitionRepository($pdo, $this->resolvePrefix($scope));

        $this->runInTransaction($pdo, static function () use (
            $defRepo,
            $repo,
            $accessId,
            $cleanModules,
            $parsedLevel,
            $actorId
        ): void {
            $defRepo->setAccessModuleLevelsBatch($accessId, $cleanModules, $parsedLevel, $actorId);
            $repo->recompileModulesBatch($cleanModules);
        });
    }

    private function runInTransaction(PDO $pdo, callable $operation): void
    {
        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }

        try {
            $operation();
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->commit();
            }
        } catch (Exception $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function getModuleRules(string $moduleName, ?string $scope = null): array
    {
        $rules = $this->resolveRepo($scope)->findRulesByModule($moduleName);
        $result = [];
        foreach ($rules as $r) {
            $result[] = $r->toArray();
        }

        return $result;
    }

    public function createRule(array $payload, ?int $userId = null, ?string $scope = null): AccessRule
    {
        $moduleName = (string) ($payload['module_name'] ?? '');
        $ruleType = AccessRuleType::tryFrom((string) ($payload['rule_type'] ?? ''))
            ?? AccessRuleType::RECORD_SHARING;
        $subjectType = AccessSubjectType::tryFrom((string) ($payload['subject_type'] ?? ''))
            ?? AccessSubjectType::USER;
        $targetType = AccessSubjectType::tryFrom((string) ($payload['target_type'] ?? ''))
            ?? AccessSubjectType::USER;

        $pdo = $this->resolvePdo($scope);
        $isWritable = SqlAccessMatrixQueryRepository::isModuleWritable($pdo, $moduleName, $scope);

        $rule = new AccessRule(
            id:                null,
            moduleName:        $moduleName,
            ruleType:          $ruleType,
            subjectType:       $subjectType,
            subjectId:         (int) ($payload['subject_id'] ?? 0),
            targetType:        $targetType,
            targetId:          (int) ($payload['target_id'] ?? 0),
            canCreate:         $isWritable && (bool) ($payload['can_create'] ?? false),
            canRead:           (bool) ($payload['can_read'] ?? true),
            canEdit:           $isWritable && (bool) ($payload['can_edit'] ?? false),
            canDelete:         $isWritable && (bool) ($payload['can_delete'] ?? false),
            isDeny:            (bool) ($payload['is_deny'] ?? false),
            description:       isset($payload['description']) ? (string) $payload['description'] : null,
            createdAt:         null,
            updatedAt:         null,
            createdBy:         $userId,
            accessId:          !empty($payload['access_id']) ? (int) $payload['access_id'] : 1,
            scopeType:         AccessScopeType::tryFrom((string) ($payload['scope_type'] ?? ''))
                                   ?? AccessScopeType::MY_STRUCTURE,
            targetStructureId: !empty($payload['target_structure_id']) ? (int) $payload['target_structure_id'] : null,
            targetUserId:      !empty($payload['target_user_id']) ? (int) $payload['target_user_id'] : null,
        );

        $repo = $this->resolveRepo($scope);
        $newId = $repo->saveRule($rule);

        return $repo->findRuleById($newId) ?? $rule;
    }

    public function deleteRule(int $ruleId, ?string $scope = null): bool
    {
        return $this->resolveRepo($scope)->deleteRule($ruleId);
    }

    public function recompileAll(?string $scope = null): void
    {
        $this->resolveRepo($scope)->recompileAll();
    }

    public function getUserAccessMatrix(int $userId, ?string $scope = null): array
    {
        $tier = $this->resolveTier($scope);
        if ($tier === null || $tier->prefix() === $this->tablePrefix) {
            return $this->matrixCompiler->getUserAccessMatrix($userId);
        }
        $scopedPdo = $this->resolvePdo($scope);
        $scopedRepo = $this->resolveRepo($scope);
        $scopedCompiler = new UserAccessMatrixCompiler(
            $scopedPdo,
            $scopedRepo,
            $tier->prefix(),
            new PermissionGuard(
                accessRepo: $scopedRepo,
                profileRepo: new SqlProfilePermissionRepository($scopedPdo, tablePrefix: $tier->prefix()),
            )
        );

        return $scopedCompiler->getUserAccessMatrix($userId);
    }
}
