<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Infrastructure\Compiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * Resolves user reporting hierarchies, structure memberships, and subordinates for access compilation
 * using compact integer maps and memoized BFS closures with deterministic memory release.
 */
class AccessScopeResolver
{
    /** @var array<int, int> User ID to assigned access_id. */
    private array $userAccessIds = [];

    /** @var array<int, list<int>> Parent ID to list of direct child user IDs. */
    private array $directChildren = [];

    /** @var array<int, array<int, true>> Structure ID to set of member user IDs. */
    private array $structureUserSets = [];

    /** @var array<int, array<int, true>> User ID to set of assigned structure IDs. */
    private array $userStructureSets = [];

    /** @var array<int, list<int>> Memoized transitive subordinate closures per manager ID. */
    private array $subordinateCache = [];

    public function __construct(
        private readonly PDO $pdo
    ) {
    }

    /**
     * Loads and indexes active users, direct reporting relations, and structure memberships.
     */
    public function loadHierarchy(string $tableUsers, ?string $tableUsersStructure = null): void
    {
        $this->clear();
        $this->loadUsersFromTable($tableUsers);
        $this->loadRelUsersStructure($tableUsersStructure);
    }

    /**
     * Deterministically frees all hierarchy arrays and memoization buffers from heap memory.
     */
    public function clear(): void
    {
        $this->userAccessIds = [];
        $this->directChildren = [];
        $this->structureUserSets = [];
        $this->userStructureSets = [];
        $this->subordinateCache = [];
    }

    private function loadUsersFromTable(string $tableUsers): void
    {
        $quotedTable = SqlIdentifierValidator::quote($tableUsers);
        $columns = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableUsers);
        $structureCol = $columns === [] || isset($columns['structure_id'])
            ? '`structure_id`'
            : 'NULL AS `structure_id`';
        $parentCol = $columns === [] || isset($columns['parent_id'])
            ? '`parent_id`'
            : 'NULL AS `parent_id`';
        try {
            $stmt = $this->pdo->query(
                "SELECT `id`, `access_id`, {$structureCol}, {$parentCol} "
                . "FROM {$quotedTable} WHERE `special_access` = 1"
            );
            if ($stmt === false) {
                $this->clear();

                return;
            }
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $this->indexUserRow($row);
            }
            $stmt->closeCursor();
        } catch (PDOException $e) {
            $this->clear();
            error_log($e->getMessage());
            throw $e;
        }
    }

    /** @param array<string, mixed> $row */
    private function indexUserRow(array $row): void
    {
        $uId = (int) $row['id'];
        $this->userAccessIds[$uId] = isset($row['access_id']) ? (int) $row['access_id'] : 1;

        if (!empty($row['parent_id'])) {
            $this->directChildren[(int) $row['parent_id']][] = $uId;
        }
        if (!empty($row['structure_id'])) {
            $sId = (int) $row['structure_id'];
            $this->structureUserSets[$sId][$uId] = true;
            $this->userStructureSets[$uId][$sId] = true;
        }
    }

    private function loadRelUsersStructure(?string $tableUsersStructure): void
    {
        $target = ($tableUsersStructure !== null && $tableUsersStructure !== '')
            ? $tableUsersStructure
            : (new TierPrefixResolver())->resolvePrefix() . 'rel_users_structure';

        try {
            $quotedTable = SqlIdentifierValidator::quote($target);
            $stmt = $this->pdo->query("SELECT `user_id`, `structure_id` FROM {$quotedTable}");
            if ($stmt === false) {
                return;
            }
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $uId = (int) $row['user_id'];
                $sId = (int) $row['structure_id'];
                $this->userStructureSets[$uId][$sId] = true;
                $this->structureUserSets[$sId][$uId] = true;
            }
            $stmt->closeCursor();
        } catch (PDOException $e) {
            error_log($e->getMessage());
        }
    }

    /** @return list<int> */
    public function getActiveUserIds(): array
    {
        return array_keys($this->userAccessIds);
    }

    public function hasActiveUser(int $userId): bool
    {
        return isset($this->userAccessIds[$userId]);
    }

    public function getUserAccessId(int $userId): int
    {
        return $this->userAccessIds[$userId] ?? 1;
    }

    /** @return list<int> */
    public function getUserStructureIds(int $userId): array
    {
        return isset($this->userStructureSets[$userId])
            ? array_keys($this->userStructureSets[$userId])
            : [];
    }

    /**
     * Resolves all direct and indirect subordinates using cursor-based BFS and per-run memoization.
     *
     * @return list<int>
     */
    public function getSubordinateUserIds(int $userId): array
    {
        if (isset($this->subordinateCache[$userId])) {
            return $this->subordinateCache[$userId];
        }

        $children = $this->directChildren[$userId] ?? [];
        if ($children === []) {
            $this->subordinateCache[$userId] = [];
            return [];
        }

        $result = [];
        $visited = [$userId => true];
        $queue = $children;
        $head = 0;

        while (isset($queue[$head])) {
            $current = $queue[$head++];
            if (isset($visited[$current])) {
                continue;
            }
            $visited[$current] = true;
            $result[] = $current;

            foreach ($this->directChildren[$current] ?? [] as $childId) {
                if (!isset($visited[$childId])) {
                    $queue[] = $childId;
                }
            }
        }

        unset($visited, $queue);
        $this->subordinateCache[$userId] = $result;

        return $result;
    }

    /** @return list<int> */
    public function getStructureMemberIds(int $structureId): array
    {
        return isset($this->structureUserSets[$structureId])
            ? array_keys($this->structureUserSets[$structureId])
            : [];
    }
}
