<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use InvalidArgumentException;
use PDO;
use App\Modules\Panel\Identity\Structure\Domain\Repository\{
    StructureMembershipRepositoryInterface, StructureRepositoryInterface
};
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Infrastructure\Repository\CoOwnerTableWriter;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Structure\Domain\Model\StructureNode;

/**
 * SQL Implementation of Structure Repository with bounded LRU and epoch-invalidated APCu caching.
 */
final class SqlStructureRepository implements StructureRepositoryInterface, ResettableCacheInterface
{
    private const array MUTABLE_COLS = [
        'name', 'code', 'parent_id', 'structure_type', 'description', 'logo', 'sort_order', 'status',
        'special_access', 'updated_at', 'owner', 'owner_type', 'address_street', 'address_building_number',
        'address_apartment_number', 'address_postal_code', 'address_city', 'address_country',
        'address_latitude', 'address_longitude',
    ];
    private const string SELECT_COLS = 'id, name, code, parent_id, structure_type, description, logo, '
        . 'sort_order, status, special_access, created_at, updated_at, created_by, owner, owner_type, '
        . 'address_street, address_building_number, address_apartment_number, address_postal_code, '
        . 'address_city, address_country, address_latitude, address_longitude';
    private const int MAX_CACHE_ENTRIES = 256;
    private const int APCU_TTL_SECONDS = 300;
    private const string APCU_EPOCH_KEY = 'ammonly_structure_nodes_epoch_v1';

    /** @var array<string, bool> */
    private static array $tableExistsCache = [];
    /** @var array<string, StructureNode> */
    private static array $nodeByIdCache = [];
    /** @var array<string, StructureNode> */
    private static array $nodeByCodeCache = [];
    private static int $localEpoch = 1;

    /** @var array<int, StructureNode>|null */
    private ?array $treeCache = null;
    private ?string $resolvedTableName = null;

