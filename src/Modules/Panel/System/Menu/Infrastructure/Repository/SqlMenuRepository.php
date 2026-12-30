<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\System\Menu\Domain\Model\MenuItem;
use App\Modules\Panel\System\Menu\Domain\Repository\MenuRepositoryInterface;
use DateTimeImmutable;
use Exception;
use PDO;
use WeakMap;

/**
 * SQL Menu Repository Implementation with WeakMap-isolated Bounded LRU and epoch-invalidated APCu caching.
 */
final class SqlMenuRepository implements MenuRepositoryInterface, ResettableCacheInterface
{
    private const int MAX_TREE_CACHE = 32;
    private const int APCU_TTL_SECONDS = 300;
    private const string APCU_EPOCH_KEY = 'ammonly_menu_tree_epoch_v1';

    private const array OPTIONAL_ROUTING_COLS = [
        'module_name', 'target_type', 'target_entity_id', 'template_id', 'is_home', 'menu_location',
        'language_code', 'view_access', 'allowed_profile_ids', 'allowed_access_ids', 'sidebar_position',
        'page_heading', 'show_page_heading', 'page_heading_tag', 'show_in_menu', 'open_in_new_tab', 'params_json',
    ];

    /** @var array<string, array<int, MenuItem>> Bounded LRU cache of assembled active menu trees. */
    private static array $staticTreeCache = [];

    /** @var WeakMap<PDO, int>|null Monotonic WeakMap PDO instance identifier map preventing SQLite ID reuse. */
    private static ?WeakMap $pdoIds = null;
    private static int $nextPdoSeq = 0;
    private static int $memoryEpoch = 1;

