<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Currencies\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use PDO;
use App\Core\Database\Repository\CompanyScopedRepositoryTrait;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Finance\Currencies\Domain\Model\Currency;
use App\Modules\Panel\Finance\Currencies\Domain\Repository\CurrencyRepositoryInterface;

/**
 * SQL implementation of CurrencyRepositoryInterface with bounded LRU and epoch-invalidated APCu caching.
 */
final class SqlCurrencyRepository implements CurrencyRepositoryInterface, ResettableCacheInterface
{
    use CompanyScopedRepositoryTrait;

    private const int MAX_CACHE_ENTRIES = 128;
    private const int APCU_TTL_SECONDS = 300;
    private const string APCU_EPOCH_KEY = 'ammonly_currencies_epoch_v1';

    /** @var array<int|string, list<Currency>> */
    private static array $allCache = [];
    /** @var array<int|string, list<Currency>> */
    private static array $activeCache = [];
    /** @var array<int|string, Currency> */
    private static array $cacheById = [];
    /** @var array<int|string, Currency> */
    private static array $cacheByCode = [];
    private static int $localEpoch = 1;

    private readonly string $tablePrefix;

    public function __construct(
        protected readonly ?PDO $pdo,
        ?string $tablePrefix = null,
        protected readonly ?InstanceContextManagerInterface $instanceManager = null,
        protected readonly ?PDO $userPdo = null,
    ) {
        $rawPrefix = $tablePrefix ?? (new TierPrefixResolver(pdo: $pdo))->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($rawPrefix);
    }

    public static function clearCache(): void
    {
        self::$allCache = [];
        self::$activeCache = [];
        self::$cacheById = [];
        self::$cacheByCode = [];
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

    public function getTablePrefix(): string
    {
        return $this->tablePrefix;
    }

    public function getUnderlyingPdo(): ?PDO
    {
        return $this->pdo;
    }

    private function getTableName(): string
    {
        return $this->tablePrefix . 'mod_currencies_records';
    }

    private function scopeSeed(): string
    {
        $pdoId = $this->pdo !== null ? (string) spl_object_id($this->getPdo()) : 'nopdo';

        return self::$localEpoch . ':' . $pdoId . ':' . $this->getTableName();
    }

    private function resolveApcuKey(string $suffix): ?string
    {
        if ($this->pdo === null || PHP_SAPI === 'cli' || !function_exists('apcu_enabled') || !apcu_enabled()) {
            return null;
        }
        $driver = (string) $this->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver !== 'mysql') {
            return null;
        }
        $raw = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
        $epoch = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;

        return "ammonly_curr_v1:{$driver}:{$this->tablePrefix}:{$epoch}:{$suffix}";
    }

    /**
     * @param array<int|string, list<Currency>> $bucket
     * @param callable(): list<Currency>        $loader
     * @return list<Currency>
     */
    private function rememberCurrencyList(array &$bucket, string $apcuSuffix, callable $loader): array
    {
        $seed = $this->scopeSeed();
        $cached = BoundedLruMap::get($bucket, $seed);
        if (is_array($cached)) {
            return $cached;
        }
        $apcuKey = $this->resolveApcuKey($apcuSuffix);
        $hit = false;
        $apcuVal = ($apcuKey !== null && function_exists('apcu_fetch')) ? apcu_fetch($apcuKey, $hit) : null;
        if ($hit && is_array($apcuVal)) {
            /** @var list<Currency> $list */
            $list = array_values($apcuVal);
        } else {
            $list = $loader();
        }
        BoundedLruMap::put($bucket, $seed, $list, self::MAX_CACHE_ENTRIES, self::class);
        if (!$hit && $apcuKey !== null && function_exists('apcu_store')) {
            apcu_store($apcuKey, $list, self::APCU_TTL_SECONDS);
        }

        return $list;
    }

    private function buildSelectColumns(string $table): string
    {
        $rateCol = SqlCurrencyRateHistoryGateway::resolveRateTableColumn(
            $this->pdo !== null ? $this->getPdo() : null,
            $table
        );
        $alias = $rateCol === 'rate_table_no' ? '`rate_table_no`' : "`{$rateCol}` AS `rate_table_no`";

        return "`id`, `code`, `name`, `symbol`, `exchange_rate`, {$alias}, "
            . '`effective_date`, `is_base`, `is_active`, `sort_order`';
    }

    private function specialAccessClause(string $table, string $prefix = ' AND '): string
    {
        if ($this->pdo === null) {
            return '';
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->getPdo(), $table);

        return isset($cols['special_access']) ? "{$prefix}`special_access` = 1" : '';
    }

