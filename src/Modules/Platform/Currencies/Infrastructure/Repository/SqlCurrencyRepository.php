<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Currencies\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Repository\TenantAwareRepositoryTrait;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Currencies\Domain\Model\Currency;
use App\Modules\Currencies\Domain\Repository\CurrencyRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL implementation of CurrencyRepositoryInterface supporting 4-tier tables (`p_`, `h_`, `c_`, `s_`).
 */
final class SqlCurrencyRepository implements CurrencyRepositoryInterface, ResettableCacheInterface
{
    use TenantAwareRepositoryTrait;

    /** @var array<string, list<Currency>> */
    private static array $allCache = [];
    /** @var array<string, list<Currency>> */
    private static array $activeCache = [];
    /** @var array<string, Currency> */
    private static array $cacheById = [];
    /** @var array<string, Currency> */
    private static array $cacheByCode = [];

    private readonly string $tablePrefix;

    public function __construct(
        protected readonly ?PDO $pdo,
        ?string $tablePrefix = null,
        protected readonly ?InstanceContextManagerInterface $instanceManager = null,
        protected readonly ?PDO $userPdo = null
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
        if ($this->pdo === null) {
            return [];
        }
        $table = $this->getTableName();
        if (isset(self::$allCache[$table])) {
            return self::$allCache[$table];
        }
        $cols = $this->buildSelectColumns($table);
        $where = $this->specialAccessClause($table, ' WHERE ');
        $stmt = $this->getPdo()->query(
            "SELECT {$cols} FROM `{$table}`{$where} ORDER BY `is_base` DESC, `sort_order` ASC, `code` ASC"
        );
        $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);

        return self::$allCache[$table] = array_map(fn(array $r): Currency => $this->mapRowToEntity($r), $rows);
    }

    public function findActive(): array
    {
        if ($this->pdo === null) {
            return [];
        }
        $table = $this->getTableName();
        if (isset(self::$activeCache[$table])) {
            return self::$activeCache[$table];
        }
        $cols = $this->buildSelectColumns($table);
        $access = $this->specialAccessClause($table);
        $stmt = $this->getPdo()->query(
            "SELECT {$cols} FROM `{$table}` WHERE `is_active` = 1{$access} "
            . 'ORDER BY `is_base` DESC, `sort_order` ASC, `code` ASC'
        );
        $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);

        return self::$activeCache[$table] = array_map(fn(array $r): Currency => $this->mapRowToEntity($r), $rows);
    }

    public function findByCode(string $code): ?Currency
    {
        if ($this->pdo === null) {
            return null;
        }
        $table = $this->getTableName();
        $normalizedCode = strtoupper(trim($code));
        $cacheKey = $table . ':' . $normalizedCode;
        if (isset(self::$cacheByCode[$cacheKey])) {
            return self::$cacheByCode[$cacheKey];
        }
        $cols = $this->buildSelectColumns($table);
        $access = $this->specialAccessClause($table);
        $stmt = $this->getPdo()->prepare("SELECT {$cols} FROM `{$table}` WHERE `code` = :code{$access} LIMIT 1");
        $stmt->execute(['code' => $normalizedCode]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->cacheEntity($table, $this->mapRowToEntity($row)) : null;
    }

    public function findById(int $id): ?Currency
    {
        if ($this->pdo === null) {
            return null;
        }
        $table = $this->getTableName();
        $cacheKey = $table . ':' . $id;
        if (isset(self::$cacheById[$cacheKey])) {
            return self::$cacheById[$cacheKey];
        }
        $cols = $this->buildSelectColumns($table);
        $access = $this->specialAccessClause($table);
        $stmt = $this->getPdo()->prepare("SELECT {$cols} FROM `{$table}` WHERE `id` = :id{$access} LIMIT 1");
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->cacheEntity($table, $this->mapRowToEntity($row)) : null;
    }

    private function cacheEntity(string $table, Currency $currency): Currency
    {
        self::$cacheByCode[$table . ':' . strtoupper($currency->getCode())] = $currency;
        if ($currency->getId() !== null) {
            self::$cacheById[$table . ':' . $currency->getId()] = $currency;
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
            SqlCurrencyRateHistoryGateway::syncCurrencyPicklistOption($this->getPdo(), $this->tablePrefix, $currency);
            return;
        }

        $params['id'] = $currency->getId();
        $sql = "UPDATE `{$table}` SET `code` = :code, `name` = :name, `symbol` = :symbol, "
            . "`exchange_rate` = :rate, `{$rateCol}` = :tbl, `effective_date` = :dt, "
            . '`is_base` = :base, `is_active` = :act, `sort_order` = :sort WHERE `id` = :id';
        $this->getPdo()->prepare($sql)->execute($params);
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
            'code' => strtoupper(trim($code)),
            'rate' => round($exchangeRate, 8),
            'tbl'  => $tableNo,
            'dt'   => $effectiveDate,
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

        $conn = $this->getPdo();
        $table = $this->getTableName();
        $rateCol = SqlCurrencyRateHistoryGateway::resolveRateTableColumn($conn, $table);
        $pivotRate = $target->getExchangeRate() > 0.0 ? $target->getExchangeRate() : 1.0;
        $all = $this->findAll();

        $startedTx = !$conn->inTransaction();
        if ($startedTx) {
            $conn->beginTransaction();
        }
        try {
            $conn->prepare("UPDATE `{$table}` SET `is_base` = 0 WHERE `code` <> :code")
                ->execute(['code' => $normalized]);
            foreach ($all as $other) {
                if (strtoupper($other->getCode()) === $normalized) {
                    continue;
                }
                $rebased = round(max(0.00000001, $other->getExchangeRate() / $pivotRate), 8);
                $conn->prepare("UPDATE `{$table}` SET `exchange_rate` = :rate WHERE `code` = :code")
                    ->execute(['rate' => $rebased, 'code' => $other->getCode()]);
            }
            $conn->prepare(
                "UPDATE `{$table}` SET `is_base` = 1, `is_active` = 1, "
                . "`exchange_rate` = 1.00000000, `{$rateCol}` = 'BASE' WHERE `code` = :code"
            )->execute(['code' => $normalized]);
            if ($startedTx) {
                $conn->commit();
            }
        } catch (Exception $e) {
            if ($startedTx && $conn->inTransaction()) {
                $conn->rollBack();
            }
            throw $e;
        }

        self::clearCache();
        SqlCurrencyRateHistoryGateway::syncDefaultCurrencySetting($conn, $this->tablePrefix, $normalized);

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
        if ($this->pdo === null) {
            return false;
        }
        self::clearCache();
        $stmt = $this->getPdo()->prepare("DELETE FROM `{$this->getTableName()}` WHERE `id` = :id AND `is_base` = 0");
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    public function deleteByCode(string $code): bool
    {
        if ($this->pdo === null) {
            return false;
        }
        self::clearCache();
        $stmt = $this->getPdo()->prepare(
            "DELETE FROM `{$this->getTableName()}` WHERE `code` = :code AND `is_base` = 0"
        );
        $stmt->execute(['code' => strtoupper(trim($code))]);

        return $stmt->rowCount() > 0;
    }

    public function recordRateHistory(
        string $code,
        float $exchangeRate,
        string $tableNo,
        string $effectiveDate,
        string $source = 'MANUAL'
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
