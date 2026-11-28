<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Structure\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Structure\Domain\Exception\StructureReassignRequiredException;
use App\Modules\Structure\Domain\Repository\StructureMembershipRepositoryInterface;
use App\Modules\Structure\Domain\Repository\StructureRepositoryInterface;
use InvalidArgumentException;
use PDO;

/**
 * Structure Reassignment Application Service.
 *
 * Implements Rule 2 Reassign Flow: prevents deletion of structure nodes or users with
 * active dependencies and handles atomic reassignment of records, memberships, and subtrees.
 *
 * @package App\Modules\Structure\Application\Service
 */
final readonly class StructureReassignmentService implements StructureReassignmentServiceInterface
{
    /**
     * StructureReassignmentService constructor.
     *
     * @param PDO $pdo Database connection.
     * @param StructureRepositoryInterface $structureRepo Structure repository.
     * @param StructureMembershipRepositoryInterface $membershipRepo Membership repository.
     * @param string $tablePrefix Database table prefix.
     */
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        private StructureRepositoryInterface $structureRepo,
        private StructureMembershipRepositoryInterface $membershipRepo,
        ?string $tablePrefix = null
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (AppTier::tryFromPrefix($resolved) === null) {
            throw new InvalidArgumentException("Invalid tier prefix: {$resolved}");
        }
        $this->tablePrefix = $resolved;
    }

    public function forPrefix(string $prefix): self
    {
        $repo = method_exists($this->structureRepo, 'forPrefix')
            ? $this->structureRepo->forPrefix($prefix)
            : $this->structureRepo;
        $mem = method_exists($this->membershipRepo, 'forPrefix')
            ? $this->membershipRepo->forPrefix($prefix)
            : $this->membershipRepo;
        return new self($this->pdo, $repo, $mem, $prefix);
    }

    public function forTier(AppTier $tier): self
    {
        return $this->forPrefix($tier->prefix());
    }


    /**
     * Checks whether a structure node can be safely deleted without reassignment.
     *
     * @param int $structureId Structure node ID.
     * @return array{can_delete: bool, record_count: int, user_count: int, child_count: int}
     */
    public function canDeleteStructure(int $structureId): array
    {
        $records = $this->structureRepo->countAssignedRecords($structureId);
        $users = $this->membershipRepo->countUsersInStructure($structureId);
        $children = $this->structureRepo->countChildNodes($structureId);

        return [
            'can_delete'   => ($records === 0 && $users === 0 && $children === 0),
            'record_count' => $records,
            'user_count'   => $users,
            'child_count'  => $children,
        ];
    }

    /**
     * Reassigns all dependencies of a structure node to target node and deletes the source.
     *
     * @param int $sourceStructureId Source structure node ID to delete.
     * @param int $targetStructureId Target structure node ID to receive dependencies.
     * @return void
     * @throws InvalidArgumentException When source and target IDs match or target does not exist.
     * @throws StructureReassignRequiredException When target has no users.
     */
    public function reassignAndRemoveStructure(int $sourceStructureId, int $targetStructureId): void
    {
        if ($sourceStructureId <= 0 || $targetStructureId <= 0 || $sourceStructureId === $targetStructureId) {
            throw new InvalidArgumentException('Invalid source or target structure node ID for reassignment.');
        }

        $targetNode = $this->structureRepo->findById($targetStructureId);
        if ($targetNode === null) {
            throw new InvalidArgumentException(sprintf('Target structure ID %d does not exist.', $targetStructureId));
        }
        $this->assertNotDescendantTarget($sourceStructureId, $targetNode);

        $ownsTransaction = false;
        if (!$this->pdo->inTransaction()) {
            $this->pdo->beginTransaction();
            $ownsTransaction = true;
        }
        try {
            // 1. Move child structure nodes to target parent
            $structTable = $this->tablePrefix . 'mod_structure_records';
            $stmtChildren = $this->pdo->prepare(
                "UPDATE `{$structTable}` SET parent_id = :target WHERE parent_id = :source"
            );
            $stmtChildren->execute([
                ':target' => $targetStructureId,
                ':source' => $sourceStructureId,
            ]);

            // 2. Reassign user memberships
            $userIds = $this->membershipRepo->getStructureUserIds($sourceStructureId);
            foreach ($userIds as $uid) {
                $this->membershipRepo->assignUser($uid, $targetStructureId);
            }
            $this->membershipRepo->syncStructureUsers($sourceStructureId, []);

            // 3. Reassign co-ownership table
            $coOwnersTable = $this->tablePrefix . 'core_record_co_owners';
            $ignoreClause = $this->getUpdateIgnoreClause();
            $stmtCo = $this->pdo->prepare(
                "{$ignoreClause} `{$coOwnersTable}` SET structure_id = :target "
                . "WHERE owner_type = 'structure' AND structure_id = :source"
            );
            $stmtCo->execute([
                ':target' => $targetStructureId,
                ':source' => $sourceStructureId,
            ]);
            $stmtCleanCo = $this->pdo->prepare(
                "DELETE FROM `{$coOwnersTable}` WHERE owner_type = 'structure' AND structure_id = :source"
            );
            $stmtCleanCo->execute([':source' => $sourceStructureId]);

            // 4. Reassign module records ownership
            $this->reassignModuleRecordsOwner($sourceStructureId, $targetStructureId);

            // 5. Delete source node
            $this->structureRepo->delete($sourceStructureId);

            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
        } catch (\Exception $e) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Checks whether a user can be safely deleted without reassignment.
     *
     * @param int $userId Target user ID.
     * @return array{can_delete: bool, record_count: int}
     */
    public function canDeleteUser(int $userId): array
    {
        $records = $this->countUserOwnedRecords($userId);

        return [
            'can_delete'   => ($records === 0),
            'record_count' => $records,
        ];
    }

    /**
     * Reassigns all records owned by user to target user and removes user assignments.
     *
     * @param int $sourceUserId Source user ID.
     * @param int $targetUserId Target user ID to receive records.
     * @param (callable(int): void)|null $onUserDeleted Optional callback executed after user reassignment.
     * @return void
     */
    public function reassignAndRemoveUser(
        int $sourceUserId,
        int $targetUserId,
        ?callable $onUserDeleted = null
    ): void {
        if ($sourceUserId <= 0 || $targetUserId <= 0 || $sourceUserId === $targetUserId) {
            throw new InvalidArgumentException('Invalid source or target user ID for reassignment.');
        }

        $usersTableRaw = $this->tablePrefix . 'mod_users_records';
        $usersTableQuoted = SqlIdentifierValidator::quote($usersTableRaw);
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $usersTableRaw, 'special_access')) {
            $checkTarget = $this->pdo->prepare(
                "SELECT 1 FROM {$usersTableQuoted} WHERE `id` = :tid AND `special_access` = 1 LIMIT 1"
            );
            $checkTarget->execute([':tid' => $targetUserId]);
            if ($checkTarget->fetchColumn() === false) {
                throw new InvalidArgumentException('Target user for reassignment does not exist or is unavailable.');
            }
        }

        $ownsTransaction = false;
        if (!$this->pdo->inTransaction()) {
            $this->pdo->beginTransaction();
            $ownsTransaction = true;
        }
        try {
            // 1. Reassign module records owned by user
            $this->reassignUserRecordsOwner($sourceUserId, $targetUserId);

            // 2. Reassign co-owners
            $coOwnersTable = $this->tablePrefix . 'core_record_co_owners';
            $ignoreClause = $this->getUpdateIgnoreClause();
            $stmtCo = $this->pdo->prepare(
                "{$ignoreClause} `{$coOwnersTable}` SET user_id = :target "
                . "WHERE (owner_type = 'user' OR owner_type IS NULL) AND user_id = :source"
            );
            $stmtCo->execute([
                ':target' => $targetUserId,
                ':source' => $sourceUserId,
            ]);
            $stmtCleanCo = $this->pdo->prepare(
                "DELETE FROM `{$coOwnersTable}` WHERE (owner_type = 'user' OR owner_type IS NULL) "
                . "AND user_id = :source"
            );
            $stmtCleanCo->execute([':source' => $sourceUserId]);

            // 3. Remove structure memberships
            $this->membershipRepo->syncUserStructures($sourceUserId, []);

            // 4. Mark user deleted in users records table
            $usersTable = $this->tablePrefix . 'mod_users_records';
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $usersTable, 'special_access')) {
                $stmtUser = $this->pdo->prepare(
                    "UPDATE `{$usersTable}` SET special_access = 3, status = 'inactive' WHERE id = :source"
                );
                $stmtUser->execute([':source' => $sourceUserId]);
            }

            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            if ($onUserDeleted !== null) {
                $onUserDeleted($sourceUserId);
            }
        } catch (\Exception $e) {
            if ($ownsTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Reassigns module records owned by structure.
     *
     * @param int $sourceId Source structure ID.
     * @param int $targetId Target structure ID.
     * @return void
     */
    private function reassignModuleRecordsOwner(int $sourceId, int $targetId): void
    {
        $modules = $this->fetchActiveModuleTables();
        foreach ($modules as $mod) {
            $tableName = (string)$mod['table_name'];
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'owner_type')) {
                $safeTable = SqlIdentifierValidator::quote($tableName);
                $q = $this->pdo->prepare(
                    "UPDATE {$safeTable} SET owner = :target WHERE owner_type = 'structure' AND owner = :source"
                );
                $q->execute([':target' => $targetId, ':source' => $sourceId]);
            }
        }
    }

    /**
     * Counts all records owned by user across active modules.
     *
     * @param int $userId User ID.
     * @return int
     */
    private function countUserOwnedRecords(int $userId): int
    {
        $count = 0;
        $modules = $this->fetchActiveModuleTables();
        foreach ($modules as $mod) {
            $tableName = (string)$mod['table_name'];
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'owner')) {
                $hasOwnerType = SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'owner_type');
                $ownerTypeClause = $hasOwnerType
                    ? " AND (owner_type = 'user' OR owner_type IS NULL)"
                    : "";

                $safeTable = SqlIdentifierValidator::quote($tableName);
                $q = $this->pdo->prepare(
                    "SELECT COUNT(*) FROM {$safeTable} WHERE owner = :uid" . $ownerTypeClause
                );
                $q->execute([':uid' => $userId]);
                $count += (int)$q->fetchColumn();
            }
        }

        return $count;
    }

    /**
     * Reassigns module records owned by user to new user.
     *
     * @param int $sourceUserId Source user ID.
     * @param int $targetUserId Target user ID.
     * @return void
     */
    private function reassignUserRecordsOwner(int $sourceUserId, int $targetUserId): void
    {
        $modules = $this->fetchActiveModuleTables();
        foreach ($modules as $mod) {
            $tableName = (string)$mod['table_name'];
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'owner')) {
                $hasOwnerType = SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'owner_type');
                $ownerTypeClause = $hasOwnerType
                    ? " AND (owner_type = 'user' OR owner_type IS NULL)"
                    : "";

                $safeTable = SqlIdentifierValidator::quote($tableName);
                $q = $this->pdo->prepare(
                    "UPDATE {$safeTable} SET owner = :target WHERE owner = :source" . $ownerTypeClause
                );
                $q->execute([':target' => $targetUserId, ':source' => $sourceUserId]);
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchActiveModuleTables(): array
    {
        $table = $this->tablePrefix . 'core_module_records';
        $stmt = $this->pdo->query(
            "SELECT table_name FROM `{$table}` WHERE is_active = 1 AND table_name IS NOT NULL"
        );
        if ($stmt === false) {
            return [];
        }

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function assertNotDescendantTarget(
        int $sourceStructureId,
        \App\Modules\Structure\Domain\Model\StructureNode $targetNode
    ): void {
        $visited = [$sourceStructureId => true];
        $cursor = $targetNode;
        while ($cursor->getParentId() !== null) {
            $parentId = $cursor->getParentId();
            if ($parentId === $sourceStructureId) {
                throw new InvalidArgumentException('Cannot reassign a structure node into its own descendant.');
            }
            if (isset($visited[$parentId])) {
                break;
            }
            $visited[$parentId] = true;
            $parent = $this->structureRepo->findById($parentId);
            if ($parent === null) {
                break;
            }
            $cursor = $parent;
        }
    }

    /**
     * Returns dialect-compatible UPDATE IGNORE clause.
     *
     * @return string
     */
    private function getUpdateIgnoreClause(): string
    {
        $driver = (string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        return str_contains(strtolower($driver), 'sqlite') ? 'UPDATE OR IGNORE' : 'UPDATE IGNORE';
    }
}