    public function findAll(): array
    {
        return $this->pdo === null ? [] : $this->rememberCurrencyList(self::$allCache, 'all', function (): array {
            return $this->queryCurrencyRows(false);
        });
    }

    public function findActive(): array
    {
        return $this->pdo === null ? [] : $this->rememberCurrencyList(self::$activeCache, 'active', function (): array {
            return $this->queryCurrencyRows(true);
        });
    }

    /** @return list<Currency> */
    private function queryCurrencyRows(bool $onlyActive): array
    {
        $table = $this->getTableName();
        $cols = $this->buildSelectColumns($table);
        $where = $onlyActive
            ? ' WHERE `is_active` = 1' . $this->specialAccessClause($table)
            : $this->specialAccessClause($table, ' WHERE ');
        $stmt = $this->getPdo()->query(
            "SELECT {$cols} FROM `{$table}`{$where} ORDER BY `is_base` DESC, `sort_order` ASC, `code` ASC"
        );
        $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_values(array_map(fn(array $r): Currency => $this->mapRowToEntity($r), $rows));
    }

    public function findByCode(string $code): ?Currency
    {
        $normalized = strtoupper(trim($code));

        return $this->findSingleCached(self::$cacheByCode, 'code', $normalized);
    }

    public function findById(int $id): ?Currency
    {
        return $this->findSingleCached(self::$cacheById, 'id', $id);
    }

