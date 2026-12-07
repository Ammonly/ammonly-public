<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Structure\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Infrastructure\Repository\CoOwnerTableWriter;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Structure\Domain\Model\StructureNode;
use App\Modules\Structure\Domain\Repository\StructureMembershipRepositoryInterface;
use App\Modules\Structure\Domain\Repository\StructureRepositoryInterface;
use PDO;

/**
 * SQL Implementation of Structure Repository.
 */
final class SqlStructureRepository implements StructureRepositoryInterface, ResettableCacheInterface
{
    private const string SELECT_COLS = 'id, name, code, parent_id, structure_type, description, logo, '
        . 'sort_order, status, special_access, created_at, updated_at, created_by, owner, owner_type, '
        . 'address_street, address_building_number, address_apartment_number, address_postal_code, '
        . 'address_city, address_country, address_latitude, address_longitude';

    /** @var array<string, bool> */
    private static array $tableExistsCache = [];
    /** @var array<string, StructureNode> */
    private static array $nodeByIdCache = [];
    /** @var array<string, StructureNode> */
    private static array $nodeByCodeCache = [];

    /** @var array<int, StructureNode>|null In-memory cache of assembled active structure tree. */
    private ?array $treeCache = null;

    /** @var string|null Cached resolved table name. */
    private ?string $resolvedTableName = null;

