<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Tax\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopShippingAndPaymentMethodRepository;
use App\Modules\Tax\Domain\Model\TaxRate;
use App\Modules\Tax\Domain\Model\TaxRule;
use App\Modules\Tax\Domain\Service\TaxDeterminationMatrix;
use App\Modules\Tax\Domain\ValueObject\TaxCalculationMode;
use App\Modules\Tax\Domain\ValueObject\TaxStatus;
use PDO;
use PDOException;

/**
 * Declarative SQL repository for `#88 taxes` (`s_mod_tax_rates_records`, `s_mod_tax_rules_records`)
 * and `s_core_settings_records` (`shop.company_country`), degrading cleanly to `config/shop/defaults.php`
 * when PDO is null or tables are not yet hydrated.
 */
final class SqlShopTaxRateRepository
{
    private const string COUNTRY_CODE_PATTERN = '/^[A-Z]{2}$/';
    private const string SQL_AND = ' AND ';

    private readonly string $tablePrefix;

    public function __construct(
        private readonly ?PDO $pdo = null,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? AppTier::shop()->prefix();
    }

    public function resolveSellerOriginCountry(): string
    {
        $fallback = $this->defaultOriginCountry();
        $settingsTable = $this->settingsTable();
        $cols = $this->loadColumnsIfRealDriver($settingsTable);
        if (!isset($cols['setting_key'], $cols['setting_value']) || $this->pdo === null) {
            return $fallback;
        }
        $where = isset($cols['special_access'])
            ? "`setting_key` = 'shop.company_country' AND `special_access` = 1"
            : "`setting_key` = 'shop.company_country'";

        $resolved = $fallback;
        try {
            $stmt = $this->pdo->query("SELECT `setting_value` FROM `{$settingsTable}` WHERE {$where} LIMIT 1");
            $raw = $stmt !== false ? $stmt->fetchColumn() : false;
            $cc = is_scalar($raw) ? strtoupper(trim((string) $raw)) : '';
            if (preg_match(self::COUNTRY_CODE_PATTERN, $cc) === 1) {
                $resolved = $cc;
            }
        } catch (PDOException $e) {
            error_log('[SqlShopTaxRateRepository] resolveSellerOriginCountry failed: ' . $e->getMessage());
        }

        return $resolved;
    }

    public function resolveDefaultDomesticRate(): float
    {
        $fallback = $this->defaultDomesticRate();
        $ratesTable = $this->ratesTable();
        $rateCols = $this->loadColumnsIfRealDriver($ratesTable);
        if (!isset($rateCols['rate_percent']) || $this->pdo === null) {
            return $fallback;
        }

        $resolved = $fallback;
        try {
            $fromRule = $this->queryDomesticRuleRate();
            if ($fromRule !== null) {
                return $fromRule;
            }
            $whereSql = $this->buildDefaultDomesticWhereSql($rateCols);
            $stmt = $this->pdo->query(
                "SELECT `rate_percent` FROM `{$ratesTable}` WHERE {$whereSql} ORDER BY `id` ASC LIMIT 1"
            );
            $val = $stmt !== false ? $stmt->fetchColumn() : false;
            if ($val !== false) {
                $resolved = round(max(0.0, (float) $val), 2);
            }
        } catch (PDOException $e) {
            error_log('[SqlShopTaxRateRepository] resolveDefaultDomesticRate failed: ' . $e->getMessage());
        }

        return $resolved;
    }

    public function resolveEuOssRate(string $countryCode): ?float
    {
        $cc = strtoupper(trim($countryCode));
        if (preg_match(self::COUNTRY_CODE_PATTERN, $cc) !== 1) {
            return null;
        }
        $rate = $this->queryDbOssRate($cc);
        if ($rate === null) {
            $ossMap = $this->defaultEuOssRates();
            $rate = isset($ossMap[$cc]) && is_numeric($ossMap[$cc])
                ? round((float) $ossMap[$cc], 2)
                : $this->queryEuConsumerRuleFallback();
        }

        return $rate;
    }