    /** @param array<int|string, Currency> $bucket */
    private function findSingleCached(array &$bucket, string $column, int|string $value): ?Currency
    {
        if ($this->pdo === null) {
            return null;
        }
        $cached = BoundedLruMap::get($bucket, $this->scopeSeed() . ':' . $value);
        if ($cached instanceof Currency) {
            return $cached;
        }
        $table = $this->getTableName();
        $cols = $this->buildSelectColumns($table);
        $access = $this->specialAccessClause($table);
        $stmt = $this->getPdo()->prepare("SELECT {$cols} FROM `{$table}` WHERE `{$column}` = :val{$access} LIMIT 1");
        $stmt->execute(['val' => $value]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->cacheEntity($this->mapRowToEntity($row)) : null;
    }

    private function cacheEntity(Currency $currency): Currency
    {
        $seed = $this->scopeSeed();
        BoundedLruMap::put(
            self::$cacheByCode, $seed . ':' . strtoupper($currency->getCode()),
            $currency, self::MAX_CACHE_ENTRIES, self::class
        );
        if ($currency->getId() !== null) {
            BoundedLruMap::put(
                self::$cacheById, $seed . ':' . $currency->getId(),
                $currency, self::MAX_CACHE_ENTRIES, self::class
            );
        }

        return $currency;
    }

    public function save(Currency $currency): void
    {
        if ($this->pdo === null) {
            return;
        }
        self::clearCache();
        $table = $this->getTableName();
        $rateCol = SqlCurrencyRateHistoryGateway::resolveRateTableColumn($this->getPdo(), $table);
        $params = [
            'code' => $currency->getCode(), 'name' => $currency->getName(), 'symbol' => $currency->getSymbol(),
            'rate' => $currency->getExchangeRate(), 'tbl' => $currency->getRateTableNo(),
            'dt' => $currency->getEffectiveDate(), 'base' => $currency->isBase() ? 1 : 0,
            'act' => $currency->isActive() ? 1 : 0, 'sort' => $currency->getSortOrder(),
        ];

        if ($currency->getId() === null) {
            $sql = "INSERT INTO `{$table}` (`code`, `name`, `symbol`, `exchange_rate`, "
                . "`{$rateCol}`, `effective_date`, `is_base`, `is_active`, `sort_order`) "
                . 'VALUES (:code, :name, :symbol, :rate, :tbl, :dt, :base, :act, :sort)';
            $this->getPdo()->prepare($sql)->execute($params);
            $currency->setId((int) $this->getPdo()->lastInsertId());
        } else {
            $params['id'] = $currency->getId();
            $sql = "UPDATE `{$table}` SET `code` = :code, `name` = :name, `symbol` = :symbol, "
                . "`exchange_rate` = :rate, `{$rateCol}` = :tbl, `effective_date` = :dt, "
                . '`is_base` = :base, `is_active` = :act, `sort_order` = :sort WHERE `id` = :id';
            $this->getPdo()->prepare($sql)->execute($params);
        }
        SqlCurrencyRateHistoryGateway::syncCurrencyPicklistOption($this->getPdo(), $this->tablePrefix, $currency);
    }

    public function updateRate(string $code, float $exchangeRate, ?string $tableNo, ?string $effectiveDate): void
    {
        if ($this->pdo === null) {
            return;
        }
        self::clearCache();
        $table = $this->getTableName();
        $rateCol = SqlCurrencyRateHistoryGateway::resolveRateTableColumn($this->getPdo(), $table);
        $sql = "UPDATE `{$table}` SET `exchange_rate` = :rate, `{$rateCol}` = :tbl, `effective_date` = :dt "
            . 'WHERE `code` = :code AND `is_base` = 0';
        $this->getPdo()->prepare($sql)->execute([
            'code' => strtoupper(trim($code)), 'rate' => round($exchangeRate, 8),
            'tbl' => $tableNo, 'dt' => $effectiveDate,
        ]);
    }

    public function setBaseCurrency(string $code): ?Currency
    {
        $normalized = strtoupper(trim($code));
        $target = $this->pdo !== null ? $this->findByCode($normalized) : null;
        if ($target === null) {
            return null;
        }
        if ($target->isBase()) {
            SqlCurrencyRateHistoryGateway::syncDefaultCurrencySetting($this->getPdo(), $this->tablePrefix, $normalized);

            return $target;
        }

        $pivotRate = $target->getExchangeRate() > 0.0 ? $target->getExchangeRate() : 1.0;
        SqlCurrencyRateHistoryGateway::executeBaseCurrencyPivot(
            $this->getPdo(),
            $this->tablePrefix,
            $this->getTableName(),
            $normalized,
            $pivotRate,
            $this->findAll()
        );
        self::clearCache();

        return $this->findByCode($normalized);
    }

    public function updateStatus(string $code, bool $isActive): ?Currency
    {
        if ($this->pdo === null) {
            return null;
        }
        $normalized = strtoupper(trim($code));
        $existing = $this->findByCode($normalized);
        if ($existing === null || ($existing->isBase() && !$isActive)) {
            return null;
        }
        self::clearCache();
        $table = $this->getTableName();
        $this->getPdo()->prepare("UPDATE `{$table}` SET `is_active` = :act WHERE `code` = :code")
            ->execute(['act' => $isActive ? 1 : 0, 'code' => $normalized]);
        $updated = $this->findByCode($normalized);
        if ($updated !== null) {
            SqlCurrencyRateHistoryGateway::syncCurrencyPicklistOption($this->getPdo(), $this->tablePrefix, $updated);
        }

        return $updated;
    }

    public function delete(int $id): bool
    {
        return $this->executeNonBaseDelete('id', $id);
    }

    public function deleteByCode(string $code): bool
    {
        return $this->executeNonBaseDelete('code', strtoupper(trim($code)));
    }

    private function executeNonBaseDelete(string $column, int|string $value): bool
    {
        if ($this->pdo === null) {
            return false;
        }
        self::clearCache();
        $table = $this->getTableName();
        $stmt = $this->getPdo()->prepare("DELETE FROM `{$table}` WHERE `{$column}` = :val AND `is_base` = 0");
        $stmt->execute(['val' => $value]);

        return $stmt->rowCount() > 0;
    }

    public function recordRateHistory(
        string $code, float $exchangeRate, string $tableNo, string $effectiveDate, string $source = 'MANUAL'
    ): void {
        if ($this->pdo !== null) {
            SqlCurrencyRateHistoryGateway::recordRateHistory(
                $this->getPdo(), $this->tablePrefix, $code, $exchangeRate, $tableNo, $effectiveDate, $source
            );
        }
    }

    public function getRateHistory(string $code, int $limit = 30): array
    {
        return $this->pdo !== null
            ? SqlCurrencyRateHistoryGateway::fetchHistoryRows($this->getPdo(), $this->tablePrefix, $code, $limit)
            : [];
    }

    public function getAllRateHistory(int $limit = 50): array
    {
        return $this->pdo !== null
            ? SqlCurrencyRateHistoryGateway::fetchHistoryRows($this->getPdo(), $this->tablePrefix, null, $limit)
            : [];
    }

    /** @param array<string, mixed> $row */
    private function mapRowToEntity(array $row): Currency
    {
        $rawTable = $row['rate_table_no'] ?? $row['nbp_table_no'] ?? null;

        return new Currency(
            id: (int) $row['id'], code: (string) $row['code'], name: (string) $row['name'],
            symbol: (string) $row['symbol'], exchangeRate: (float) $row['exchange_rate'],
            rateTableNo: $rawTable !== null ? (string) $rawTable : null,
            effectiveDate: isset($row['effective_date']) ? (string) $row['effective_date'] : null,
            isBase: (bool) $row['is_base'], isActive: (bool) $row['is_active'], sortOrder: (int) $row['sort_order']
        );
    }
}
