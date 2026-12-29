<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Tax\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository\SqlCmsShippingAndPaymentMethodRepository;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\TaxRateClass;
use PDO;
use PDOException;

/**
 * Resolves destination EU OSS VAT rates per `(country_code, TaxRateClass)` and classifies cart items
 * against `#88 taxes` (`{prefix}mod_tax_rates_records`) with declarative pre-DB fallback.
 */
final readonly class EuOssTaxRateResolver
{
    private const string COUNTRY_CODE_PATTERN = '/^[A-Z]{2}$/';
    private const string SQL_ACTIVE = ' AND `is_active` = 1';
    private const string SQL_AVAILABLE = ' AND `special_access` = 1';

    public function __construct(
        private ?PDO $pdo,
        private string $ratesTable,
    ) {
    }

    /**
     * @param callable(): ?float $euConsumerRuleFallback
     */
    public function resolveForClass(
        string $countryCode,
        TaxRateClass $taxClass,
        callable $euConsumerRuleFallback,
    ): ?float {
        $cc = strtoupper(trim($countryCode));
        if (preg_match(self::COUNTRY_CODE_PATTERN, $cc) !== 1) {
            return null;
        }

        return $this->resolveTaxableChainRate($cc, $taxClass) ?? $euConsumerRuleFallback();
    }

    private function resolveTaxableChainRate(string $cc, TaxRateClass $taxClass): ?float
    {
        $resolved = null;
        foreach ($taxClass->ossFallbackChain() as $candidateClass) {
            $candidate = $this->queryDbOssRateForClass($cc, $candidateClass)
                ?? $this->lookupDeclarativeDefaultRate($cc, $candidateClass);
            if ($candidate !== null) {
                $resolved = $candidate;
                break;
            }
        }

        return $resolved;
    }

    /**
     * @param array<string, mixed> $rawItem
     */
    public function resolveItemTaxClass(
        array $rawItem,
        float $baseRate,
        float $defaultDomesticRate,
    ): TaxRateClass {
        $rawClass = $rawItem['tax_class'] ?? ($rawItem['tax_category'] ?? null);
        $explicit = is_string($rawClass) ? TaxRateClass::tryNormalize($rawClass) : null;
        if ($explicit !== null && $explicit !== TaxRateClass::STANDARD) {
            return $explicit;
        }

        $rawCode = isset($rawItem['tax_code']) && is_string($rawItem['tax_code']) ? trim($rawItem['tax_code']) : '';
        $byCode = $rawCode !== '' ? $this->queryDomesticClassByCode($rawCode) : null;
        if ($byCode !== null) {
            return $byCode;
        }

        return $this->inferItemClassFromRate($baseRate, $defaultDomesticRate, $explicit);
    }

    private function inferItemClassFromRate(
        float $baseRate,
        float $defaultDomesticRate,
        ?TaxRateClass $explicit,
    ): TaxRateClass {
        if ($baseRate <= 0.0) {
            return TaxRateClass::ZERO;
        }

        $byDomestic = $this->matchDomesticRateClass($baseRate);
        if ($byDomestic !== null && ($explicit === null || $byDomestic !== TaxRateClass::STANDARD)) {
            return $byDomestic;
        }

        $isBelowStandard = $explicit === null
            && $defaultDomesticRate > 0.0
            && $baseRate < ($defaultDomesticRate - 0.01);

        return $isBelowStandard ? TaxRateClass::REDUCED : ($explicit ?? TaxRateClass::STANDARD);
    }

    private function queryDbOssRateForClass(string $cc, TaxRateClass $taxClass): ?float
    {
        $rateCols = $this->loadRateColumns();
        if (!isset($rateCols['rate_percent']) || $this->pdo === null) {
            return null;
        }

        $byColumns = isset($rateCols['country_code'], $rateCols['tax_class'])
            ? $this->queryByCountryAndClassColumns($cc, $taxClass, $rateCols)
            : null;
        if ($byColumns !== null) {
            return $byColumns;
        }

        return isset($rateCols['tax_code']) ? $this->queryByOssTaxCode($cc, $taxClass, $rateCols) : null;
    }

    /** @param array<string, mixed> $rateCols */
    private function queryByCountryAndClassColumns(string $cc, TaxRateClass $taxClass, array $rateCols): ?float
    {
        $activeCond = isset($rateCols['is_active']) ? self::SQL_ACTIVE : '';
        $accessCond = isset($rateCols['special_access']) ? self::SQL_AVAILABLE : '';
        $sql = "SELECT `rate_percent` FROM `{$this->ratesTable}` "
            . "WHERE `country_code` = :cc AND `tax_class` = :cls{$activeCond}{$accessCond} "
            . 'ORDER BY `id` ASC LIMIT 1';

        return $this->fetchSingleRateColumn($sql, [':cc' => $cc, ':cls' => $taxClass->value]);
    }

    /** @param array<string, mixed> $rateCols */
    private function queryByOssTaxCode(string $cc, TaxRateClass $taxClass, array $rateCols): ?float
    {
        $code = 'OSS_' . $cc . $taxClass->ossCodeSuffix();
        $hasFiscal = isset($rateCols['fiscal_code']);
        $codeCond = $hasFiscal ? '(`tax_code` = :code OR `fiscal_code` = :fcode)' : '`tax_code` = :code';
        $activeCond = isset($rateCols['is_active']) ? self::SQL_ACTIVE : '';
        $accessCond = isset($rateCols['special_access']) ? self::SQL_AVAILABLE : '';
        $sql = "SELECT `rate_percent` FROM `{$this->ratesTable}` WHERE {$codeCond}{$activeCond}{$accessCond} LIMIT 1";
        $params = $hasFiscal ? [':code' => $code, ':fcode' => $code] : [':code' => $code];

        return $this->fetchSingleRateColumn($sql, $params);
    }

    /** @param array<string, string> $params */
    private function fetchSingleRateColumn(string $sql, array $params): ?float
    {
        $resolved = null;
        try {
            $stmt = $this->pdo?->prepare($sql);
            if ($stmt !== false && $stmt !== null) {
                $stmt->execute($params);
                $val = $stmt->fetchColumn();
                $resolved = $val !== false ? round(max(0.0, (float) $val), 2) : null;
            }
        } catch (PDOException $e) {
            error_log('[EuOssTaxRateResolver] fetchSingleRateColumn failed: ' . $e->getMessage());
        }

        return $resolved;
    }

    private function queryDomesticClassByCode(string $taxCode): ?TaxRateClass
    {
        $rateCols = $this->loadRateColumns();
        if (!isset($rateCols['tax_code']) || $this->pdo === null) {
            return TaxRateClass::tryNormalize($taxCode);
        }
        $select = ['`rate_percent`'];
        foreach (['tax_class', 'tax_status'] as $col) {
            if (isset($rateCols[$col])) {
                $select[] = "`{$col}`";
            }
        }
        [$codeWhere, $params] = $this->buildDomesticCodeMatchWhere($taxCode, $rateCols);
        $resolved = null;

        try {
            $stmt = $this->pdo->prepare(
                'SELECT ' . implode(', ', $select)
                . " FROM `{$this->ratesTable}` WHERE {$codeWhere} ORDER BY `id` ASC LIMIT 1"
            );
            $stmt->execute($params);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $resolved = is_array($row) ? self::classifyDomesticRow($row, null) : TaxRateClass::tryNormalize($taxCode);
        } catch (PDOException $e) {
            error_log('[EuOssTaxRateResolver] queryDomesticClassByCode failed: ' . $e->getMessage());
        }

        return $resolved;
    }

    /**
     * @param array<string, mixed> $rateCols
     * @return array{0: string, 1: array<string, string>}
     */
    private function buildDomesticCodeMatchWhere(string $taxCode, array $rateCols): array
    {
        $orParts = ['`tax_code` = :code'];
        $params = [':code' => $taxCode];
        if (isset($rateCols['einvoice_rate_code'])) {
            $orParts[] = 'LOWER(`einvoice_rate_code`) = LOWER(:ecode)';
            $params[':ecode'] = $taxCode;
        }
        if (isset($rateCols['fiscal_code'])) {
            $orParts[] = '`fiscal_code` = :fcode';
            $params[':fcode'] = $taxCode;
        }
        $conds = ['(' . implode(' OR ', $orParts) . ')'];
        if (isset($rateCols['country_code'])) {
            $conds[] = "(`country_code` IS NULL OR `country_code` = '')";
        }
        if (isset($rateCols['is_active'])) {
            $conds[] = '`is_active` = 1';
        }
        if (isset($rateCols['special_access'])) {
            $conds[] = '`special_access` = 1';
        }

        return [implode(' AND ', $conds), $params];
    }

    private function matchDomesticRateClass(float $baseRate): ?TaxRateClass
    {
        $rows = $this->loadActiveDomesticRows();
        $positiveRates = [];
        foreach ($rows as $r) {
            $pct = round((float) ($r['rate_percent'] ?? 0.0), 2);
            if ($pct > 0.0) {
                $positiveRates[sprintf('%.2f', $pct)] = $pct;
            }
        }
        rsort($positiveRates, SORT_NUMERIC);
        $rankByRateKey = [];
        foreach ($positiveRates as $idx => $pct) {
            $rankByRateKey[sprintf('%.2f', $pct)] = $idx;
        }

        $matched = null;
        foreach ($rows as $row) {
            $pct = round((float) ($row['rate_percent'] ?? 0.0), 2);
            if (abs($pct - $baseRate) < 0.01) {
                $matched = self::classifyDomesticRow($row, $rankByRateKey[sprintf('%.2f', $pct)] ?? 0);
                break;
            }
        }

        return $matched;
    }

    /** @return list<array<string, mixed>> */
    private function loadActiveDomesticRows(): array
    {
        $rateCols = $this->loadRateColumns();
        if (!isset($rateCols['rate_percent']) || $this->pdo === null) {
            return [];
        }
        $select = ['`rate_percent`'];
        foreach (['tax_code', 'tax_class', 'tax_status', 'is_default'] as $col) {
            if (isset($rateCols[$col])) {
                $select[] = "`{$col}`";
            }
        }
        $where = $this->buildDomesticWhereClauses($rateCols);
        $rows = [];

        try {
            $sql = 'SELECT ' . implode(', ', $select)
                . " FROM `{$this->ratesTable}` WHERE " . implode(' AND ', $where)
                . ' ORDER BY `rate_percent` DESC';
            $stmt = $this->pdo->query($sql);
            $rows = ($stmt !== false) ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (PDOException $e) {
            error_log('[EuOssTaxRateResolver] loadActiveDomesticRows failed: ' . $e->getMessage());
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $rateCols
     * @return list<string>
     */
    private function buildDomesticWhereClauses(array $rateCols): array
    {
        $where = ['1 = 1'];
        if (isset($rateCols['country_code'])) {
            $where[] = "(`country_code` IS NULL OR `country_code` = '')";
        }
        if (isset($rateCols['tax_code'])) {
            $where[] = "`tax_code` NOT LIKE 'OSS_%'";
        }
        if (isset($rateCols['calculation_mode'])) {
            $where[] = "`calculation_mode` NOT IN ('wht', 'margin')";
        }
        if (isset($rateCols['is_active'])) {
            $where[] = '`is_active` = 1';
        }
        if (isset($rateCols['special_access'])) {
            $where[] = '`special_access` = 1';
        }

        return $where;
    }

    /** @param array<string, mixed> $row */
    private static function classifyDomesticRow(array $row, ?int $descendingRank): TaxRateClass
    {
        $status = strtolower(trim((string) ($row['tax_status'] ?? '')));
        if ($status === 'exempt' || $status === 'zero_rated') {
            return $status === 'exempt' ? TaxRateClass::EXEMPT : TaxRateClass::ZERO;
        }

        $explicitClass = isset($row['tax_class']) && is_string($row['tax_class'])
            ? TaxRateClass::tryNormalize($row['tax_class'])
            : null;
        if ($explicitClass !== null && $explicitClass !== TaxRateClass::STANDARD) {
            return $explicitClass;
        }

        return self::classifyPositiveOrZeroRow($row, $explicitClass, $descendingRank);
    }

    /** @param array<string, mixed> $row */
    private static function classifyPositiveOrZeroRow(
        array $row,
        ?TaxRateClass $explicitClass,
        ?int $descendingRank,
    ): TaxRateClass {
        if ((float) ($row['rate_percent'] ?? 0.0) <= 0.0) {
            return TaxRateClass::ZERO;
        }
        $forceStandard = $explicitClass === TaxRateClass::STANDARD
            && isset($row['tax_class'])
            && (!empty($row['is_default']) || $descendingRank === null || $descendingRank === 0);
        if ($forceStandard) {
            return TaxRateClass::STANDARD;
        }

        return match ($descendingRank) {
            null, 0 => TaxRateClass::STANDARD,
            1 => TaxRateClass::REDUCED,
            default => TaxRateClass::SUPER_REDUCED,
        };
    }

    private function lookupDeclarativeDefaultRate(string $cc, TaxRateClass $taxClass): ?float
    {
        $taxDefaults = SqlCmsShippingAndPaymentMethodRepository::loadDefaults()['tax'] ?? [];
        if (!is_array($taxDefaults)) {
            return null;
        }

        $matrix = is_array($taxDefaults['eu_oss_rates_by_class'] ?? null)
            ? $taxDefaults['eu_oss_rates_by_class']
            : [];
        $countryMap = is_array($matrix[$cc] ?? null) ? $matrix[$cc] : [];
        $byClass = isset($countryMap[$taxClass->value]) && is_numeric($countryMap[$taxClass->value])
            ? round((float) $countryMap[$taxClass->value], 2)
            : null;
        if ($byClass !== null || $taxClass !== TaxRateClass::STANDARD) {
            return $byClass;
        }

        $flat = is_array($taxDefaults['eu_oss_rates'] ?? null) ? $taxDefaults['eu_oss_rates'] : [];

        return isset($flat[$cc]) && is_numeric($flat[$cc]) ? round((float) $flat[$cc], 2) : null;
    }

    /** @return array<string, mixed> */
    private function loadRateColumns(): array
    {
        return ($this->pdo !== null && SqlModuleCatalogReader::isRealDriver($this->pdo))
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $this->ratesTable)
            : [];
    }
}