    public function resolveStandardEuVatRate(string $countryCode): float
    {
        return $this->resolveEuOssRate($countryCode) ?? $this->resolveDefaultDomesticRate();
    }

    public function resolveDefaultCalculationMode(): TaxCalculationMode
    {
        $ratesTable = $this->ratesTable();
        $rateCols = $this->loadColumnsIfRealDriver($ratesTable);
        if ($this->pdo === null || !isset($rateCols['calculation_mode'])) {
            return TaxCalculationMode::INCLUSIVE;
        }
        $resolved = TaxCalculationMode::EXCLUSIVE;
        try {
            $whereSql = $this->buildDefaultDomesticWhereSql($rateCols);
            $stmt = $this->pdo->query(
                "SELECT `calculation_mode` FROM `{$ratesTable}` WHERE {$whereSql} ORDER BY `id` ASC LIMIT 1"
            );
            $raw = $stmt !== false ? $stmt->fetchColumn() : false;
            if (is_string($raw) && trim($raw) !== '') {
                $resolved = TaxCalculationMode::tryFrom(strtolower(trim($raw))) ?? TaxCalculationMode::EXCLUSIVE;
            }
        } catch (PDOException $e) {
            error_log('[SqlShopTaxRateRepository] resolveDefaultCalculationMode failed: ' . $e->getMessage());
        }

        return $resolved;
    }

    public function determineTaxRateForContext(
        string $customerType,
        string $geoZone,
        string $itemType = 'all'
    ): ?TaxRate {
        $rateCols = $this->loadColumnsIfRealDriver($this->ratesTable());
        if ($this->pdo === null || !isset($rateCols['rate_percent'])) {
            return null;
        }
        $fallback = $this->queryDefaultDomesticTaxRate($rateCols);
        $rules = $this->loadActiveTaxRules($rateCols);

        return (new TaxDeterminationMatrix())->determine($rules, $customerType, $geoZone, $itemType, $fallback);
    }

    /** @param array<string, mixed> $rateCols */
    private function queryDefaultDomesticTaxRate(array $rateCols): ?TaxRate
    {
        $resolved = null;
        try {
            $colsSql = $this->buildRateSelectColumnsSql($rateCols, '');
            $whereSql = $this->buildDefaultDomesticWhereSql($rateCols);
            $stmt = $this->pdo?->query(
                "SELECT {$colsSql} FROM `{$this->ratesTable()}` WHERE {$whereSql} ORDER BY `id` ASC LIMIT 1"
            );
            $row = ($stmt !== false && $stmt !== null) ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
            $resolved = is_array($row) ? $this->hydrateTaxRateRow($row) : null;
        } catch (PDOException $e) {
            error_log('[SqlShopTaxRateRepository] queryDefaultDomesticTaxRate failed: ' . $e->getMessage());
        }

        return $resolved;
    }

