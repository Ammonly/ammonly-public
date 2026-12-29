<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Repository\CompanyScopedRepositoryTrait;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxGroup;
use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxGroupItem;
use App\Modules\Panel\Finance\Taxes\Domain\Repository\TaxGroupRepositoryInterface;
use App\Modules\Panel\Finance\Taxes\Domain\Repository\TaxRateRepositoryInterface;
use PDO;

/**
 * SQL/PDO repository for managing TaxGroup aggregates with bounded LRU and epoch-invalidated APCu caching.
 */
final class SqlTaxGroupRepository implements TaxGroupRepositoryInterface, ResettableCacheInterface
{
    use CompanyScopedRepositoryTrait;

    private const string PARAM_GROUP_ID = ':group_id';
    private const int MAX_CACHE_ENTRIES = 128;
    private const int APCU_TTL_SECONDS = 300;
    private const string APCU_EPOCH_KEY = 'ammonly_tax_groups_epoch_v1';

    /** @var array<string, TaxGroup> */
    private static array $cacheById = [];
    /** @var array<string, TaxGroup> */
    private static array $cacheByCode = [];
    /** @var array<string, list<TaxGroup>> */
    private static array $cacheAll = [];
    private static int $localEpoch = 1;

    private readonly string $tablePrefix;

    public function __construct(
        protected readonly PDO $pdo,
        private readonly TaxRateRepositoryInterface $taxRateRepo,
        ?string $tablePrefix = null,
        protected readonly ?InstanceContextManagerInterface $instanceManager = null,
        protected readonly ?PDO $userPdo = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public static function clearCache(): void
    {
        self::$cacheById = [];
        self::$cacheByCode = [];
        self::$cacheAll = [];
        ++self::$localEpoch;
        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_store')) {
            $raw = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
            $cur = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;
            apcu_store(self::APCU_EPOCH_KEY, $cur + 1, 86400);
        }
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    private function scopeSeed(): string
    {
        return self::$localEpoch . ':' . spl_object_id($this->getPdo()) . ':' . $this->tablePrefix;
    }

    private function resolveApcuKey(string $suffix): ?string
    {
        if (PHP_SAPI === 'cli' || !function_exists('apcu_enabled') || !apcu_enabled()) {
            return null;
        }
        $driver = (string) $this->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver !== 'mysql') {
            return null;
        }
        $raw = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
        $epoch = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;

        return "ammonly_tax_grp_v1:{$driver}:{$this->tablePrefix}:{$epoch}:{$suffix}";
    }

    public function findById(int $id): ?TaxGroup
    {
        $cached = BoundedLruMap::get(self::$cacheById, $this->scopeSeed() . ':' . $id);
        if ($cached instanceof TaxGroup) {
            return $cached;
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

        return is_array($row) ? $this->storeInCache($this->hydrateGroup($row)) : null;
    }

    public function findByCode(string $code): ?TaxGroup
    {
        $cached = BoundedLruMap::get(self::$cacheByCode, $this->scopeSeed() . ':' . $code);
        if ($cached instanceof TaxGroup) {
            return $cached;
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

        return is_array($row) ? $this->storeInCache($this->hydrateGroup($row)) : null;
    }

    public function findAll(array $filters = []): array
    {
        if ($filters === []) {
            $cached = $this->readCachedAllGroups();
            if ($cached !== null) {
                return $cached;
            }
        }

        $groups = $this->queryGroupsFromDatabase($filters);
        if ($filters === []) {
            $this->writeCachedAllGroups($groups);
        }

        return $groups;
    }

    /** @return list<TaxGroup>|null */
    private function readCachedAllGroups(): ?array
    {
        $seed = $this->scopeSeed();
        $cached = BoundedLruMap::get(self::$cacheAll, $seed);
        if (is_array($cached)) {
            return $cached;
        }
        $apcuKey = $this->resolveApcuKey('all');
        $hit = false;
        $apcuVal = ($apcuKey !== null && function_exists('apcu_fetch')) ? apcu_fetch($apcuKey, $hit) : null;
        if ($hit && is_array($apcuVal)) {
            /** @var list<TaxGroup> $apcuVal */
            BoundedLruMap::put(self::$cacheAll, $seed, $apcuVal, self::MAX_CACHE_ENTRIES, self::class);

            return $apcuVal;
        }

        return null;
    }

    /** @param list<TaxGroup> $groups */
    private function writeCachedAllGroups(array $groups): void
    {
        BoundedLruMap::put(self::$cacheAll, $this->scopeSeed(), $groups, self::MAX_CACHE_ENTRIES, self::class);
        $apcuKey = $this->resolveApcuKey('all');
        if ($apcuKey !== null && function_exists('apcu_store')) {
            apcu_store($apcuKey, $groups, self::APCU_TTL_SECONDS);
        }
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<TaxGroup>
     */
    private function queryGroupsFromDatabase(array $filters): array
    {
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
            if (is_array($row)) {
                $groups[] = $this->hydrateGroup($row);
            }
        }

        return $groups;
    }

    /** @param array<string, mixed> $row */
    private function hydrateGroup(array $row): TaxGroup
    {
        return new TaxGroup(
            id: (int) $row['id'],
            groupCode: (string) $row['group_code'],
            groupName: (string) $row['group_name'],
            description: $row['description'] !== null ? (string) $row['description'] : null,
            isActive: (bool) $row['is_active'],
            items: $this->loadGroupItems((int) $row['id']),
            owner: (int) ($row['owner'] ?? 1),
            createdAt: isset($row['created_at']) ? (string) $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) ? (string) $row['updated_at'] : null,
        );
    }

    private function storeInCache(TaxGroup $group): TaxGroup
    {
        $seed = $this->scopeSeed();
        if ($group->id !== null) {
            BoundedLruMap::put(
                self::$cacheById, $seed . ':' . $group->id, $group, self::MAX_CACHE_ENTRIES, self::class
            );
        }
        BoundedLruMap::put(
            self::$cacheByCode, $seed . ':' . $group->groupCode, $group, self::MAX_CACHE_ENTRIES, self::class
        );

        return $group;
    }

    public function save(TaxGroup $taxGroup): TaxGroup
    {
        self::clearCache();
        $table = $this->quotedGroupsTable();

        if ($taxGroup->id !== null && $taxGroup->id > 0) {
            $sql = "UPDATE {$table} SET
                        `group_code` = :group_code, `group_name` = :group_name, `description` = :description,
                        `is_active` = :is_active, `owner` = :owner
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

    public function delete(int $id): bool
    {
        self::clearCache();
        $table = $this->quotedGroupsTable();
        $stmt = $this->getPdo()->prepare("UPDATE {$table} SET `special_access` = 3 WHERE `id` = :id");
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);

        return $stmt->execute();
    }

    /** @return TaxGroupItem[] */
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

    /** @param TaxGroupItem[] $items */
    private function saveGroupItems(int $groupId, array $items): void
    {
        $table = $this->quotedItemsTable();
        $del = $this->getPdo()->prepare("DELETE FROM {$table} WHERE `tax_group_id` = :group_id");
        $del->bindValue(self::PARAM_GROUP_ID, $groupId, PDO::PARAM_INT);
        $del->execute();

        if ($items === []) {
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
