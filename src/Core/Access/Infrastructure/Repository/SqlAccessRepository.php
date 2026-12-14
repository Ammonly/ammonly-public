<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Model\AccessRule;
use App\Core\Access\Domain\Model\AccessRuleType;
use App\Core\Access\Domain\Model\ModuleAccessLevel;
use App\Core\Access\Domain\Repository\AccessRepositoryInterface;
use App\Core\Access\Domain\Repository\ActorAccessRulesBatchLoaderInterface;
use App\Core\Access\Infrastructure\Compiler\AccessRuleCompiler;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;

/**
 * SQL Implementation of Access Control Repository.
 *
 * Manages database persistence for module levels, rules, and materialized fast-lookup cache.
 *
 * @package App\Core\Access\Infrastructure\Repository
 */
final readonly class SqlAccessRepository implements AccessRepositoryInterface, ActorAccessRulesBatchLoaderInterface
{
    private string $tablePrefix;
    private string $tableRules;
    private string $tableUserOwners;
    private const string SQL_SELECT = 'SELECT ';
    private const string SQL_FROM = ' FROM ';
    private const string RULE_COLUMNS = '`id`, `access_id`, `scope_type`, `target_structure_id`, `target_user_id`, '
        . '`module_name`, `rule_type`, `subject_type`, `subject_id`, '
        . '`target_type`, `target_id`, `can_create`, `can_read`, `can_edit`, `can_delete`, `is_deny`, '
        . '`description`, `created_at`, `updated_at`, `created_by`';

    private AccessRuleCompiler $compiler;
    private SqlModuleAccessLevelRepository $moduleLevelRepo;

    public function __construct(
        private PDO $pdo,
        ?AccessRuleCompiler $compiler = null,
        ?SqlModuleAccessLevelRepository $moduleLevelRepo = null,
        ?string $tablePrefix = null
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $tier = AppTier::tryFromPrefix($resolved);
        if ($tier === null || $tier->prefix() !== $resolved) {
            throw new InvalidArgumentException(sprintf('Invalid tier table prefix: "%s".', $resolved));
        }
        $this->tablePrefix = $tier->prefix();
        $this->tableRules = SqlIdentifierValidator::quote($this->tablePrefix . 'core_access_rules');
        $this->tableUserOwners = SqlIdentifierValidator::quote($this->tablePrefix . 'core_access_user_owners');
        $this->compiler = $compiler ?? new AccessRuleCompiler($this->pdo, $this->tablePrefix);
        $this->moduleLevelRepo = $moduleLevelRepo ?? new SqlModuleAccessLevelRepository($this->pdo, $this->tablePrefix);
    }

    public function getModuleLevel(string $moduleName, ?int $accessId = null): ModuleAccessLevel
    {
        return $this->moduleLevelRepo->getModuleLevel($moduleName, $accessId);
    }

    public function getAllModuleLevels(?int $accessId = null): array
    {
        return $this->moduleLevelRepo->getAllModuleLevels($accessId);
    }

    public function setModuleLevel(
        string $moduleName, ModuleAccessLevel $level, ?int $updatedBy = null, ?int $accessId = null
    ): void {
        $this->moduleLevelRepo->setModuleLevel($moduleName, $level, $updatedBy, $accessId);
        if ($level === ModuleAccessLevel::PRIVATE) {
            $this->recompileModule($moduleName);
        }
    }

    public function setModuleLevelsBatch(
        array $moduleNames, ModuleAccessLevel $level, ?int $updatedBy = null, ?int $accessId = null
    ): void {
        $this->moduleLevelRepo->setModuleLevelsBatch($moduleNames, $level, $updatedBy, $accessId);
        if ($level === ModuleAccessLevel::PRIVATE) {
            $this->recompileModulesBatch($moduleNames);
        }
    }

    public function findRulesByModule(string $moduleName): array
    {
        return $this->fetchHydratedRules(
            self::SQL_SELECT . self::RULE_COLUMNS . self::SQL_FROM . $this->tableRules
            . ' WHERE `module_name` = :mod ORDER BY `id` ASC',
            [':mod' => $moduleName]
        );
    }

    public function findRulesByAccessId(int $accessId, ?string $moduleName = null): array
    {
        $sql = self::SQL_SELECT . self::RULE_COLUMNS . self::SQL_FROM . $this->tableRules . ' WHERE `access_id` = :aid';
        $params = [':aid' => $accessId];
        if ($moduleName !== null && $moduleName !== '') {
            $sql .= ' AND `module_name` = :mod';
            $params[':mod'] = $moduleName;
        }

        return $this->fetchHydratedRules($sql . ' ORDER BY `id` ASC', $params);
    }

    /** @param array<string, mixed> $params @return list<AccessRule> */
    private function fetchHydratedRules(string $sql, array $params): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rules = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rules[] = AccessRuleEntityHydrator::hydrate($row);
        }

        return $rules;
    }

    public function countRulesByModule(): array
    {
        $stmt = $this->pdo->query(
            'SELECT `module_name`, COUNT(`id`) AS `cnt`' . self::SQL_FROM . $this->tableRules
            . ' GROUP BY `module_name`'
        );
        $counts = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $counts[(string) $row['module_name']] = (int) $row['cnt'];
        }

        return $counts;
    }

    public function findRuleById(int $id): ?AccessRule
    {
        $stmt = $this->pdo->prepare(
            self::SQL_SELECT . self::RULE_COLUMNS . self::SQL_FROM . $this->tableRules . ' WHERE `id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? AccessRuleEntityHydrator::hydrate($row) : null;
    }

    public function saveRule(AccessRule $rule): int
    {
        $p = [
            ':aid'   => $rule->accessId,
            ':st'    => $rule->scopeType->value,
            ':tsid'  => $rule->targetStructureId,
            ':tuid'  => $rule->targetUserId,
            ':mod'   => $rule->moduleName,
            ':rtype' => $rule->ruleType->value,
            ':stype' => $rule->subjectType->value,
            ':sid'   => $rule->subjectId,
            ':ttype' => $rule->targetType->value,
            ':tid'   => $rule->targetId,
            ':cc'    => (int) $rule->canCreate,
            ':cr'    => (int) $rule->canRead,
            ':ce'    => (int) $rule->canEdit,
            ':cd'    => (int) $rule->canDelete,
            ':deny'  => (int) $rule->isDeny,
            ':desc'  => $rule->description,
        ];

        if ($rule->id !== null && $rule->id > 0) {
            $p[':id'] = $rule->id;
            $stmt = $this->pdo->prepare(
                'UPDATE ' . $this->tableRules . ' SET `access_id` = :aid, `scope_type` = :st, '
                . '`target_structure_id` = :tsid, `target_user_id` = :tuid, `module_name` = :mod, '
                . '`rule_type` = :rtype, `subject_type` = :stype, `subject_id` = :sid, `target_type` = :ttype, '
                . '`target_id` = :tid, `can_create` = :cc, `can_read` = :cr, `can_edit` = :ce, '
                . '`can_delete` = :cd, `is_deny` = :deny, `description` = :desc, `updated_at` = CURRENT_TIMESTAMP '
                . 'WHERE `id` = :id'
            );
            $stmt->execute($p);
            $id = $rule->id;
        } else {
            $p[':by'] = $rule->createdBy;
            $stmt = $this->pdo->prepare(
                'INSERT INTO ' . $this->tableRules . ' (`access_id`, `scope_type`, `target_structure_id`, '
                . '`target_user_id`, `module_name`, `rule_type`, `subject_type`, `subject_id`, `target_type`, '
                . '`target_id`, `can_create`, `can_read`, `can_edit`, `can_delete`, `is_deny`, `description`, '
                . '`created_by`) VALUES (:aid, :st, :tsid, :tuid, :mod, :rtype, :stype, :sid, :ttype, :tid, '
                . ':cc, :cr, :ce, :cd, :deny, :desc, :by)'
            );
            $stmt->execute($p);
            $id = (int) $this->pdo->lastInsertId();
        }

        $this->recompileModule($rule->moduleName);

        return $id;
    }

    public function deleteRule(int $id): bool
    {
        $rule = $this->findRuleById($id);
        if ($rule === null) {
            return false;
        }

        $stmt = $this->pdo->prepare('DELETE' . self::SQL_FROM . $this->tableRules . ' WHERE `id` = :id');
        $stmt->execute([':id' => $id]);
        $this->recompileModule($rule->moduleName);

        return true;
    }

    public function findMatchingRules(
        string $moduleName, int $actorUserId, array $actorStructureIds = [], ?int $actorAccessId = null
    ): array {
        if ($actorUserId <= 0 || ($actorAccessId !== null && $actorAccessId <= 0)) {
            return [];
        }
        $params = [':mod' => $moduleName];
        $accessClause = $actorAccessId !== null ? ' AND `access_id` = :aid' : '';
        if ($actorAccessId !== null) {
            $params[':aid'] = $actorAccessId;
        }
        $subjectPredicate = $this->buildActorSubjectPredicate($actorUserId, $actorStructureIds, $params);

        return $this->fetchHydratedRules(
            self::SQL_SELECT . self::RULE_COLUMNS . self::SQL_FROM . $this->tableRules
            . ' WHERE `module_name` = :mod' . $accessClause . ' AND ' . $subjectPredicate
            . ' ORDER BY `is_deny` DESC, `id` ASC',
            $params
        );
    }

    public function findAllMatchingActorRules(int $actorUserId, array $actorStructureIds = []): array
    {
        if ($actorUserId <= 0) {
            return [];
        }
        $params = [];
        $subjectPredicate = $this->buildActorSubjectPredicate($actorUserId, $actorStructureIds, $params);
        $sql = self::SQL_SELECT . self::RULE_COLUMNS . self::SQL_FROM . $this->tableRules
            . ' WHERE ' . $subjectPredicate . ' ORDER BY `is_deny` DESC, `id` ASC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rule = AccessRuleEntityHydrator::hydrate($row);
            $grouped[$rule->moduleName][] = $rule;
        }

        return $grouped;
    }

    /**
     * @param array<int, int>      $actorStructureIds
     * @param array<string, mixed> $params
     */
    private function buildActorSubjectPredicate(int $actorUserId, array $actorStructureIds, array &$params): string
    {
        $params[':uid'] = $actorUserId;
        $structClause = '';
        if ($actorStructureIds !== []) {
            $placeholders = [];
            foreach (array_values($actorStructureIds) as $idx => $sId) {
                $p = ':sid_' . $idx;
                $placeholders[] = $p;
                $params[$p] = (int) $sId;
            }
            $structClause = ' OR (`subject_type` = \'structure\' AND `subject_id` IN ('
                . implode(', ', $placeholders) . '))';
        }

        return '(`subject_type` = \'all\' OR (`subject_type` = \'user\' AND `subject_id` = :uid)'
            . $structClause . ')';
    }

    public function canAccessNonCrudModule(
        string $moduleName, int $actorUserId, array $actorStructureIds = [], ?int $actorAccessId = null
    ): bool {
        if ($actorAccessId !== null && $actorAccessId <= 0) {
            return false;
        }
        $level = $this->moduleLevelRepo->getModuleLevel($moduleName, $actorAccessId);
        $rules = $this->findMatchingRules($moduleName, $actorUserId, $actorStructureIds, $actorAccessId);

        return $level->isPublic()
            ? $this->canAccessPublicNonCrudModule($rules)
            : $this->canAccessPrivateNonCrudModule($rules);
    }

    public function hasSharedOwnerAccess(
        string $moduleName, int $actorUserId, string $ownerType, int $ownerId, string $action = 'read'
    ): bool {
        $col = match ($action) {
            'edit', 'update' => 'can_edit',
            'delete'         => 'can_delete',
            default          => 'can_read',
        };

        // One probe: an explicit deny always wins over any grant for the same owner scope.
        $stmt = $this->pdo->prepare(
            self::SQL_SELECT . 'MAX(`is_deny`) AS `denied`, '
            . 'MAX(CASE WHEN `is_deny` = 0 AND `' . $col . '` = 1 THEN 1 ELSE 0 END) AS `granted`'
            . self::SQL_FROM . $this->tableUserOwners
            . ' WHERE `user_id` = :uid AND `module_name` = :mod '
            . 'AND (`owner_type` = \'all\' OR (`owner_type` = :ot AND `owner_id` = :oid))'
        );
        $stmt->execute([':uid' => $actorUserId, ':mod' => $moduleName, ':ot' => $ownerType, ':oid' => $ownerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) && (int) ($row['denied'] ?? 0) === 0 && (int) ($row['granted'] ?? 0) === 1;
    }

    private function canAccessPublicNonCrudModule(array $rules): bool
    {
        return array_all(
            $rules,
            static fn(AccessRule $rule): bool => !($rule->isDeny && ($rule->canRead || !$rule->canCreate))
        );
    }

    private function canAccessPrivateNonCrudModule(array $rules): bool
    {
        $canRead = false;
        foreach ($rules as $rule) {
            if ($rule->isDeny && $rule->canRead) {
                return false;
            }
            if (!$rule->isDeny && $rule->canRead) {
                $canRead = true;
            }
        }

        return $canRead;
    }

    public function recompileModule(string $moduleName): void
    {
        $this->compiler->recompileModule($moduleName, $this->findRulesByModule($moduleName));
    }

    public function recompileModulesBatch(array $moduleNames): void
    {
        $this->compiler->recompileModules($moduleNames);
    }

    public function recompileUser(int $userId): void
    {
        $this->compiler->recompileUser($userId, fn (string $m) => $this->findRulesByModule($m));
    }

    public function recompileAll(): void
    {
        $this->compiler->recompileAll(fn (string $m) => $this->findRulesByModule($m));
    }

    public function hasModuleActionPermission(
        string $moduleName,
        int    $actorUserId,
        array  $actorStructureIds,
        string $action,
        ?int   $actorAccessId = null
    ): ?bool {
        $rules = $this->findMatchingRules($moduleName, $actorUserId, $actorStructureIds, $actorAccessId);
        foreach ($rules as $rule) {
            if ($rule->ruleType !== AccessRuleType::MODULE_ACTION) {
                continue;
            }
            $matches = match ($action) {
                'create'         => $rule->canCreate,
                'delete'         => $rule->canDelete,
                'view', 'read'   => $rule->canRead,
                default          => $rule->canEdit,
            };
            if ($matches) {
                return !$rule->isDeny;
            }
        }

        return null;
    }
}