    /**
     * @param array<string, mixed> $rateCols
     * @return list<TaxRule>
     */
    private function loadActiveTaxRules(array $rateCols): array
    {
        $rulesTable = $this->rulesTable();
        $ruleCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rulesTable);
        if (!isset($ruleCols['geo_zone'], $ruleCols['target_tax_rate_id'])) {
            return [];
        }
        $rules = [];
        try {
            $where = $this->buildRuleWhereParts(null, $ruleCols, $rateCols);
            $rSelect = $this->buildRateSelectColumnsSql($rateCols, 'r.');
            $cTypeCol = isset($ruleCols['customer_type']) ? 'ru.`customer_type`' : "'all' AS `customer_type`";
            $iTypeCol = isset($ruleCols['item_type']) ? 'ru.`item_type`' : "'all' AS `item_type`";
            $rNameCol = isset($ruleCols['rule_name']) ? 'ru.`rule_name`' : "'Rule' AS `rule_name`";
            $sql = "SELECT ru.`id` AS `rule_id`, {$rNameCol}, ru.`priority`, {$cTypeCol}, "
                . "ru.`geo_zone`, {$iTypeCol}, ru.`target_tax_rate_id`, {$rSelect} "
                . "FROM `{$rulesTable}` ru "
                . "INNER JOIN `{$this->ratesTable()}` r ON r.`id` = ru.`target_tax_rate_id` "
                . 'WHERE ' . implode(self::SQL_AND, $where) . ' ORDER BY ru.`priority` ASC, ru.`id` ASC';
            $stmt = $this->pdo?->query($sql);
            foreach (($stmt !== false && $stmt !== null) ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
                $rate = $this->hydrateTaxRateRow($row);
                $rules[] = new TaxRule(
                    id: (int) ($row['rule_id'] ?? 0),
                    ruleName: (string) ($row['rule_name'] ?? 'Rule'),
                    priority: (int) ($row['priority'] ?? 10),
                    customerType: strtolower(trim((string) ($row['customer_type'] ?? 'all'))),
                    geoZone: strtolower(trim((string) ($row['geo_zone'] ?? 'domestic'))),
                    itemType: strtolower(trim((string) ($row['item_type'] ?? 'all'))),
                    targetTaxRateId: (int) ($row['target_tax_rate_id'] ?? 0),
                    isActive: true,
                    targetTaxRate: $rate
                );
            }
        } catch (PDOException $e) {
            error_log('[SqlShopTaxRateRepository] loadActiveTaxRules failed: ' . $e->getMessage());
        }

