<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Currencies\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Database\Repository\TenantAwareRepositoryTrait;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Currencies\Domain\Model\Currency;
use App\Modules\Currencies\Domain\Repository\CurrencyRepositoryInterface;
use PDO;

/**
 * SQL implementation of CurrencyRepositoryInterface.
 */
final class SqlCurrencyRepository implements CurrencyRepositoryInterface, ResettableCacheInterface
{
    use TenantAwareRepositoryTrait;

    private const string COLUMNS = '`id`, `code`, `name`, `symbol`, `exchange_rate`, '
        . '`nbp_table_no`, `effective_date`, `is_base`, `is_active`, `sort_order`';

    /** @var array<string, array<int, Currency>> */
    private static array $allCache = [];
    /** @var array<string, array<int, Currency>> */
    private static array $activeCache = [];
    /** @var array<string, Currency> */
    private static array $cacheById = [];
    /** @var array<string, Currency> */
    private static array $cacheByCode = [];

    private readonly string $tablePrefix;

    public function __construct(
        protected readonly PDO $pdo,
        ?string $tablePrefix = null,
        protected readonly ?InstanceContextManagerInterface $instanceManager = null,
        protected readonly ?PDO $userPdo = null
    ) {
        $rawPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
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

    private function getTableName(): string
    {
        return $this->tablePrefix . 'mod_currencies_records';
    }

    public function findAll(): array
    {
        $table = $this->getTableName();
        if (isset(self::$allCache[$table])) {
            return self::$allCache[$table];
        }

        $cols = self::COLUMNS;
        $sql = "SELECT {$cols} FROM `{$table}` ORDER BY `sort_order` ASC, `code` ASC";
        $stmt = $this->getPdo()->query($sql);
        if ($stmt === false) {
            return [];
        }

        $currencies = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $currencies[] = $this->mapRowToEntity($row);
        }

        self::$allCache[$table] = $currencies;

        return $currencies;
    }

    public function findActive(): array
    {
        $table = $this->getTableName();
        if (isset(self::$activeCache[$table])) {
            return self::$activeCache[$table];
        }

        $cols = self::COLUMNS;
        $sql = "SELECT {$cols} FROM `{$table}` WHERE `is_active` = 1 ORDER BY `sort_order` ASC";
        $stmt = $this->getPdo()->query($sql);
        if ($stmt === false) {
            return [];
        }

        $currencies = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $currencies[] = $this->mapRowToEntity($row);
        }

        self::$activeCache[$table] = $currencies;

