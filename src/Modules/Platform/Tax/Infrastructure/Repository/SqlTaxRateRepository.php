<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Tax\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Repository\TenantAwareRepositoryTrait;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Tax\Domain\Model\TaxRate;
use App\Modules\Tax\Domain\Repository\TaxRateRepositoryInterface;
use App\Modules\Tax\Domain\ValueObject\TaxCalculationMode;
use App\Modules\Tax\Domain\ValueObject\TaxRateClass;
use App\Modules\Tax\Domain\ValueObject\TaxStatus;
use PDO;

/**
 * Concrete SQL/PDO repository for managing TaxRate entities.
 */
final class SqlTaxRateRepository implements TaxRateRepositoryInterface
{
    use TenantAwareRepositoryTrait;

    /** @var array<string, TaxRate> */
    private static array $cacheById = [];

    /** @var array<string, TaxRate> */
    private static array $cacheByCode = [];

    /** @var array<string, TaxRate|null> */
    private static array $cacheDefault = [];

    /** @var array<string, TaxRate[]> */
    private static array $cacheAll = [];

    private readonly string $tablePrefix;

    /**
     * SqlTaxRateRepository constructor.
     */
    public function __construct(
        protected readonly PDO $pdo,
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
        self::$cacheDefault = [];
        self::$cacheAll = [];
    }

    /**
     * @inheritDoc
     */
    public function findById(int $id): ?TaxRate
    {
        $cacheKey = $this->tablePrefix . ':' . $id;
        if (isset(self::$cacheById[$cacheKey])) {
            return self::$cacheById[$cacheKey];
        }

        $table = $this->quotedTable();
        $cols = $this->selectColumnsSql();
        $sql = "SELECT {$cols}
                FROM {$table}
                WHERE `id` = :id AND `special_access` != 3
                LIMIT 1";

        $stmt = $this->getPdo()->prepare($sql);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            $taxRate = $this->mapRowToEntity($row);
            $this->storeInCache($taxRate);
            return $taxRate;
        }