        return $rules;
    }

    /** @param array<string, mixed> $rateCols */
    private function buildRateSelectColumnsSql(array $rateCols, string $prefix): string
    {
        $parts = ["{$prefix}`id`", "{$prefix}`rate_percent`"];
        foreach (['tax_code', 'tax_name', 'calculation_mode', 'tax_status', 'legal_exemption_note'] as $col) {
            if (isset($rateCols[$col])) {
                $parts[] = "{$prefix}`{$col}`";
            }
        }

        return implode(', ', $parts);
    }

    /** @param array<string, mixed> $row */
    private function hydrateTaxRateRow(array $row): TaxRate
    {
        $rawMode = strtolower(trim((string) ($row['calculation_mode'] ?? 'exclusive')));
        $rawStatus = strtolower(trim((string) ($row['tax_status'] ?? 'standard')));
        $note = isset($row['legal_exemption_note']) && trim((string) $row['legal_exemption_note']) !== ''
            ? trim((string) $row['legal_exemption_note'])
            : null;

        return new TaxRate(
            id: isset($row['id']) ? (int) $row['id'] : null,
            taxCode: (string) ($row['tax_code'] ?? 'VAT_STD'),
            taxName: (string) ($row['tax_name'] ?? ($row['tax_code'] ?? 'Standard VAT')),
            ratePercent: round(max(0.0, (float) ($row['rate_percent'] ?? 0.0)), 2),
            calculationMode: TaxCalculationMode::tryFrom($rawMode) ?? TaxCalculationMode::EXCLUSIVE,
            taxStatus: TaxStatus::tryFrom($rawStatus) ?? TaxStatus::STANDARD,
            legalExemptionNote: $note
        );
    }

    /** @param array<string, mixed> $rateCols */
    private function buildDefaultDomesticWhereSql(array $rateCols): string
    {
        $whereParts = ["`tax_status` = 'standard'"];
        if (isset($rateCols['is_default'])) {
            $whereParts[] = '`is_default` = 1';
        }
        if (isset($rateCols['is_active'])) {
            $whereParts[] = '`is_active` = 1';
        }
        if (isset($rateCols['special_access'])) {
            $whereParts[] = '`special_access` = 1';
        }

        return implode(self::SQL_AND, $whereParts);
    }

    private function queryDomesticRuleRate(): ?float
    {
        return $this->determineTaxRateForContext('all', 'domestic', 'all')?->ratePercent;
    }

    private function queryDbOssRate(string $cc): ?float
    {
        $ratesTbl = $this->ratesTable();
        $rateCols = $this->loadColumnsIfRealDriver($ratesTbl);
        if (!isset($rateCols['tax_code'], $rateCols['rate_percent']) || $this->pdo === null) {
            return null;
        }

        $resolved = null;
        try {
            $code = 'OSS_' . $cc;
            $hasFiscal = isset($rateCols['fiscal_code']);
            $codeCond = $hasFiscal ? '(`tax_code` = :code OR `fiscal_code` = :fcode)' : '`tax_code` = :code';
            $activeCond = isset($rateCols['is_active']) ? ' AND `is_active` = 1' : '';
            $accessCond = isset($rateCols['special_access']) ? ' AND `special_access` = 1' : '';
            $stmt = $this->pdo->prepare(
                "SELECT `rate_percent` FROM `{$ratesTbl}` WHERE {$codeCond}{$activeCond}{$accessCond} LIMIT 1"
            );
            $stmt->execute($hasFiscal ? [':code' => $code, ':fcode' => $code] : [':code' => $code]);
            $val = $stmt->fetchColumn();
            $resolved = $val !== false ? round(max(0.0, (float) $val), 2) : null;
        } catch (PDOException $e) {
            error_log('[SqlShopTaxRateRepository] queryDbOssRate failed: ' . $e->getMessage());
        }

        return $resolved;
    }

    private function queryEuConsumerRuleFallback(): ?float
    {
        return $this->determineTaxRateForContext('b2c', 'eu_consumer', 'all')?->ratePercent;
    }

    /**
     * @param array<string, mixed> $ruleCols
     * @param array<string, mixed> $rateCols
     * @return list<string>
     */
    private function buildRuleWhereParts(?string $geoZone, array $ruleCols, array $rateCols): array
    {
        $where = $geoZone !== null ? ["ru.`geo_zone` = '{$geoZone}'"] : ['1 = 1'];
        if (isset($ruleCols['is_active'])) {
            $where[] = 'ru.`is_active` = 1';
        }
        if (isset($rateCols['is_active'])) {
            $where[] = 'r.`is_active` = 1';
        }
        if (isset($ruleCols['special_access'])) {
            $where[] = 'ru.`special_access` = 1';
        }
        if (isset($rateCols['special_access'])) {
            $where[] = 'r.`special_access` = 1';
        }

        return $where;
    }

    private function defaultOriginCountry(): string
    {
        $tax = SqlShopShippingAndPaymentMethodRepository::loadDefaults()['tax'] ?? [];
        $rawCountry = is_array($tax) && isset($tax['company_country']) ? (string) $tax['company_country'] : '';
        $cc = strtoupper(trim($rawCountry));

        return preg_match(self::COUNTRY_CODE_PATTERN, $cc) === 1 ? $cc : '';
    }

    private function defaultDomesticRate(): float
    {
        $tax = SqlShopShippingAndPaymentMethodRepository::loadDefaults()['tax'] ?? [];

        return is_array($tax) && isset($tax['default_domestic_rate']) && is_numeric($tax['default_domestic_rate'])
            ? round((float) $tax['default_domestic_rate'], 2)
            : 0.0;
    }

    /** @return array<string, float|int> */
    private function defaultEuOssRates(): array
    {
        $tax = SqlShopShippingAndPaymentMethodRepository::loadDefaults()['tax'] ?? [];

        /** @var array<string, float|int> */
        return is_array($tax) && is_array($tax['eu_oss_rates'] ?? null) ? $tax['eu_oss_rates'] : [];
    }

    /** @return array<string, mixed> */
    private function loadColumnsIfRealDriver(string $table): array
    {
        return ($this->pdo !== null && SqlModuleCatalogReader::isRealDriver($this->pdo))
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
    }

    private function ratesTable(): string
    {
        return $this->tablePrefix . 'mod_tax_rates_records';
    }

    private function rulesTable(): string
    {
        return $this->tablePrefix . 'mod_tax_rules_records';
    }

    private function settingsTable(): string
    {
        return $this->tablePrefix . 'core_settings_records';
    }
}
