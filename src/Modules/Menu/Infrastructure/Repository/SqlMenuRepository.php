<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Menu\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Menu\Domain\Model\MenuItem;
use App\Modules\Menu\Domain\Repository\MenuRepositoryInterface;
use DateTimeImmutable;
use PDO;
use Exception;

/**
 * SQL Menu Repository Implementation.
 */
final class SqlMenuRepository implements MenuRepositoryInterface, ResettableCacheInterface
{
    private const int MAX_TREE_CACHE = 16;

    /** @var array<string, array<int, MenuItem>> PDO-scoped cache of assembled active menu trees. */
    private static array $staticTreeCache = [];

    /** @var array<string, bool> PDO-scoped cache of verified tables. */
    private static array $tableExistsCache = [];

    /** @var array<string, bool> PDO-scoped cache of verified columns. */
    private static array $columnExistsCache = [];

    private readonly string $tablePrefix;
    private readonly string $appProfile;

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null,
        ?string $appProfile = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->appProfile = $appProfile ?? (new TierPrefixResolver())->resolveTier()->value;
    }

    public static function resetCache(): void
    {
        self::$staticTreeCache = [];
        self::$tableExistsCache = [];
        self::$columnExistsCache = [];
    }

    public static function resetMemoryState(): void
    {
        self::resetCache();
    }

    /** {@inheritdoc} */
    public function getActiveMenuTree(?string $profile = null): array
    {
        $targetProfile = $profile ?? $this->appProfile;
        $cacheKey = spl_object_id($this->pdo) . ':' . $this->tablePrefix . ':' . $targetProfile;
        $cached = BoundedLruMap::get(self::$staticTreeCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $rows = $this->fetchRawRows($targetProfile);
        if ($rows === []) {
            BoundedLruMap::put(self::$staticTreeCache, $cacheKey, [], self::MAX_TREE_CACHE, self::class);
            return [];
        }

        $tree = $this->assembleTree($rows);
        unset($rows);
        BoundedLruMap::put(self::$staticTreeCache, $cacheKey, $tree, self::MAX_TREE_CACHE, self::class);

        return $tree;
    }

    /**
     * Fetches raw database rows for active menu items for the target profile.
     *
     * @param string $profile Target application profile.
     * @return array<int, array<string, mixed>> Raw rows array.
     */
    private function fetchRawRows(string $profile): array
    {
        $tier = AppTier::tryFromProfile($profile) ?? AppTier::fromPrefix($this->tablePrefix);
        $dedicatedTable = $tier->menuTable();
        if (!$this->tableExists($dedicatedTable)) {
            $dedicatedTable = $this->tablePrefix . 'core_menu_records';
        }

        if ($this->tableExists($dedicatedTable)) {
            return $this->fetchDedicatedRows($dedicatedTable, $tier->tierId());
        }

        return [];
    }

    /**
     * Queries dedicated core menu table or compatibility view with tier filter.
     *
     * @param string $tableName Table name to query.
     * @param int    $tierId    Target tier identifier.
     * @return array<int, array<string, mixed>> Result rows.
     */
    private function fetchDedicatedRows(string $tableName, int $tierId): array
    {
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $isCentralTable = str_contains($tableName, 'p_core_menu_records');
        $hasTargetTier = $isCentralTable && $this->hasColumn($tableName, 'target_tier_id');
        $hasSpecialAccess = $this->hasColumn($tableName, 'special_access');
        $hasIsActive = $this->hasColumn($tableName, 'is_active');
        $isActiveCol = $hasIsActive ? 'is_active, ' : '1 AS is_active, ';
        $whereParts = [];
        if ($hasSpecialAccess) {
            $whereParts[] = 'special_access = 1';
        }
        if ($hasIsActive) {
            $whereParts[] = 'is_active = 1';
        }
        if ($hasTargetTier) {
            $whereParts[] = 'target_tier_id = :tier_id';
        }
        $whereSql = $whereParts !== [] ? 'WHERE ' . implode(' AND ', $whereParts) . ' ' : '';
        $sql = "SELECT id, parent_id, type, label, route_url, icon_class, sort_order, {$isActiveCol}"
            . "created_at, updated_at, created_by, owner FROM {$quotedTable} {$whereSql}"
            . 'ORDER BY sort_order ASC, id ASC';

        try {
            $stmt = $this->pdo->prepare($sql);
            if ($hasTargetTier) {
                $stmt->execute([':tier_id' => $tierId]);
            } else {
                $stmt->execute();
            }
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();
            return $rows;
        } catch (Exception $e) {
            error_log('[SqlMenuRepository] fetchDedicatedRows query error: ' . $e->getMessage());
            return [];
        }
    }

    private function hasColumn(string $tableName, string $columnName): bool
    {
        $cacheKey = spl_object_id($this->pdo) . ':' . $tableName . '.' . $columnName;
        if (BoundedLruMap::has(self::$columnExistsCache, $cacheKey)) {
            return (bool) BoundedLruMap::get(self::$columnExistsCache, $cacheKey);
        }

        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $exists = $driver === 'sqlite'
            ? $this->hasSqliteColumn($tableName, $columnName)
            : $this->hasMysqlColumn($tableName, $columnName);
        BoundedLruMap::put(self::$columnExistsCache, $cacheKey, $exists, 128, self::class);

        return $exists;
    }

    private function hasMysqlColumn(string $tableName, string $columnName): bool
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT 1 FROM information_schema.COLUMNS ' .
                'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND COLUMN_NAME = :col'
            );
            $stmt->execute([':tbl' => $tableName, ':col' => $columnName]);
            $exists = (bool) $stmt->fetchColumn();
            $stmt->closeCursor();

            return $exists;
        } catch (\PDOException $e) {
            error_log('[SqlMenuRepository] hasColumn error: ' . $e->getMessage());

            return false;
        }
    }

    private function hasSqliteColumn(string $tableName, string $columnName): bool
    {
        $found = false;
        try {
            $quotedTable = SqlIdentifierValidator::quote($tableName);
            $stmt = $this->pdo->query("PRAGMA table_info({$quotedTable})");
            while ($stmt !== false && ($col = $stmt->fetch(PDO::FETCH_ASSOC))) {
                if (($col['name'] ?? '') === $columnName) {
                    $found = true;
                    break;
                }
            }
            if ($stmt !== false) {
                $stmt->closeCursor();
            }
        } catch (Exception $e) {
            error_log('[SqlMenuRepository] hasSqliteColumn error: ' . $e->getMessage());
        }

        return $found;
    }

    private function tableExists(string $tableName): bool
    {
        $cacheKey = spl_object_id($this->pdo) . ':' . $tableName;
        if (BoundedLruMap::has(self::$tableExistsCache, $cacheKey)) {
            return (bool) BoundedLruMap::get(self::$tableExistsCache, $cacheKey);
        }

        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'sqlite'
            ? "SELECT 1 FROM sqlite_master WHERE type IN ('table', 'view') AND name = :tbl"
            : 'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':tbl' => $tableName]);
            $exists = (bool) $stmt->fetchColumn();
            $stmt->closeCursor();
            BoundedLruMap::put(self::$tableExistsCache, $cacheKey, $exists, 128, self::class);
            return $exists;
        } catch (Exception $e) {
            error_log(sprintf('[SqlMenuRepository] tableExists error: %s', $e->getMessage()));
            return false;
        }
    }

    /**
     * Assembles raw row array into nested MenuItem tree.
     *
     * @param array<int, array<string, mixed>> $rows Raw database rows.
     * @return array<int, MenuItem> Nested MenuItem tree.
     */
    private function assembleTree(array $rows): array
    {
        /** @var array<int, MenuItem> $itemsById */
        $itemsById = [];
        /** @var array<int, int|null> $parentIdsById */
        $parentIdsById = [];

        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $parentId = isset($row['parent_id']) ? (int)$row['parent_id'] : null;
            $itemsById[$id] = $this->mapRowToEntity($row, $id, $parentId);
            $parentIdsById[$id] = $parentId;
        }

        /** @var array<int, MenuItem> $rootItems */
        $rootItems = [];

        foreach ($itemsById as $id => $item) {
            $parentId = $parentIdsById[$id];
            $canAttach = $parentId !== null
                && $parentId !== $id
                && isset($itemsById[$parentId])
                && !$this->createsCycle($id, $parentId, $parentIdsById);
            if ($canAttach) {
                $itemsById[$parentId]->addChild($item);
            } else {
                $rootItems[] = $item;
            }
        }

        return $rootItems;
    }

    /** @param array<int, int|null> $parentIdsById */
    private function createsCycle(int $startId, int $parentId, array $parentIdsById): bool
    {
        $visited = [$startId => true];
        $cursor = $parentId;
        while ($cursor !== null) {
            if (isset($visited[$cursor])) {
                return true;
            }
            $visited[$cursor] = true;
            $cursor = $parentIdsById[$cursor] ?? null;
        }

        return false;
    }

    /**
     * Maps single database row to MenuItem domain entity.
     *
     * @param array<string, mixed> $row Database row.
     * @param int $id Record ID.
     * @param int|null $parentId Parent ID.
     * @return MenuItem Mapped MenuItem instance.
     */
    private function mapRowToEntity(array $row, int $id, ?int $parentId): MenuItem
    {
        $createdAt = isset($row['created_at']) && is_string($row['created_at'])
            ? new DateTimeImmutable($row['created_at'])
            : null;

        $updatedAt = isset($row['updated_at']) && is_string($row['updated_at'])
            ? new DateTimeImmutable($row['updated_at'])
            : null;

        return new MenuItem(
            id: $id,
            parentId: $parentId,
            type: (string)$row['type'],
            label: (string)$row['label'],
            routeUrl: isset($row['route_url']) ? (string)$row['route_url'] : null,
            iconClass: isset($row['icon_class']) ? (string)$row['icon_class'] : null,
            sortOrder: (int)$row['sort_order'],
            isActive: (bool)$row['is_active'],
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            createdBy: (int)($row['created_by'] ?? 1),
            owner: (int)($row['owner'] ?? 1)
        );
    }
}