    private readonly string $tablePrefix;
    private readonly StructureNodeHydrator $hydrator;
    private readonly SqlStructureHierarchyQuery $hierarchyQuery;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?StructureMembershipRepositoryInterface $membershipRepo = null,
        ?string $tablePrefix = null,
        ?StructureNodeHydrator $hydrator = null,
        ?SqlStructureHierarchyQuery $hierarchyQuery = null,
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (AppTier::tryFromPrefix($resolved) === null) {
            throw new InvalidArgumentException("Invalid tier prefix: {$resolved}");
        }
        $this->tablePrefix = $resolved;
        $this->hydrator = $hydrator ?? new StructureNodeHydrator($membershipRepo);
        $this->hierarchyQuery = $hierarchyQuery ?? new SqlStructureHierarchyQuery($this->pdo, $this->tablePrefix);
    }

    public function forPrefix(string $prefix): self
    {
        $scopedMembership = $this->membershipRepo instanceof SqlStructureMembershipRepository
            ? $this->membershipRepo->forPrefix($prefix)
            : $this->membershipRepo;

        return new self($this->pdo, $scopedMembership, $prefix);
    }

    public static function clearCache(): void
    {
        self::$tableExistsCache = [];
        self::$nodeByIdCache = [];
        self::$nodeByCodeCache = [];
        self::bumpApcuEpoch();
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    private static function bumpApcuEpoch(): void
    {
        ++self::$localEpoch;
        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_store')) {
            $raw = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
            $cur = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;
            apcu_store(self::APCU_EPOCH_KEY, $cur + 1, 86400);
        }
    }

    private function invalidateNodeCaches(): void
    {
        self::$nodeByIdCache = [];
        self::$nodeByCodeCache = [];
        $this->treeCache = null;
        self::bumpApcuEpoch();
    }

    private function resolveApcuKey(string $suffix): ?string
    {
        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        if (PHP_SAPI === 'cli' || $driver !== 'mysql' || !function_exists('apcu_enabled') || !apcu_enabled()) {
            return null;
        }
        $raw = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
        $epoch = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;

        return "ammonly_struct_v1:{$driver}:{$this->tablePrefix}:{$epoch}:{$suffix}";
    }

    private function getTableName(): string
    {
        if ($this->resolvedTableName !== null) {
            return $this->resolvedTableName;
        }
        $primary = $this->tablePrefix . 'mod_structure_records';
        $resolved = $primary;
        if (strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) !== 'mysql') {
            $candidates = array_unique([
                $primary,
                AppTier::from('panel')->moduleTable('structure'),
                AppTier::from('workspace')->moduleTable('structure'),
                AppTier::from('cms')->moduleTable('structure'),
            ]);
            foreach ($candidates as $candidate) {
                if ($this->tableExists($candidate)) {
                    $resolved = $candidate;
                    break;
                }
            }
        }

        return $this->resolvedTableName = $resolved;
    }

    private function tableExists(string $tableName): bool
    {
        $cacheKey = spl_object_id($this->pdo) . ':' . $tableName;
        if (BoundedLruMap::has(self::$tableExistsCache, $cacheKey)) {
            return (bool) BoundedLruMap::get(self::$tableExistsCache, $cacheKey, false);
        }
        $exists = false;
        try {
            $stmt = $this->pdo->query('SELECT 1 FROM `' . preg_replace('/\W/', '', $tableName) . '` LIMIT 1');
            $exists = $stmt !== false;
            if ($stmt !== false) {
                $stmt->closeCursor();
            }
        } catch (Exception $e) {
            if (!str_contains($e->getMessage(), 'no such table') && !str_contains($e->getMessage(), "doesn't exist")) {
                error_log("[SqlStructureRepository] tableExists error: {$tableName} - " . $e->getMessage());
            }
        }
        BoundedLruMap::put(self::$tableExistsCache, $cacheKey, $exists, self::MAX_CACHE_ENTRIES, self::class);

        return $exists;
    }

    public function findById(int $id): ?StructureNode
    {
        $seed = self::$localEpoch . ':' . spl_object_id($this->pdo) . ':' . $this->getTableName() . ':';
        $cached = BoundedLruMap::get(self::$nodeByIdCache, $seed . $id);
        if ($cached instanceof StructureNode) {
            return $cached;
        }
        $row = $this->loadRowByIdWithApcu($id);

        return $row !== null ? $this->storeNodeInCache($seed, $this->hydrator->hydrateNode($row)) : null;
    }

    /** @return array<string, mixed>|null */
    private function loadRowByIdWithApcu(int $id): ?array
    {
        $apcuKey = $this->resolveApcuKey('id_' . $id);
        $hit = false;
        $apcuRow = ($apcuKey !== null && function_exists('apcu_fetch')) ? apcu_fetch($apcuKey, $hit) : null;
        if ($hit && is_array($apcuRow)) {
            return $apcuRow;
        }
        try {
            $row = $this->fetchSingleRow('id = :id', [':id' => $id]);
            if ($row !== null && $apcuKey !== null && function_exists('apcu_store')) {
                apcu_store($apcuKey, $row, self::APCU_TTL_SECONDS);
            }

            return $row;
        } catch (Exception $e) {
            error_log('Structure findById failed: ' . $e->getMessage());

            return null;
        }
    }

    public function findByCode(string $code): ?StructureNode
    {
        $seed = self::$localEpoch . ':' . spl_object_id($this->pdo) . ':' . $this->getTableName() . ':';
        $cached = BoundedLruMap::get(self::$nodeByCodeCache, $seed . $code);
        if ($cached instanceof StructureNode) {
            return $cached;
        }
        try {
            $row = $this->fetchSingleRow('code = :code', [':code' => $code]);

            return $row !== null ? $this->storeNodeInCache($seed, $this->hydrator->hydrateNode($row)) : null;
        } catch (Exception $e) {
            error_log('Structure findByCode failed: ' . $e->getMessage());

            return null;
        }
    }

    private function storeNodeInCache(string $seed, StructureNode $node): StructureNode
    {
        if ($node->getId() !== null) {
            BoundedLruMap::put(
                self::$nodeByIdCache, $seed . $node->getId(), $node, self::MAX_CACHE_ENTRIES, self::class
            );
        }
        if ($node->getCode() !== null) {
            BoundedLruMap::put(
                self::$nodeByCodeCache, $seed . $node->getCode(), $node, self::MAX_CACHE_ENTRIES, self::class
            );
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private function fetchSingleRow(string $whereClause, array $params): ?array
    {
        $rawTable = $this->getTableName();
        $tableName = SqlIdentifierValidator::quote($rawTable);
        $coSelect = (new CoOwnerSnapshotColumn())->selectOrNull($this->pdo, $rawTable, $tableName);
        $stmt = $this->pdo->prepare(
            'SELECT ' . self::SELECT_COLS . ", {$coSelect} FROM {$tableName} "
            . "WHERE {$whereClause} AND `special_access` = 1 LIMIT 1"
        );
        if ($stmt === false) {
            return null;
        }
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findAllActive(): array
    {
        return array_map(
            fn(array $r): StructureNode => $this->hydrator->hydrateNode($r),
            $this->loadActiveRowsWithApcu()
        );
    }

    /** @return list<array<string, mixed>> */
    private function loadActiveRowsWithApcu(): array
    {
        $apcuKey = $this->resolveApcuKey('all_active');
        $hit = false;
        $apcuRows = ($apcuKey !== null && function_exists('apcu_fetch')) ? apcu_fetch($apcuKey, $hit) : null;
        if ($hit && is_array($apcuRows)) {
            /** @var list<array<string, mixed>> $apcuRows */
            return $apcuRows;
        }
        try {
            $rawTable = $this->getTableName();
            $quoted = SqlIdentifierValidator::quote($rawTable);
            $coSelect = (new CoOwnerSnapshotColumn())->selectOrNull($this->pdo, $rawTable, $quoted);
            $stmt = $this->pdo->query(
                'SELECT ' . self::SELECT_COLS . ", {$coSelect} FROM {$quoted} "
                . "WHERE status = 'active' AND special_access = " . SpecialAccess::AVAILABLE
                . ' ORDER BY sort_order ASC, id ASC'
            );
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            if ($stmt !== false && $apcuKey !== null && function_exists('apcu_store')) {
                apcu_store($apcuKey, $rows, self::APCU_TTL_SECONDS);
            }

            return $rows;
        } catch (Exception $e) {
            error_log('Structure findAllActive failed: ' . $e->getMessage());

            return [];
        }
    }

    public function getTree(): array
    {
        if ($this->treeCache !== null) {
            return $this->treeCache;
        }
        $nodesById = [];
        foreach ($this->findAllActive() as $node) {
            $nodesById[(int) $node->getId()] = $node;
        }
        $rootNodes = [];
        foreach ($nodesById as $node) {
            $pid = $node->getParentId();
            if ($pid !== null && isset($nodesById[$pid])) {
                $nodesById[$pid]->addChild($node);
            } else {
                $rootNodes[] = $node;
            }
        }

        return $this->treeCache = $rootNodes;
    }

    public function save(StructureNode $node): int
    {
        $this->invalidateNodeCaches();
        $tableName = $this->getTableName();
        $now = date('Y-m-d H:i:s');
        $params = [
            ':name' => $node->getName(), ':code' => $node->getCode(), ':parent_id' => $node->getParentId(),
            ':structure_type' => $node->getStructureType()->value, ':description' => $node->getDescription(),
            ':logo' => $node->getLogo(), ':sort_order' => $node->getSortOrder(), ':status' => $node->getStatus(),
            ':special_access' => $node->getSpecialAccess(), ':updated_at' => $now,
            ':owner' => $node->getOwner(), ':owner_type' => $node->getOwnerType(),
            ':address_street' => $node->getAddressStreet(),
            ':address_building_number' => $node->getAddressBuildingNumber(),
            ':address_apartment_number' => $node->getAddressApartmentNumber(),
            ':address_postal_code' => $node->getAddressPostalCode(), ':address_city' => $node->getAddressCity(),
            ':address_country' => $node->getAddressCountry(),
            ':address_latitude' => $node->getAddressLatitude(), ':address_longitude' => $node->getAddressLongitude(),
        ];

        $isInsert = $node->getId() === null || $node->getId() <= 0;
        $colList = implode(', ', self::MUTABLE_COLS);
        $valList = implode(', ', array_map(static fn(string $c): string => ':' . $c, self::MUTABLE_COLS));
        $setList = implode(', ', array_map(static fn(string $c): string => "{$c} = :{$c}", self::MUTABLE_COLS));
        $sql = $isInsert
            ? "INSERT INTO {$tableName} ({$colList}, created_at, created_by) "
                . "VALUES ({$valList}, :created_at, :created_by)"
            : "UPDATE {$tableName} SET {$setList} WHERE id = :id";
        $execParams = $isInsert
            ? $params + [':created_at' => $now, ':created_by' => $node->getCreatedBy()]
            : $params + [':id' => $node->getId()];
        $this->pdo->prepare($sql)->execute($execParams);
        $nodeId = $isInsert ? (int) $this->pdo->lastInsertId() : (int) $node->getId();
        (new CoOwnerTableWriter($this->pdo))->replaceForRecordsTable($tableName, $nodeId, $node->getCoOwners());

        return $nodeId;
    }

    public function delete(int $id): bool
    {
        $this->invalidateNodeCaches();
        $quoted = SqlIdentifierValidator::quote($this->getTableName());
        $stmt = $this->pdo->prepare("DELETE FROM {$quoted} WHERE id = :id");

        return $stmt->execute([':id' => $id]);
    }

    public function countChildNodes(int $structureId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM ' . SqlIdentifierValidator::quote($this->getTableName()) . ' WHERE parent_id = :pid'
        );
        $stmt->execute([':pid' => $structureId]);

        return (int) $stmt->fetchColumn();
    }

    public function countAssignedRecords(int $structureId): int
    {
        return $this->hierarchyQuery->countAssignedRecords($structureId);
    }

    public function findHighestHierarchyLogo(): ?string
    {
        return $this->tableExists($t = $this->getTableName())
            ? $this->hierarchyQuery->findHighestHierarchyLogo($t)
            : null;
    }
}