    private readonly string $tablePrefix;
    private readonly string $appProfile;

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null,
        ?string $appProfile = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->appProfile = $appProfile ?? (new TierPrefixResolver())->resolveTier()->value;
    }

    /**
     * Bumps both the in-process epoch and shared APCu epoch token upon menu write/mutation or cache reset.
     */
    public static function bumpCacheEpoch(): void
    {
        self::$staticTreeCache = [];
        self::$memoryEpoch++;
        if (
            function_exists('apcu_enabled')
            && apcu_enabled()
            && function_exists('apcu_fetch')
            && function_exists('apcu_store')
        ) {
            $rawCur = apcu_fetch(self::APCU_EPOCH_KEY);
            $cur = is_numeric($rawCur) && (int) $rawCur > 0 ? (int) $rawCur : 1;
            apcu_store(self::APCU_EPOCH_KEY, $cur + 1, 86400);
        }
    }

    public static function resetCache(): void
    {
        self::bumpCacheEpoch();
        SqlTableSchemaHelper::resetCache();
    }

    public static function resetMemoryState(): void
    {
        self::bumpCacheEpoch();
        SqlTableSchemaHelper::resetMemoryState();
    }

    /** {@inheritdoc} */
    public function getActiveMenuTree(?string $profile = null): array
    {
        $targetProfile = $profile ?? $this->appProfile;
        $driver = $this->resolveDriverName();
        $apcuEpoch = self::readApcuEpoch($driver);
        $epochToken = self::$memoryEpoch . '.' . $apcuEpoch;
        $cacheKey = self::getPdoKey($this->pdo)
            . ':' . $driver
            . ':' . $this->tablePrefix
            . ':' . $epochToken
            . ':' . $targetProfile;

        $cached = BoundedLruMap::get(self::$staticTreeCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $apcuKey = $this->resolveApcuRowsKey($driver, $apcuEpoch, $targetProfile);
        $rows = $this->readApcuRows($apcuKey) ?? $this->fetchAndStoreRawRows($targetProfile, $apcuKey);
        $tree = $rows !== [] ? $this->assembleTree($rows) : [];
        unset($rows);
        BoundedLruMap::put(self::$staticTreeCache, $cacheKey, $tree, self::MAX_TREE_CACHE, self::class);

        return $tree;
    }

    private static function getPdoKey(PDO $pdo): int
    {
        self::$pdoIds ??= new WeakMap();
        if (!isset(self::$pdoIds[$pdo])) {
            self::$pdoIds[$pdo] = ++self::$nextPdoSeq;
        }

        return self::$pdoIds[$pdo];
    }

    private function resolveDriverName(): string
    {
        try {
            $raw = strtolower(trim((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)));

            return $raw !== '' ? $raw : 'unknown';
        } catch (Exception $e) {
            error_log('[SqlMenuRepository] Driver attribute check notice: ' . $e->getMessage());

            return 'unknown';
        }
    }

    private static function canUseApcu(string $driver): bool
    {
        return PHP_SAPI !== 'cli'
            && $driver !== 'sqlite'
            && function_exists('apcu_enabled')
            && apcu_enabled()
            && function_exists('apcu_fetch')
            && function_exists('apcu_store');
    }

    private static function readApcuEpoch(string $driver): int
    {
        if (!self::canUseApcu($driver)) {
            return 0;
        }
        $raw = apcu_fetch(self::APCU_EPOCH_KEY);

        return is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;
    }

    private function resolveApcuRowsKey(string $driver, int $apcuEpoch, string $targetProfile): ?string
    {
        if (!self::canUseApcu($driver)) {
            return null;
        }

        return "ammonly_menu_rows_v1:{$this->tablePrefix}:{$apcuEpoch}:{$targetProfile}";
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */
    private function readApcuRows(?string $apcuKey): ?array
    {
        if ($apcuKey === null || !function_exists('apcu_fetch')) {
            return null;
        }
        $hit = false;
        $cachedRows = apcu_fetch($apcuKey, $hit);

        /** @var array<int, array<string, mixed>>|null */
        return ($hit && is_array($cachedRows)) ? $cachedRows : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchAndStoreRawRows(string $targetProfile, ?string $apcuKey): array
    {
        $rows = $this->fetchRawRows($targetProfile);
        if ($apcuKey !== null && function_exists('apcu_store')) {
            apcu_store($apcuKey, $rows, self::APCU_TTL_SECONDS);
        }

        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchRawRows(string $profile): array
    {
        $tier = AppTier::tryFromProfile($profile) ?? AppTier::tryFromPrefix($this->tablePrefix);
        $dedicatedTable = $tier !== null ? $tier->menuTable() : ($this->tablePrefix . 'core_menu_records');
        if (!$this->tableExists($dedicatedTable)) {
            $dedicatedTable = $this->tablePrefix . 'core_menu_records';
        }

        return ($tier !== null && $this->tableExists($dedicatedTable))
            ? $this->fetchDedicatedRows($dedicatedTable, $tier->tierId())
            : [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchDedicatedRows(string $tableName, int $tierId): array
    {
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $isCentralTable = str_contains($tableName, AppTier::controlPlane()->coreTable('menu_records'));
        $hasTargetTier = $isCentralTable && $this->hasColumn($tableName, 'target_tier_id');
        $hasSpecialAccess = $this->hasColumn($tableName, 'special_access');
        $hasIsActive = $this->hasColumn($tableName, 'is_active');
        $isActiveCol = $hasIsActive ? 'is_active, ' : '1 AS is_active, ';
        $extraCols = '';
        foreach (self::OPTIONAL_ROUTING_COLS as $optCol) {
            if ($this->hasColumn($tableName, $optCol)) {
                $extraCols .= $optCol . ', ';
            }
        }
        $whereParts = [];
        if ($hasSpecialAccess) {
            $whereParts[] = 'special_access = ' . SpecialAccess::AVAILABLE;
        }
        if ($hasIsActive) {
            $whereParts[] = 'is_active = 1';
        }
        if ($hasTargetTier) {
            $whereParts[] = 'target_tier_id = :tier_id';
        }
        $whereSql = $whereParts !== [] ? 'WHERE ' . implode(' AND ', $whereParts) . ' ' : '';
        $sql = "SELECT id, parent_id, type, label, route_url, icon_class, sort_order, {$extraCols}{$isActiveCol}"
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
        return SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, $columnName);
    }

    private function tableExists(string $tableName): bool
    {
        return SqlTableSchemaHelper::tableExists($this->pdo, $tableName);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, MenuItem>
     */
    private function assembleTree(array $rows): array
    {
        /** @var array<int, MenuItem> $itemsById */
        $itemsById = [];
        /** @var array<int, int|null> $parentIdsById */
        $parentIdsById = [];

        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $parentId = isset($row['parent_id']) ? (int) $row['parent_id'] : null;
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
     * @param array<string, mixed> $row
     */
    private function mapRowToEntity(array $row, int $id, ?int $parentId): MenuItem
    {
        $createdAt = isset($row['created_at']) && is_string($row['created_at'])
            ? new DateTimeImmutable($row['created_at'])
            : null;
        $updatedAt = isset($row['updated_at']) && is_string($row['updated_at'])
            ? new DateTimeImmutable($row['updated_at'])
            : null;

        $item = new MenuItem(
            id: $id,
            parentId: $parentId,
            type: (string) $row['type'],
            label: (string) $row['label'],
            routeUrl: isset($row['route_url']) ? (string) $row['route_url'] : null,
            iconClass: isset($row['icon_class']) ? (string) $row['icon_class'] : null,
            sortOrder: (int) $row['sort_order'],
            isActive: (bool) $row['is_active'],
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            createdBy: (int) ($row['created_by'] ?? 1),
            owner: (int) ($row['owner'] ?? 1)
        );
        $item = $item->withRoutingMeta($row);

        return isset($row['module_name']) && is_string($row['module_name']) && $row['module_name'] !== ''
            ? $item->withCatalogMeta($row['module_name'])
            : $item;
    }
}