        return null;
    }

    /**
     * @inheritDoc
     */
    public function findByCode(string $code): ?TaxRate
    {
        $cacheKey = $this->tablePrefix . ':' . strtoupper($code);
        if (isset(self::$cacheByCode[$cacheKey])) {
            return self::$cacheByCode[$cacheKey];
        }

        $table = $this->quotedTable();
        $cols = $this->selectColumnsSql();
        $sql = "SELECT {$cols}
                FROM {$table}
                WHERE `tax_code` = :code AND `special_access` != 3
                LIMIT 1";

        $stmt = $this->getPdo()->prepare($sql);
        $stmt->bindValue(':code', $code, PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            $taxRate = $this->mapRowToEntity($row);
            $this->storeInCache($taxRate);
            return $taxRate;
        }

        return null;
    }

    /**
     * @inheritDoc
     */
    public function findDefault(): ?TaxRate
    {
        if (array_key_exists($this->tablePrefix, self::$cacheDefault)) {
            return self::$cacheDefault[$this->tablePrefix];
        }

        $table = $this->quotedTable();
        $cols = $this->selectColumnsSql();
        $sql = "SELECT {$cols}
                FROM {$table}
                WHERE `is_default` = 1 AND `is_active` = 1 AND `special_access` = 1
                LIMIT 1";

        $stmt = $this->getPdo()->query($sql);
        $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;

        $result = $row ? $this->mapRowToEntity($row) : null;
        if ($result !== null) {
            $this->storeInCache($result);
        }
        self::$cacheDefault[$this->tablePrefix] = $result;

        return $result;
    }

    /**
     * @inheritDoc
     */
    public function findAll(array $filters = []): array
    {
        if (empty($filters) && isset(self::$cacheAll[$this->tablePrefix])) {
            return self::$cacheAll[$this->tablePrefix];
        }

        $table = $this->quotedTable();
        $where = [!empty($filters['is_active']) ? '`special_access` = 1' : '`special_access` != 3'];
        $params = [];

        if (isset($filters['is_active'])) {
            $where[] = '`is_active` = :is_active';
            $params[':is_active'] = (int) $filters['is_active'];
        }

        if (!empty($filters['tax_status'])) {
            $where[] = '`tax_status` = :tax_status';
            $params[':tax_status'] = (string) $filters['tax_status'];
        }
        $liveCols = $this->liveColumns();
        if (!empty($filters['tax_class']) && isset($liveCols['tax_class'])) {
            $where[] = '`tax_class` = :tax_class';
            $params[':tax_class'] = (string) $filters['tax_class'];
        }
        if (!empty($filters['country_code']) && isset($liveCols['country_code'])) {
            $where[] = '`country_code` = :country_code';
            $params[':country_code'] = strtoupper(trim((string) $filters['country_code']));
        }

        $whereSql = implode(' AND ', $where);
        $cols = $this->selectColumnsSql();
        $sql = "SELECT {$cols}
                FROM {$table}
                WHERE {$whereSql}
                ORDER BY `is_default` DESC, `rate_percent` DESC, `id` ASC";

        $stmt = $this->getPdo()->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->execute();

        $rates = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rates[] = $this->mapRowToEntity($row);
        }

        if (empty($filters)) {
            self::$cacheAll[$this->tablePrefix] = $rates;
        }

        return $rates;
    }

    private function storeInCache(TaxRate $rate): void
    {
        if ($rate->id !== null) {
            self::$cacheById[$this->tablePrefix . ':' . $rate->id] = $rate;
        }
        self::$cacheByCode[$this->tablePrefix . ':' . strtoupper($rate->taxCode)] = $rate;
    }

    /**
     * @inheritDoc
     */
    public function save(TaxRate $taxRate): TaxRate
    {
        self::clearCache();
        $table = $this->quotedTable();

        if ($taxRate->isDefault) {
            $this->getPdo()->exec("UPDATE {$table} SET `is_default` = 0 WHERE 1=1");
        }

        $hasOssCols = $this->hasClassAndCountryColumns();
        if ($taxRate->id !== null && $taxRate->id > 0) {
            $ossSet = $hasOssCols ? ', `tax_class` = :tax_class, `country_code` = :country_code' : '';
            $sql = "UPDATE {$table} SET
                        `tax_code` = :tax_code,
                        `tax_name` = :tax_name,
                        `rate_percent` = :rate_percent,
                        `calculation_mode` = :calculation_mode,
                        `tax_status` = :tax_status,
                        `legal_exemption_note` = :legal_exemption_note,
                        `fiscal_code` = :fiscal_code,
                        `is_default` = :is_default,
                        `is_active` = :is_active,
                        `owner` = :owner{$ossSet}
                    WHERE `id` = :id";
            $stmt = $this->getPdo()->prepare($sql);
            $stmt->bindValue(':id', $taxRate->id, PDO::PARAM_INT);
        } else {
            $ossCols = $hasOssCols ? ', `tax_class`, `country_code`' : '';
            $ossVals = $hasOssCols ? ', :tax_class, :country_code' : '';
            $sql = "INSERT INTO {$table} (
                        `tax_code`, `tax_name`, `rate_percent`, `calculation_mode`, `tax_status`,
                        `legal_exemption_note`, `fiscal_code`, `is_default`, `is_active`, `owner`{$ossCols}
                    ) VALUES (
                        :tax_code, :tax_name, :rate_percent, :calculation_mode, :tax_status,
                        :legal_exemption_note, :fiscal_code, :is_default, :is_active, :owner{$ossVals}
                    )";
            $stmt = $this->getPdo()->prepare($sql);
        }

        $stmt->bindValue(':tax_code', $taxRate->taxCode, PDO::PARAM_STR);
        $stmt->bindValue(':tax_name', $taxRate->taxName, PDO::PARAM_STR);
        $stmt->bindValue(':rate_percent', $taxRate->ratePercent);
        $stmt->bindValue(':calculation_mode', $taxRate->calculationMode->value, PDO::PARAM_STR);
        $stmt->bindValue(':tax_status', $taxRate->taxStatus->value, PDO::PARAM_STR);
        $stmt->bindValue(':legal_exemption_note', $taxRate->legalExemptionNote, PDO::PARAM_STR);
        $stmt->bindValue(':fiscal_code', $taxRate->fiscalCode, PDO::PARAM_STR);
        $stmt->bindValue(':is_default', $taxRate->isDefault ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':is_active', $taxRate->isActive ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':owner', $taxRate->owner, PDO::PARAM_INT);
        if ($hasOssCols) {
            $stmt->bindValue(':tax_class', $taxRate->taxClass->value, PDO::PARAM_STR);
            $stmt->bindValue(':country_code', $taxRate->countryCode);
        }
        $stmt->execute();

        if ($taxRate->id === null || $taxRate->id <= 0) {
            $taxRate->id = (int) $this->getPdo()->lastInsertId();
        }

        return $taxRate;
    }

    /**
     * @inheritDoc
     */
    public function delete(int $id): bool
    {
        self::clearCache();
        $table = $this->quotedTable();
        $sql = "UPDATE {$table} SET `special_access` = 3 WHERE `id` = :id AND `special_access` != 3";
        $stmt = $this->getPdo()->prepare($sql);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);

        return $stmt->execute() && $stmt->rowCount() > 0;
    }

    /**
     * Map database row array to TaxRate domain model.
     *
     * @param array<string, mixed> $row
     */
    private function mapRowToEntity(array $row): TaxRate
    {
        $rawCountry = isset($row['country_code']) ? strtoupper(trim((string) $row['country_code'])) : '';

        return new TaxRate(
            id: (int) $row['id'],
            taxCode: (string) $row['tax_code'],
            taxName: (string) $row['tax_name'],
            ratePercent: (float) $row['rate_percent'],
            calculationMode: TaxCalculationMode::from((string) $row['calculation_mode']),
            taxStatus: TaxStatus::from((string) $row['tax_status']),
            legalExemptionNote: $row['legal_exemption_note'] !== null ? (string) $row['legal_exemption_note'] : null,
            fiscalCode: $row['fiscal_code'] !== null ? (string) $row['fiscal_code'] : null,
            isDefault: (bool) $row['is_default'],
            isActive: (bool) $row['is_active'],
            owner: (int) ($row['owner'] ?? 1),
            createdAt: isset($row['created_at']) ? (string) $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) ? (string) $row['updated_at'] : null,
            taxClass: isset($row['tax_class'])
                ? TaxRateClass::normalize((string) $row['tax_class'])
                : TaxRateClass::STANDARD,
            countryCode: preg_match('/^[A-Z]{2}$/', $rawCountry) === 1 ? $rawCountry : null,
        );
    }

    /** @return array<string, mixed> */
    private function liveColumns(): array
    {
        $pdo = $this->getPdo();

        return SqlModuleCatalogReader::isRealDriver($pdo)
            ? SqlTableSchemaHelper::getTableColumns($pdo, $this->tablePrefix . 'mod_tax_rates_records')
            : [];
    }

    private function hasClassAndCountryColumns(): bool
    {
        $cols = $this->liveColumns();

        return isset($cols['tax_class'], $cols['country_code']);
    }

    private function selectColumnsSql(): string
    {
        $base = '`id`, `tax_code`, `tax_name`, `rate_percent`, `calculation_mode`, `tax_status`, '
            . '`legal_exemption_note`, `fiscal_code`, `is_default`, `is_active`, `owner`, `created_at`, `updated_at`';
        $cols = $this->liveColumns();
        if (isset($cols['tax_class'])) {
            $base .= ', `tax_class`';
        }
        if (isset($cols['country_code'])) {
            $base .= ', `country_code`';
        }

        return $base;
    }

    private function quotedTable(): string
    {
        return SqlIdentifierValidator::quote($this->tablePrefix . 'mod_tax_rates_records');
    }
}
