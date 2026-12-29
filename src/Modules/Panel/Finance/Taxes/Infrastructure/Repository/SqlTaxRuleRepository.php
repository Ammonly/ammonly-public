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
use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxRule;
use App\Modules\Panel\Finance\Taxes\Domain\Repository\TaxRateRepositoryInterface;
use App\Modules\Panel\Finance\Taxes\Domain\Repository\TaxRuleRepositoryInterface;
use PDO;

/**
 * SQL/PDO repository for managing TaxRule entities with bounded LRU and epoch-invalidated APCu caching.
 */
final class SqlTaxRuleRepository implements TaxRuleRepositoryInterface, ResettableCacheInterface
{
    use CompanyScopedRepositoryTrait;

    private const int MAX_CACHE_ENTRIES = 128;
    private const int APCU_TTL_SECONDS = 300;
    private const string APCU_EPOCH_KEY = 'ammonly_tax_rules_epoch_v1';

    /** @var array<string, TaxRule> */
    private static array $cacheById = [];
    /** @var array<string, list<TaxRule>> */
    private static array $cacheList = [];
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
        self::$cacheList = [];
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

        return "ammonly_tax_rule_v1:{$driver}:{$this->tablePrefix}:{$epoch}:{$suffix}";
    }

    public function findById(int $id): ?TaxRule
    {
        $cacheKey = $this->scopeSeed() . ':' . $id;
        $cached = BoundedLruMap::get(self::$cacheById, $cacheKey);
        if ($cached instanceof TaxRule) {
            return $cached;
        }

        $table = $this->quotedTable();
        $sql = "SELECT `id`, `rule_name`, `priority`, `customer_type`, `geo_zone`, `item_type`,
                       `target_tax_rate_id`, `is_active`, `owner`, `created_at`, `updated_at`
                FROM {$table}
                WHERE `id` = :id AND `special_access` != 3
                LIMIT 1";
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        $rule = $this->mapRowToEntity($row);
        BoundedLruMap::put(self::$cacheById, $cacheKey, $rule, self::MAX_CACHE_ENTRIES, self::class);

        return $rule;
    }

    public function findAllActive(): array
    {
        return $this->findAll(['is_active' => 1]);
    }

    public function findAll(array $filters = []): array
    {
        $cacheSuffix = $this->resolveFilterCacheSuffix($filters);
        if ($cacheSuffix !== null) {
            $cached = $this->readCachedRuleList($cacheSuffix);
            if ($cached !== null) {
                return $cached;
            }
        }

        $rules = $this->queryRulesFromDatabase($filters);
        if ($cacheSuffix !== null) {
            $this->writeCachedRuleList($cacheSuffix, $rules);
        }

        return $rules;
    }

    /** @param array<string, mixed> $filters */
    private function resolveFilterCacheSuffix(array $filters): ?string
    {
        if ($filters === []) {
            return 'all';
        }
        if (count($filters) === 1 && isset($filters['is_active'])) {
            return 'act_' . (int) $filters['is_active'];
        }

        return null;
    }

    /** @return list<TaxRule>|null */
    private function readCachedRuleList(string $suffix): ?array
    {
        $listKey = $this->scopeSeed() . ':' . $suffix;
        $cached = BoundedLruMap::get(self::$cacheList, $listKey);
        if (is_array($cached)) {
            return $cached;
        }
        $apcuKey = $this->resolveApcuKey($suffix);
        $hit = false;
        $apcuVal = ($apcuKey !== null && function_exists('apcu_fetch')) ? apcu_fetch($apcuKey, $hit) : null;
        if ($hit && is_array($apcuVal)) {
            /** @var list<TaxRule> $apcuVal */
            BoundedLruMap::put(self::$cacheList, $listKey, $apcuVal, self::MAX_CACHE_ENTRIES, self::class);

            return $apcuVal;
        }

        return null;
    }

    /** @param list<TaxRule> $rules */
    private function writeCachedRuleList(string $suffix, array $rules): void
    {
        $listKey = $this->scopeSeed() . ':' . $suffix;
        BoundedLruMap::put(self::$cacheList, $listKey, $rules, self::MAX_CACHE_ENTRIES, self::class);
        $apcuKey = $this->resolveApcuKey($suffix);
        if ($apcuKey !== null && function_exists('apcu_store')) {
            apcu_store($apcuKey, $rules, self::APCU_TTL_SECONDS);
        }
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<TaxRule>
     */
    private function queryRulesFromDatabase(array $filters): array
    {
        $table = $this->quotedTable();
        $where = [!empty($filters['is_active']) ? '`special_access` = 1' : '`special_access` != 3'];
        $params = [];
        if (isset($filters['is_active'])) {
            $where[] = '`is_active` = :is_active';
            $params[':is_active'] = (int) $filters['is_active'];
        }

        $whereSql = implode(' AND ', $where);
        $sql = "SELECT `id`, `rule_name`, `priority`, `customer_type`, `geo_zone`, `item_type`,
                       `target_tax_rate_id`, `is_active`, `owner`, `created_at`, `updated_at`
                FROM {$table}
                WHERE {$whereSql}
                ORDER BY `priority` ASC, `id` ASC";
        $stmt = $this->getPdo()->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->execute();

        $rules = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (is_array($row)) {
                $rules[] = $this->mapRowToEntity($row);
            }
        }

        return $rules;
    }

    public function save(TaxRule $taxRule): TaxRule
    {
        self::clearCache();
        $table = $this->quotedTable();

        if ($taxRule->id !== null && $taxRule->id > 0) {
            $sql = "UPDATE {$table} SET
                        `rule_name` = :rule_name, `priority` = :priority, `customer_type` = :customer_type,
                        `geo_zone` = :geo_zone, `item_type` = :item_type, `target_tax_rate_id` = :target_tax_rate_id,
                        `is_active` = :is_active, `owner` = :owner
                    WHERE `id` = :id";
            $stmt = $this->getPdo()->prepare($sql);
            $stmt->bindValue(':id', $taxRule->id, PDO::PARAM_INT);
        } else {
            $sql = "INSERT INTO {$table} (
                        `rule_name`, `priority`, `customer_type`, `geo_zone`, `item_type`,
                        `target_tax_rate_id`, `is_active`, `owner`
                    ) VALUES (
                        :rule_name, :priority, :customer_type, :geo_zone, :item_type,
                        :target_tax_rate_id, :is_active, :owner
                    )";
            $stmt = $this->getPdo()->prepare($sql);
        }

        $stmt->bindValue(':rule_name', $taxRule->ruleName, PDO::PARAM_STR);
        $stmt->bindValue(':priority', $taxRule->priority, PDO::PARAM_INT);
        $stmt->bindValue(':customer_type', $taxRule->customerType, PDO::PARAM_STR);
        $stmt->bindValue(':geo_zone', $taxRule->geoZone, PDO::PARAM_STR);
        $stmt->bindValue(':item_type', $taxRule->itemType, PDO::PARAM_STR);
        $stmt->bindValue(':target_tax_rate_id', $taxRule->targetTaxRateId, PDO::PARAM_INT);
        $stmt->bindValue(':is_active', $taxRule->isActive ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':owner', $taxRule->owner, PDO::PARAM_INT);
        $stmt->execute();

        if ($taxRule->id === null || $taxRule->id <= 0) {
            $taxRule->id = (int) $this->getPdo()->lastInsertId();
        }

        return $taxRule;
    }

    public function delete(int $id): bool
    {
        self::clearCache();
        $table = $this->quotedTable();
        $stmt = $this->getPdo()->prepare("UPDATE {$table} SET `special_access` = 3 WHERE `id` = :id");
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);

        return $stmt->execute();
    }

    /** @param array<string, mixed> $row */
    private function mapRowToEntity(array $row): TaxRule
    {
        $rate = $this->taxRateRepo->findById((int) $row['target_tax_rate_id']);

        return new TaxRule(
            id: (int) $row['id'],
            ruleName: (string) $row['rule_name'],
            priority: (int) $row['priority'],
            customerType: (string) $row['customer_type'],
            geoZone: (string) $row['geo_zone'],
            itemType: (string) $row['item_type'],
            targetTaxRateId: (int) $row['target_tax_rate_id'],
            isActive: (bool) $row['is_active'],
            targetTaxRate: $rate,
            owner: (int) ($row['owner'] ?? 1),
            createdAt: isset($row['created_at']) ? (string) $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) ? (string) $row['updated_at'] : null,
        );
    }

    private function quotedTable(): string
    {
        return SqlIdentifierValidator::quote($this->tablePrefix . 'mod_tax_rules_records');
    }
}
