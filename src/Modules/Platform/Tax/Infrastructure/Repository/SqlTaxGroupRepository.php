<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Tax\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Repository\TenantAwareRepositoryTrait;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Tax\Domain\Model\TaxGroup;
use App\Modules\Tax\Domain\Model\TaxGroupItem;
use App\Modules\Tax\Domain\Repository\TaxGroupRepositoryInterface;
use App\Modules\Tax\Domain\Repository\TaxRateRepositoryInterface;
use PDO;

/**
 * SQL/PDO repository for managing TaxGroup aggregates and their assigned rates.
 */
final class SqlTaxGroupRepository implements TaxGroupRepositoryInterface
{
    use TenantAwareRepositoryTrait;

    private const string PARAM_GROUP_ID = ':group_id';

    /** @var array<string, TaxGroup> */
    private static array $cacheById = [];

    /** @var array<string, TaxGroup> */
    private static array $cacheByCode = [];

    /** @var array<string, TaxGroup[]> */
    private static array $cacheAll = [];

    private readonly string $tablePrefix;

    /**
     * SqlTaxGroupRepository constructor.
     */
    public function __construct(
        protected readonly PDO $pdo,
        private readonly TaxRateRepositoryInterface $taxRateRepo,
        ?string $tablePrefix = null,
        protected readonly ?InstanceContextManagerInterface $instanceManager = null,
        protected readonly ?PDO $userPdo = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public static function clearCache(): void
    {
        self::$cacheById = [];
        self::$cacheByCode = [];
        self::$cacheAll = [];
    }

    /**
     * @inheritDoc
     */
    public function findById(int $id): ?TaxGroup
    {
        $cacheKey = $this->tablePrefix . ':' . $id;
        if (isset(self::$cacheById[$cacheKey])) {
            return self::$cacheById[$cacheKey];
        }

        $table = $this->quotedGroupsTable();
        $sql = "SELECT `id`, `group_code`, `group_name`, `description`, `is_active`, `owner`,
                       `created_at`, `updated_at`
                FROM {$table}
                WHERE `id` = :id AND `special_access` != 3
                LIMIT 1";

        $stmt = $this->getPdo()->prepare($sql);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        $items = $this->loadGroupItems((int) $row['id']);

        $group = new TaxGroup(
            id: (int) $row['id'],
            groupCode: (string) $row['group_code'],
            groupName: (string) $row['group_name'],
            description: $row['description'] !== null ? (string) $row['description'] : null,
            isActive: (bool) $row['is_active'],
            items: $items,
            owner: (int) ($row['owner'] ?? 1),
            createdAt: isset($row['created_at']) ? (string) $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) ? (string) $row['updated_at'] : null,
        );

        $this->storeInCache($group);

        return $group;
    }

    /**
     * @inheritDoc
     */
    public function findByCode(string $code): ?TaxGroup
    {
        $cacheKey = $this->tablePrefix . ':' . $code;
        if (isset(self::$cacheByCode[$cacheKey])) {
            return self::$cacheByCode[$cacheKey];
        }

        $table = $this->quotedGroupsTable();
        $sql = "SELECT `id`, `group_code`, `group_name`, `description`, `is_active`, `owner`,
                       `created_at`, `updated_at`
                FROM {$table}
                WHERE `group_code` = :code AND `special_access` != 3
                LIMIT 1";

        $stmt = $this->getPdo()->prepare($sql);
        $stmt->bindValue(':code', $code, PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        $items = $this->loadGroupItems((int) $row['id']);

        $group = new TaxGroup(
            id: (int) $row['id'],
            groupCode: (string) $row['group_code'],
            groupName: (string) $row['group_name'],
            description: $row['description'] !== null ? (string) $row['description'] : null,
            isActive: (bool) $row['is_active'],
            items: $items,
            owner: (int) ($row['owner'] ?? 1),
            createdAt: isset($row['created_at']) ? (string) $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) ? (string) $row['updated_at'] : null,
        );

        $this->storeInCache($group);

        return $group;
    }

    /**
     * @inheritDoc
     */
    public function findAll(array $filters = []): array
    {
        if (empty($filters) && isset(self::$cacheAll[$this->tablePrefix])) {
            return self::$cacheAll[$this->tablePrefix];
        }

        $table = $this->quotedGroupsTable();
        $where = [!empty($filters['is_active']) ? '`special_access` = 1' : '`special_access` != 3'];
        $params = [];

        if (isset($filters['is_active'])) {
            $where[] = '`is_active` = :is_active';
            $params[':is_active'] = (int) $filters['is_active'];
        }

        $whereSql = implode(' AND ', $where);
        $sql = "SELECT `id`, `group_code`, `group_name`, `description`, `is_active`, `owner`,
                       `created_at`, `updated_at`
                FROM {$table}
                WHERE {$whereSql}
                ORDER BY `id` ASC";

        $stmt = $this->getPdo()->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->execute();

        $groups = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $items = $this->loadGroupItems((int) $row['id']);
            $groups[] = new TaxGroup(
                id: (int) $row['id'],
                groupCode: (string) $row['group_code'],
                groupName: (string) $row['group_name'],
                description: $row['description'] !== null ? (string) $row['description'] : null,
                isActive: (bool) $row['is_active'],
                items: $items,
                owner: (int) ($row['owner'] ?? 1),
                createdAt: isset($row['created_at']) ? (string) $row['created_at'] : null,
                updatedAt: isset($row['updated_at']) ? (string) $row['updated_at'] : null,
            );
        }