        return $currencies;
    }

    public function findByCode(string $code): ?Currency
    {
        $table = $this->getTableName();
        $normalizedCode = strtoupper($code);
        $cacheKey = $table . ':' . $normalizedCode;
        if (isset(self::$cacheByCode[$cacheKey])) {
            return self::$cacheByCode[$cacheKey];
        }

        $cols = self::COLUMNS;
        $sql = "SELECT {$cols} FROM `{$table}` WHERE `code` = :code LIMIT 1";
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->execute(['code' => $normalizedCode]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (is_array($row)) {
            $currency = $this->mapRowToEntity($row);
            self::$cacheByCode[$cacheKey] = $currency;
            if ($currency->getId() !== null) {
                self::$cacheById[$table . ':' . $currency->getId()] = $currency;
            }
            return $currency;
        }

        return null;
    }

    public function findById(int $id): ?Currency
    {
        $table = $this->getTableName();
        $cacheKey = $table . ':' . $id;
        if (isset(self::$cacheById[$cacheKey])) {
            return self::$cacheById[$cacheKey];
        }

        $cols = self::COLUMNS;
        $sql = "SELECT {$cols} FROM `{$table}` WHERE `id` = :id LIMIT 1";
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (is_array($row)) {
            $currency = $this->mapRowToEntity($row);
            self::$cacheById[$cacheKey] = $currency;
            self::$cacheByCode[$table . ':' . strtoupper($currency->getCode())] = $currency;
            return $currency;
        }

        return null;
    }

    public function save(Currency $currency): void
    {
        self::clearCache();
        $table = $this->getTableName();
        if ($currency->getId() === null) {
            $sql = "INSERT INTO `{$table}` (`code`, `name`, `symbol`, `exchange_rate`, "
                . "`nbp_table_no`, `effective_date`, `is_base`, `is_active`, `sort_order`) "
                . "VALUES (:code, :name, :symbol, :rate, :tbl, :dt, :base, :act, :sort)";
            $stmt = $this->getPdo()->prepare($sql);
            $stmt->execute([
                'code' => $currency->getCode(),
                'name' => $currency->getName(),
                'symbol' => $currency->getSymbol(),
                'rate' => $currency->getExchangeRate(),
                'tbl' => $currency->getNbpTableNo(),
                'dt' => $currency->getEffectiveDate(),
                'base' => $currency->isBase() ? 1 : 0,
                'act' => $currency->isActive() ? 1 : 0,
                'sort' => $currency->getSortOrder(),
            ]);
            $currency->setId((int) $this->getPdo()->lastInsertId());
            return;
        }

        $sql = "UPDATE `{$table}` SET `code` = :code, `name` = :name, `symbol` = :symbol, "
            . "`exchange_rate` = :rate, `nbp_table_no` = :tbl, `effective_date` = :dt, "
            . "`is_base` = :base, `is_active` = :act, `sort_order` = :sort WHERE `id` = :id";
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->execute([
            'id' => $currency->getId(),
            'code' => $currency->getCode(),
            'name' => $currency->getName(),
            'symbol' => $currency->getSymbol(),
            'rate' => $currency->getExchangeRate(),
            'tbl' => $currency->getNbpTableNo(),
            'dt' => $currency->getEffectiveDate(),
            'base' => $currency->isBase() ? 1 : 0,
            'act' => $currency->isActive() ? 1 : 0,
            'sort' => $currency->getSortOrder(),
        ]);
    }

    public function updateRate(string $code, float $exchangeRate, ?string $tableNo, ?string $effectiveDate): void
    {
        self::clearCache();
        $table = $this->getTableName();
        $sql = "UPDATE `{$table}` SET `exchange_rate` = :rate, `nbp_table_no` = :tbl, `effective_date` = :dt "
            . "WHERE `code` = :code AND `is_base` = 0";
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->execute([
            'code' => strtoupper($code),
            'rate' => $exchangeRate,
            'tbl' => $tableNo,
            'dt' => $effectiveDate,
        ]);
    }

    public function delete(int $id): bool
    {
        self::clearCache();
        $table = $this->getTableName();
        $sql = "DELETE FROM `{$table}` WHERE `id` = :id AND `is_base` = 0";
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
    }

    public function deleteByCode(string $code): bool
    {
        self::clearCache();
        $table = $this->getTableName();
        $sql = "DELETE FROM `{$table}` WHERE `code` = :code AND `is_base` = 0";
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->execute(['code' => strtoupper($code)]);

        return $stmt->rowCount() > 0;
    }

    public function recordRateHistory(
        string $code,
        float $exchangeRate,
        string $tableNo,
        string $effectiveDate,
        string $source = 'NBP'
    ): void {
        $table = $this->tablePrefix . 'mod_currency_rates_history';
        $sql = "INSERT INTO `{$table}` "
            . "(`currency_code`, `exchange_rate`, `nbp_table_no`, `effective_date`, `source`, `created_at`) "
            . "VALUES (:code, :rate, :tbl, :dt, :src, NOW()) "
            . "ON DUPLICATE KEY UPDATE `exchange_rate` = VALUES(`exchange_rate`), `created_at` = NOW()";
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->execute([
            'code' => strtoupper($code),
            'rate' => $exchangeRate,
            'tbl'  => $tableNo,
            'dt'   => $effectiveDate,
            'src'  => $source,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRateHistory(string $code, int $limit = 30): array
    {
        $table = $this->tablePrefix . 'mod_currency_rates_history';
        $limit = max(1, min(200, $limit));
        $sql = "SELECT `id`, `currency_code`, `exchange_rate`, `nbp_table_no`, "
            . "`effective_date`, `source`, `created_at` "
            . "FROM `{$table}` WHERE `currency_code` = :code ORDER BY `effective_date` DESC, `id` DESC LIMIT {$limit}";
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->execute(['code' => strtoupper($code)]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getAllRateHistory(int $limit = 50): array
    {
        $table = $this->tablePrefix . 'mod_currency_rates_history';
        $limit = max(1, min(200, $limit));
        $sql = "SELECT `id`, `currency_code`, `exchange_rate`, `nbp_table_no`, "
            . "`effective_date`, `source`, `created_at` "
            . "FROM `{$table}` ORDER BY `effective_date` DESC, `id` DESC LIMIT {$limit}";
        $stmt = $this->getPdo()->query($sql);
        if ($stmt === false) {
            return [];
        }

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function mapRowToEntity(array $row): Currency
    {
        return new Currency(
            id: (int) $row['id'],
            code: (string) $row['code'],
            name: (string) $row['name'],
            symbol: (string) $row['symbol'],
            exchangeRate: (float) $row['exchange_rate'],
            nbpTableNo: isset($row['nbp_table_no']) ? (string) $row['nbp_table_no'] : null,
            effectiveDate: isset($row['effective_date']) ? (string) $row['effective_date'] : null,
            isBase: (bool) $row['is_base'],
            isActive: (bool) $row['is_active'],
            sortOrder: (int) $row['sort_order']
        );
    }
}