    private readonly string $tablePrefix;
    private readonly StructureNodeHydrator $hydrator;
    private readonly SqlStructureHierarchyQuery $hierarchyQuery;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?StructureMembershipRepositoryInterface $membershipRepo = null,
        ?string $tablePrefix = null,
        ?StructureNodeHydrator $hydrator = null,
        ?SqlStructureHierarchyQuery $hierarchyQuery = null
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (AppTier::tryFromPrefix($resolved) === null) {
            throw new \InvalidArgumentException("Invalid tier prefix: {$resolved}");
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
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    /** Resolves existing table name for structure records. */
    private function getTableName(): string
    {
        if ($this->resolvedTableName !== null) {
            return $this->resolvedTableName;
        }
        $primary = $this->tablePrefix . 'mod_structure_records';
        $candidates = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'mysql'
            ? []
            : array_unique([
                $primary,
                AppTier::from('panel')->moduleTable('structure'),
                AppTier::from('helpdesk')->moduleTable('structure'),
                AppTier::from('crm')->moduleTable('structure'),
                AppTier::from('shop')->moduleTable('structure'),
            ]);
        foreach ($candidates as $table) {
            if ($this->tableExists($table)) {
                return $this->resolvedTableName = $table;
            }
        }

        return $this->resolvedTableName = $primary;
    }

    private function tableExists(string $tableName): bool
    {
        $cacheKey = spl_object_id($this->pdo) . ':' . $tableName;
        if (isset(self::$tableExistsCache[$cacheKey])) {
            return self::$tableExistsCache[$cacheKey];
        }

        try {
            $quoted = preg_replace('/\W/', '', $tableName);
            $stmt = $this->pdo->query("SELECT 1 FROM `{$quoted}` LIMIT 1");
            $exists = $stmt !== false;
            if ($stmt !== false) {
                $stmt->closeCursor();
            }
            self::$tableExistsCache[$cacheKey] = $exists;

            return $exists;
        } catch (\Exception $e) {
            $this->logTableCheckError($tableName, $e);
            self::$tableExistsCache[$cacheKey] = false;

            return false;
        }
    }

    private function logTableCheckError(string $tableName, \Exception $e): void
    {
        if (!str_contains($e->getMessage(), 'no such table') && !str_contains($e->getMessage(), "doesn't exist")) {
            error_log("[SqlStructureRepository] tableExists error: {$tableName} - " . $e->getMessage());
        }
    }

    /** {@inheritdoc} */
    public function findById(int $id): ?StructureNode
    {
        $tableName = $this->getTableName();
        $seed = spl_object_id($this->pdo) . ':' . $tableName . ':';
        $cacheKey = $seed . $id;
        if (isset(self::$nodeByIdCache[$cacheKey])) {
            return self::$nodeByIdCache[$cacheKey];
        }

        $node = null;
        try {
            $row = $this->fetchSingleRow('id = :id', [':id' => $id]);
            if ($row !== null) {
                $node = $this->hydrator->hydrateNode($row);
                if (count(self::$nodeByIdCache) >= 256) {
                    array_shift(self::$nodeByIdCache);
                }
                self::$nodeByIdCache[$cacheKey] = $node;
                if ($node->getCode() !== null) {
                    self::$nodeByCodeCache[$seed . $node->getCode()] = $node;
                }
            }
        } catch (\Exception $e) {
            error_log('Structure findById failed: ' . $e->getMessage());
        }

        return $node;
    }

    /** {@inheritdoc} */
    public function findByCode(string $code): ?StructureNode
    {
        $tableName = $this->getTableName();
        $seed = spl_object_id($this->pdo) . ':' . $tableName . ':';
        $cacheKey = $seed . $code;
        if (isset(self::$nodeByCodeCache[$cacheKey])) {
            return self::$nodeByCodeCache[$cacheKey];
        }

        $node = null;
        try {
            $row = $this->fetchSingleRow('code = :code', [':code' => $code]);
            if ($row !== null) {
                $node = $this->hydrator->hydrateNode($row);
                if (count(self::$nodeByCodeCache) >= 256) {
                    array_shift(self::$nodeByCodeCache);
                }
                self::$nodeByCodeCache[$cacheKey] = $node;
                if ($node->getId() !== null) {
                    self::$nodeByIdCache[$seed . $node->getId()] = $node;
                }
            }
        } catch (\Exception $e) {
            error_log('Structure findByCode failed: ' . $e->getMessage());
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
        $sql = 'SELECT ' . self::SELECT_COLS . ", {$coSelect} FROM {$tableName} "
            . "WHERE {$whereClause} AND `special_access` = 1 LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        if ($stmt === false) {
            return null;
        }
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** {@inheritdoc} */
    public function findAllActive(): array
    {
        try {
            $rawTable = $this->getTableName();
            $quoted = SqlIdentifierValidator::quote($rawTable);
            $coSelect = (new CoOwnerSnapshotColumn())->selectOrNull($this->pdo, $rawTable, $quoted);
            $sql = 'SELECT ' . self::SELECT_COLS . ", {$coSelect} FROM {$quoted} "
                . "WHERE status = 'active' AND special_access = 1 ORDER BY sort_order ASC, id ASC";

            $stmt = $this->pdo->query($sql);
            if ($stmt === false) {
                return [];
            }

            /** @var array<int, array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $nodes = [];
            foreach ($rows as $row) {
                $nodes[] = $this->hydrator->hydrateNode($row);
            }

            return $nodes;
        } catch (\Exception $e) {
            error_log('Structure findAllActive failed: ' . $e->getMessage());
            return [];
        }
    }

    /** {@inheritdoc} */
    public function getTree(): array
    {
        if ($this->treeCache !== null) {
            return $this->treeCache;
        }

        $allNodes = $this->findAllActive();
        /** @var array<int, StructureNode> $nodesById */
        $nodesById = [];
        /** @var array<int, int|null> $parentIdsById */
        $parentIdsById = [];

        foreach ($allNodes as $node) {
            $id = (int) $node->getId();
            $nodesById[$id] = $node;
            $parentIdsById[$id] = $node->getParentId();
        }

        /** @var array<int, StructureNode> $rootNodes */
        $rootNodes = [];
        foreach ($nodesById as $id => $node) {
            $parentId = $parentIdsById[$id];
            if ($parentId !== null && isset($nodesById[$parentId])) {
                $nodesById[$parentId]->addChild($node);
            } else {
                $rootNodes[] = $node;
            }
        }

        $this->treeCache = $rootNodes;
        return $this->treeCache;
    }

    /** {@inheritdoc} */
    public function save(StructureNode $node): int
    {
        self::$nodeByIdCache = [];
        self::$nodeByCodeCache = [];
        $this->treeCache = null;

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
            ':address_latitude' => $node->getAddressLatitude(),
            ':address_longitude' => $node->getAddressLongitude(),
        ];

        if ($node->getId() === null || $node->getId() <= 0) {
            $sql = "INSERT INTO {$tableName} (name, code, parent_id, structure_type, description, logo, sort_order, "
                . 'status, special_access, created_at, updated_at, created_by, owner, owner_type, '
                . 'address_street, address_building_number, address_apartment_number, address_postal_code, '
                . 'address_city, address_country, address_latitude, address_longitude) VALUES '
                . '(:name, :code, :parent_id, :structure_type, :description, :logo, :sort_order, :status, '
                . ':special_access, :created_at, :updated_at, :created_by, :owner, :owner_type, '
                . ':address_street, :address_building_number, :address_apartment_number, :address_postal_code, '
                . ':address_city, :address_country, :address_latitude, :address_longitude)';

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params + [':created_at' => $now, ':created_by' => $node->getCreatedBy()]);
            $newId = (int) $this->pdo->lastInsertId();
            (new CoOwnerTableWriter($this->pdo))->replaceForRecordsTable($tableName, $newId, $node->getCoOwners());

            return $newId;
        }

        $sql = "UPDATE {$tableName} SET name = :name, code = :code, parent_id = :parent_id, "
            . 'structure_type = :structure_type, description = :description, logo = :logo, sort_order = :sort_order, '
            . 'status = :status, special_access = :special_access, updated_at = :updated_at, owner = :owner, '
            . 'owner_type = :owner_type, address_street = :address_street, '
            . 'address_building_number = :address_building_number, '
            . 'address_apartment_number = :address_apartment_number, address_postal_code = :address_postal_code, '
            . 'address_city = :address_city, address_country = :address_country, '
            . 'address_latitude = :address_latitude, address_longitude = :address_longitude WHERE id = :id';

        $stmt = $this->pdo->prepare($sql);
        $params[':id'] = $node->getId();
        $stmt->execute($params);
        $nodeId = (int) $node->getId();
        (new CoOwnerTableWriter($this->pdo))->replaceForRecordsTable($tableName, $nodeId, $node->getCoOwners());

        return $nodeId;
    }

    /** {@inheritdoc} */
    public function delete(int $id): bool
    {
        self::$nodeByIdCache = [];
        self::$nodeByCodeCache = [];
        $this->treeCache = null;

        $quoted = SqlIdentifierValidator::quote($this->getTableName());
        $stmt = $this->pdo->prepare("DELETE FROM {$quoted} WHERE id = :id");

        return $stmt->execute([':id' => $id]);
    }

    /**
     * {@inheritdoc}
     */
    public function countChildNodes(int $structureId): int
    {
        $quoted = SqlIdentifierValidator::quote($this->getTableName());
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$quoted} WHERE parent_id = :pid");
        $stmt->execute([':pid' => $structureId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * {@inheritdoc}
     */
    public function countAssignedRecords(int $structureId): int
    {
        return $this->hierarchyQuery->countAssignedRecords($structureId);
    }

    /**
     * {@inheritdoc}
     */
    public function findHighestHierarchyLogo(): ?string
    {
        $table = $this->getTableName();
        if (!$this->tableExists($table)) {
            return null;
        }

        return $this->hierarchyQuery->findHighestHierarchyLogo($table);
    }
}