        if (empty($filters)) {
            self::$cacheAll[$this->tablePrefix] = $groups;
        }

        return $groups;
    }

    private function storeInCache(TaxGroup $group): void
    {
        if ($group->id !== null) {
            self::$cacheById[$this->tablePrefix . ':' . $group->id] = $group;
        }
        self::$cacheByCode[$this->tablePrefix . ':' . $group->groupCode] = $group;
    }

    /**
     * @inheritDoc
     */
    public function save(TaxGroup $taxGroup): TaxGroup
    {
        self::clearCache();
        $table = $this->quotedGroupsTable();

        if ($taxGroup->id !== null && $taxGroup->id > 0) {
            $sql = "UPDATE {$table} SET
                        `group_code` = :group_code,
                        `group_name` = :group_name,
                        `description` = :description,
                        `is_active` = :is_active,
                        `owner` = :owner
                    WHERE `id` = :id";
            $stmt = $this->getPdo()->prepare($sql);
            $stmt->bindValue(':id', $taxGroup->id, PDO::PARAM_INT);
        } else {
            $sql = "INSERT INTO {$table} (`group_code`, `group_name`, `description`, `is_active`, `owner`)
                    VALUES (:group_code, :group_name, :description, :is_active, :owner)";
            $stmt = $this->getPdo()->prepare($sql);
        }

        $stmt->bindValue(':group_code', $taxGroup->groupCode, PDO::PARAM_STR);
        $stmt->bindValue(':group_name', $taxGroup->groupName, PDO::PARAM_STR);
        $stmt->bindValue(':description', $taxGroup->description, PDO::PARAM_STR);
        $stmt->bindValue(':is_active', $taxGroup->isActive ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':owner', $taxGroup->owner, PDO::PARAM_INT);
        $stmt->execute();

        if ($taxGroup->id === null || $taxGroup->id <= 0) {
            $taxGroup->id = (int) $this->getPdo()->lastInsertId();
        }

        $this->saveGroupItems($taxGroup->id, $taxGroup->items);

        return $taxGroup;
    }

    /**
     * @inheritDoc
     */
    public function delete(int $id): bool
    {
        self::clearCache();
        $table = $this->quotedGroupsTable();
        $sql = "UPDATE {$table} SET `special_access` = 3 WHERE `id` = :id";
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);

        return $stmt->execute();
    }

    /**
     * Load assigned tax rate items for a group.
     *
     * @return TaxGroupItem[]
     */
    private function loadGroupItems(int $groupId): array
    {
        $table = $this->quotedItemsTable();
        $sql = "SELECT `id`, `tax_group_id`, `tax_rate_id`, `sequence_order`, `is_compound`
                FROM {$table}
                WHERE `tax_group_id` = :group_id
                ORDER BY `sequence_order` ASC";

        $stmt = $this->getPdo()->prepare($sql);
        $stmt->bindValue(self::PARAM_GROUP_ID, $groupId, PDO::PARAM_INT);
        $stmt->execute();

        $items = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rate = $this->taxRateRepo->findById((int) $row['tax_rate_id']);
            $items[] = new TaxGroupItem(
                id: (int) $row['id'],
                taxGroupId: (int) $row['tax_group_id'],
                taxRateId: (int) $row['tax_rate_id'],
                sequenceOrder: (int) $row['sequence_order'],
                isCompound: (bool) $row['is_compound'],
                taxRate: $rate,
            );
        }

        return $items;
    }

    /**
     * Save items for a given group.
     *
     * @param TaxGroupItem[] $items
     */
    private function saveGroupItems(int $groupId, array $items): void
    {
        $table = $this->quotedItemsTable();
        $del = $this->getPdo()->prepare("DELETE FROM {$table} WHERE `tax_group_id` = :group_id");
        $del->bindValue(self::PARAM_GROUP_ID, $groupId, PDO::PARAM_INT);
        $del->execute();

        if (empty($items)) {
            return;
        }

        $ins = $this->getPdo()->prepare(
            "INSERT INTO {$table} (`tax_group_id`, `tax_rate_id`, `sequence_order`, `is_compound`)
             VALUES (:group_id, :rate_id, :seq, :compound)"
        );

        foreach ($items as $idx => $item) {
            $ins->bindValue(self::PARAM_GROUP_ID, $groupId, PDO::PARAM_INT);
            $ins->bindValue(':rate_id', $item->taxRateId, PDO::PARAM_INT);
            $ins->bindValue(':seq', $item->sequenceOrder ?: ($idx + 1), PDO::PARAM_INT);
            $ins->bindValue(':compound', $item->isCompound ? 1 : 0, PDO::PARAM_INT);
            $ins->execute();
        }
    }

    private function quotedGroupsTable(): string
    {
        return SqlIdentifierValidator::quote($this->tablePrefix . 'mod_tax_groups_records');
    }

    private function quotedItemsTable(): string
    {
        return SqlIdentifierValidator::quote($this->tablePrefix . 'mod_tax_group_items');
    }
}
