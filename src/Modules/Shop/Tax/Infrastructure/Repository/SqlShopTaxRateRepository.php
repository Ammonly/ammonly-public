<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Tax\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopShippingAndPaymentMethodRepository;
use PDO;
use PDOException;

/**
 * Declarative SQL repository for `#88 taxes` (`s_mod_tax_rates_records`, `s_mod_tax_rules_records`)
 * and `s_core_settings_records` (`shop.company_country`), degrading cleanly to `config/shop/defaults.php`
 * when PDO is null or tables are not yet hydrated.
 */
final class SqlShopTaxRateRepository
{
    private const string TABLE_RATES = 's_mod_tax_rates_records';
    private const string TABLE_RULES = 's_mod_tax_rules_records';
    private const string TABLE_SETTINGS = 's_core_settings_records';
    private const string COUNTRY_CODE_PATTERN = '/^[A-Z]{2}$/';
    private const string SQL_AND = ' AND ';

    public function __construct(
        private readonly ?PDO $pdo = null
    ) {
    }

    public function resolveSellerOriginCountry(): string
    {
        $fallback = $this->defaultOriginCountry();
        $cols = ($this->pdo !== null && SqlModuleCatalogReader::isRealDriver($this->pdo))
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, self::TABLE_SETTINGS)
            : [];
        if (!isset($cols['setting_key'], $cols['setting_value']) || $this->pdo === null) {
            return $fallback;
        }
        $where = isset($cols['special_access'])
            ? "`setting_key` = 'shop.company_country' AND `special_access` = 1"
            : "`setting_key` = 'shop.company_country'";

        $resolved = $fallback;
        try {
            $tbl = self::TABLE_SETTINGS;
            $stmt = $this->pdo->query("SELECT `setting_value` FROM `{$tbl}` WHERE {$where} LIMIT 1");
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
        $rateCols = ($this->pdo !== null && SqlModuleCatalogReader::isRealDriver($this->pdo))
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, self::TABLE_RATES)
            : [];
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
                'SELECT `rate_percent` FROM `' . self::TABLE_RATES . "` WHERE {$whereSql} ORDER BY `id` ASC LIMIT 1"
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
        $ruleCols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::TABLE_RULES);
        if (!isset($ruleCols['geo_zone'], $ruleCols['target_tax_rate_id'])) {
            return null;
        }
        $rateCols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::TABLE_RATES);
        $where = $this->buildRuleWhereParts('domestic', $ruleCols, $rateCols);
        $stmt = $this->pdo?->query(
            'SELECT r.`rate_percent` FROM `' . self::TABLE_RULES . '` ru '
            . 'INNER JOIN `' . self::TABLE_RATES . '` r ON r.`id` = ru.`target_tax_rate_id` '
            . 'WHERE ' . implode(self::SQL_AND, $where) . ' '
            . 'ORDER BY ru.`priority` ASC, ru.`id` ASC LIMIT 1'
        );
        $val = ($stmt !== false && $stmt !== null) ? $stmt->fetchColumn() : false;

        return $val !== false ? round(max(0.0, (float) $val), 2) : null;
    }

    private function queryDbOssRate(string $cc): ?float
    {
        $rateCols = ($this->pdo !== null && SqlModuleCatalogReader::isRealDriver($this->pdo))
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, self::TABLE_RATES)
            : [];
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
            $ratesTbl = self::TABLE_RATES;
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
        $ruleCols = ($this->pdo !== null && SqlModuleCatalogReader::isRealDriver($this->pdo))
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, self::TABLE_RULES)
            : [];
        if ($this->pdo === null || !isset($ruleCols['geo_zone'], $ruleCols['target_tax_rate_id'])) {
            return null;
        }
        $rateCols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::TABLE_RATES);
        $where = $this->buildRuleWhereParts('eu_consumer', $ruleCols, $rateCols);
        $resolved = null;
        try {
            $stmt = $this->pdo->query(
                'SELECT r.`rate_percent` FROM `' . self::TABLE_RULES . '` ru '
                . 'INNER JOIN `' . self::TABLE_RATES . '` r ON r.`id` = ru.`target_tax_rate_id` '
                . 'WHERE ' . implode(self::SQL_AND, $where) . ' '
                . 'ORDER BY ru.`priority` ASC, ru.`id` ASC LIMIT 1'
            );
            $val = $stmt !== false ? $stmt->fetchColumn() : false;
            $resolved = $val !== false ? round(max(0.0, (float) $val), 2) : null;
        } catch (PDOException $e) {
            error_log('[SqlShopTaxRateRepository] queryEuConsumerRuleFallback failed: ' . $e->getMessage());
        }

        return $resolved;
    }

    /**
     * @param array<string, mixed> $ruleCols
     * @param array<string, mixed> $rateCols
     * @return list<string>
     */
    private function buildRuleWhereParts(string $geoZone, array $ruleCols, array $rateCols): array
    {
        $where = ["ru.`geo_zone` = '{$geoZone}'"];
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

        return preg_match(self::COUNTRY_CODE_PATTERN, $cc) === 1 ? $cc : 'PL';
    }

    private function defaultDomesticRate(): float
    {
        $tax = SqlShopShippingAndPaymentMethodRepository::loadDefaults()['tax'] ?? [];

        return is_array($tax) && isset($tax['default_domestic_rate']) && is_numeric($tax['default_domestic_rate'])
            ? round((float) $tax['default_domestic_rate'], 2)
            : 23.0;
    }

    /** @return array<string, float|int> */
    private function defaultEuOssRates(): array
    {
        $tax = SqlShopShippingAndPaymentMethodRepository::loadDefaults()['tax'] ?? [];

        /** @var array<string, float|int> */
        return is_array($tax) && is_array($tax['eu_oss_rates'] ?? null) ? $tax['eu_oss_rates'] : [];
    }
}
