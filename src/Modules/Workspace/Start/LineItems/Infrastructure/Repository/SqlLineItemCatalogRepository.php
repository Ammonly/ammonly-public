<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\LineItems\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * SQL read adapter for Inventory currencies (`#87`), tax rates (`#88`), catalog entities, and document modes.
 */
final readonly class SqlLineItemCatalogRepository
{
    private const string CURRENCIES_SUFFIX = 'mod_currencies_records';
    private const string TAX_RATES_SUFFIX = 'mod_tax_rates_records';
    private const string SQL_WHERE_PREFIX = 'WHERE ';
    private const string SQL_AND_JOIN = ' AND ';

    private string $tablePrefix;

    public function __construct(private ?PDO $pdo = null, ?string $tablePrefix = null)
    {
        $this->tablePrefix = self::normalizePrefix($tablePrefix);
    }

    /** @return list<array{code: string, name: string, symbol: string, exchange_rate: float, is_base: bool}> */
    public function fetchActiveCurrencies(): array
    {
        if ($this->pdo === null || !SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return [];
        }
        foreach ($this->candidatePrefixes() as $pfx) {
            $table = SqlIdentifierValidator::assertIdentifier($pfx . self::CURRENCIES_SUFFIX);
            $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
            $rows = isset($cols['code']) ? $this->queryCurrencyRows($this->pdo, $table, $cols) : [];
            if ($rows !== []) {
                return $rows;
            }
        }
        return [];
    }

    /** @return array{id: int|null, tax_code: string|null, rate_percent: float} */
    public function fetchDefaultTaxRate(): array
    {
        $empty = ['id' => null, 'tax_code' => null, 'rate_percent' => 0.0];
        if ($this->pdo === null || !SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return $empty;
        }
        foreach ($this->candidatePrefixes() as $pfx) {
            $found = $this->queryDefaultTaxForPrefix($this->pdo, $pfx);
            if ($found !== null) {
                return $found;
            }
        }
        return $empty;
    }

    /** @return list<array{id: int, code: string, name: string, rate: float, is_default: bool}> */
    public function fetchActiveTaxRates(): array
    {
        if ($this->pdo === null || !SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return [];
        }
        foreach ($this->candidatePrefixes() as $pfx) {
            $rates = $this->queryActiveTaxesForPrefix($this->pdo, $pfx);
            if ($rates !== []) {
                return $rates;
            }
        }
        return [];
    }

    /** @return list<array{id: int, tax_code: string, tax_name: string, rate_percent: float}> */
    public function fetchAllowedItemTaxRates(string $type, int $itemId): array
    {
        if ($this->pdo === null || $itemId <= 0 || !SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return [];
        }
        [$relSuffix, $idCol] = match ($type) {
            'service' => ['rel_services_tax_rates', 'service_id'],
            'digital' => ['rel_digitals_tax_rates', 'digital_id'],
            default   => ['rel_products_tax_rates', 'product_id'],
        };
        foreach ($this->candidatePrefixes() as $pfx) {
            $rows = $this->queryAllowedItemTaxesForPrefix($this->pdo, $pfx, $relSuffix, $idCol, $itemId);
            if ($rows !== []) {
                return $rows;
            }
        }
        return [];
    }

    /** @return list<array<string, mixed>> */
    public function fetchCatalogEntityRows(
        string $tableSuffix, string $nameCol, string $defaultUnit, string $defaultQtyFormat, bool $hasBarcode
    ): array {
        if ($this->pdo === null || !SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return [];
        }
        $safeNameCol = SqlIdentifierValidator::assertIdentifier($nameCol);
        $compactCol = str_replace('_', '', $safeNameCol);
        $nameCandidates = array_values(array_unique([$safeNameCol, $compactCol, 'name', 'title', 'subject']));
        foreach ($this->candidatePrefixes() as $pfx) {
            $entityTable = SqlIdentifierValidator::assertIdentifier($pfx . $tableSuffix);
            $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $entityTable);
            foreach ($nameCandidates as $candCol) {
                if (isset($cols['id'], $cols[$candCol]) && SqlIdentifierValidator::isValid($candCol)) {
                    return $this->queryCatalogEntityTable($this->pdo, $pfx, $entityTable, $cols, [
                        'name_col' => $candCol, 'unit' => $defaultUnit,
                        'qty_format' => $defaultQtyFormat, 'has_barcode' => $hasBarcode,
                    ]);
                }
            }
        }
        return [];
    }

    /** @return array{discount_mode: string, tax_mode: string, currency_mode: string} */
    public function fetchRecordModes(string $tableName, int $recordId): array
    {
        $modes = ['discount_mode' => 'global', 'tax_mode' => 'global', 'currency_mode' => 'global'];
        if (
            $recordId <= 0 || $this->pdo === null || $tableName === ''
            || !SqlIdentifierValidator::isValid($tableName) || !SqlModuleCatalogReader::isRealDriver($this->pdo)
        ) {
            return $modes;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
        $present = array_values(array_intersect(['discount_mode', 'tax_mode', 'currency_mode'], array_keys($cols)));
        if ($present === []) {
            return $modes;
        }
        $selectCols = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $present));
        try {
            $stmt = $this->pdo->prepare("SELECT {$selectCols} FROM `{$tableName}` WHERE `id` = :id LIMIT 1");
            $stmt->execute([':id' => $recordId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                foreach ($present as $col) {
                    $modes[$col] = (string) ($row[$col] ?? 'global');
                }
            }
        } catch (PDOException $e) {
            error_log('[SqlLineItemCatalogRepository::fetchRecordModes] ' . $e->getMessage());
        }
        return $modes;
    }

    /** @return array{id: int, tax_code: string|null, rate_percent: float}|null */
    private function queryDefaultTaxForPrefix(PDO $pdo, string $pfx): ?array
    {
        $table = SqlIdentifierValidator::assertIdentifier($pfx . self::TAX_RATES_SUFFIX);
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
        if (!isset($cols['id'], $cols['rate_percent'], $cols['is_default'])) {
            return null;
        }
        $codeSelect = isset($cols['tax_code']) ? '`tax_code`' : 'NULL AS `tax_code`';
        $activeWhere = (isset($cols['is_active']) ? ' AND `is_active` = 1' : '')
            . (isset($cols['special_access']) ? ' AND `special_access` = 1' : '');
        try {
            $stmt = $pdo->query(
                "SELECT `id`, {$codeSelect}, `rate_percent` FROM `{$table}` "
                . "WHERE `is_default` = 1{$activeWhere} ORDER BY `id` ASC LIMIT 1"
            );
            $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
            $taxCode = is_array($row) && !empty($row['tax_code']) ? (string) $row['tax_code'] : null;

            return is_array($row) ? [
                'id' => (int) $row['id'], 'tax_code' => $taxCode,
                'rate_percent' => (float) ($row['rate_percent'] ?? 0.0),
            ] : null;
        } catch (PDOException $e) {
            error_log('[SqlLineItemCatalogRepository::queryDefaultTaxForPrefix] ' . $e->getMessage());
            return null;
        }
    }

    /** @return list<array{id: int, code: string, name: string, rate: float, is_default: bool}> */
    private function queryActiveTaxesForPrefix(PDO $pdo, string $pfx): array
    {
        $table = SqlIdentifierValidator::assertIdentifier($pfx . self::TAX_RATES_SUFFIX);
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
        if (!isset($cols['id'], $cols['rate_percent'])) {
            return [];
        }
        $codeCol = isset($cols['tax_code']) ? '`tax_code`' : "'' AS `tax_code`";
        $nameCol = isset($cols['tax_name']) ? '`tax_name`' : "'' AS `tax_name`";
        $defCol = isset($cols['is_default']) ? '`is_default`' : '0 AS `is_default`';
        $whereParts = array_values(array_filter([
            isset($cols['is_active']) ? '`is_active` = 1' : null,
            isset($cols['special_access']) ? '`special_access` = 1' : null,
        ]));
        $where = $whereParts !== [] ? self::SQL_WHERE_PREFIX . implode(self::SQL_AND_JOIN, $whereParts) : '';
        try {
            $stmt = $pdo->query(
                "SELECT `id`, {$codeCol}, {$nameCol}, `rate_percent`, {$defCol} FROM `{$table}` {$where} "
                . 'ORDER BY `rate_percent` DESC, `id` ASC'
            );
            return array_map(static fn(array $r): array => [
                'id' => (int) $r['id'], 'code' => (string) ($r['tax_code'] ?? ''),
                'name' => (string) ($r['tax_name'] ?? ''), 'rate' => (float) ($r['rate_percent'] ?? 0.0),
                'is_default' => !empty($r['is_default']),
            ], $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : []);
        } catch (PDOException $e) {
            error_log('[SqlLineItemCatalogRepository::queryActiveTaxesForPrefix] ' . $e->getMessage());
            return [];
        }
    }

    /** @return list<array{id: int, tax_code: string, tax_name: string, rate_percent: float}> */
    private function queryAllowedItemTaxesForPrefix(
        PDO $pdo, string $pfx, string $relSuffix, string $idCol, int $itemId
    ): array {
        $relTable = SqlIdentifierValidator::assertIdentifier($pfx . $relSuffix);
        $taxTable = SqlIdentifierValidator::assertIdentifier($pfx . self::TAX_RATES_SUFFIX);
        $relCols = SqlTableSchemaHelper::getTableColumns($pdo, $relTable);
        $taxCols = SqlTableSchemaHelper::getTableColumns($pdo, $taxTable);
        if (!isset($relCols[$idCol], $relCols['tax_rate_id'], $taxCols['id'], $taxCols['rate_percent'])) {
            return [];
        }
        $activeWhere = (isset($taxCols['is_active']) ? ' AND tx.`is_active` = 1' : '')
            . (isset($taxCols['special_access']) ? ' AND tx.`special_access` = 1' : '');
        try {
            $stmt = $pdo->prepare(
                "SELECT tx.`id`, tx.`tax_code`, tx.`tax_name`, tx.`rate_percent` FROM `{$relTable}` r "
                . "INNER JOIN `{$taxTable}` tx ON tx.`id` = r.`tax_rate_id` "
                . "WHERE r.`{$idCol}` = :item_id{$activeWhere} ORDER BY tx.`rate_percent` DESC"
            );
            $stmt->execute([':item_id' => $itemId]);

            return array_map(static fn(array $r): array => [
                'id' => (int) $r['id'], 'tax_code' => (string) ($r['tax_code'] ?? ''),
                'tax_name' => (string) ($r['tax_name'] ?? ''), 'rate_percent' => (float) ($r['rate_percent'] ?? 0.0),
            ], $stmt->fetchAll(PDO::FETCH_ASSOC));
        } catch (PDOException $e) {
            error_log('[SqlLineItemCatalogRepository::queryAllowedItemTaxesForPrefix] ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @param array<string, mixed> $cols
     * @return list<array{code: string, name: string, symbol: string, exchange_rate: float, is_base: bool}>
     */
    private function queryCurrencyRows(PDO $pdo, string $table, array $cols): array
    {
        $nameExpr = isset($cols['name']) ? '`name`' : '`code` AS `name`';
        $symbolExpr = isset($cols['symbol']) ? '`symbol`' : '`code` AS `symbol`';
        $rateExpr = isset($cols['exchange_rate']) ? '`exchange_rate`' : '1.0 AS `exchange_rate`';
        $baseExpr = isset($cols['is_base']) ? '`is_base`' : '0 AS `is_base`';
        $whereParts = array_values(array_filter([
            isset($cols['is_active']) ? '`is_active` = 1' : null,
            isset($cols['special_access']) ? '`special_access` = 1' : null,
        ]));
        $whereSql = $whereParts !== [] ? self::SQL_WHERE_PREFIX . implode(self::SQL_AND_JOIN, $whereParts) : '';
        $orderSql = implode(', ', array_values(array_filter([
            isset($cols['is_base']) ? '`is_base` DESC' : null,
            isset($cols['sort_order']) ? '`sort_order` ASC' : null,
            '`code` ASC',
        ])));
        try {
            $stmt = $pdo->query(
                "SELECT `code`, {$nameExpr}, {$symbolExpr}, {$rateExpr}, {$baseExpr} FROM `{$table}` "
                . "{$whereSql} ORDER BY {$orderSql}"
            );
            $mapped = [];
            foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
                $code = strtoupper(trim((string) ($r['code'] ?? '')));
                if ($code !== '') {
                    $mapped[] = [
                        'code' => $code, 'name' => (string) ($r['name'] ?? $code),
                        'symbol' => (string) ($r['symbol'] ?? $code),
                        'exchange_rate' => (float) ($r['exchange_rate'] ?? 1.0), 'is_base' => !empty($r['is_base']),
                    ];
                }
            }
            return $mapped;
        } catch (PDOException $e) {
            error_log('[SqlLineItemCatalogRepository::queryCurrencyRows] ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @param array<string, mixed> $cols
     * @param array{name_col: string, unit: string, qty_format: string, has_barcode: bool} $spec
     * @return list<array<string, mixed>>
     */
    private function queryCatalogEntityTable(
        PDO $pdo, string $pfx, string $entityTable, array $cols, array $spec,
    ): array {
        $defaultTax = $this->fetchDefaultTaxRate();
        $taxTable = SqlIdentifierValidator::assertIdentifier($pfx . self::TAX_RATES_SUFFIX);
        $taxCols = SqlTableSchemaHelper::getTableColumns($pdo, $taxTable);
        $canJoinTax = isset($cols['default_tax_rate_id'], $taxCols['id'], $taxCols['rate_percent']);
        $limit = RuntimeSettingResolver::getInt('line_items_catalog_picker_limit', $pdo, $pfx, 500);
        try {
            $stmt = $pdo->prepare(
                self::buildCatalogEntitySql($entityTable, $taxTable, $cols, $taxCols, $spec, $canJoinTax, $limit)
            );
            $stmt->execute([':unit' => $spec['unit'], ':qty_format' => $spec['qty_format']]);
            return self::hydrateCatalogEntityTax($stmt->fetchAll(PDO::FETCH_ASSOC), $defaultTax);
        } catch (PDOException $e) {
            error_log('[SqlLineItemCatalogRepository::queryCatalogEntityTable] ' . $e->getMessage());
            return [];
        }
    }

    private static function buildCatalogEntitySql(
        string $entityTable, string $taxTable, array $cols, array $taxCols,
        array $spec, bool $canJoinTax, int $limit = 50,
    ): string {
        $safeNameCol = $spec['name_col'];
        $safeLimit = max(1, min(500, $limit));
        $optStr = static fn(string $c): string => isset($cols[$c]) ? "COALESCE(e.`{$c}`, '')" : "''";
        $optNum = static fn(string $c, string $d): string => isset($cols[$c]) ? "COALESCE(e.`{$c}`, {$d})" : $d;
        $barcodeExpr = ($spec['has_barcode'] && isset($cols['barcode'])) ? $optStr('barcode') : "''";
        $selectBase = sprintf(
            "e.`id`, e.`%s` AS `name`, %s AS `sku`, %s AS `price`, %s AS `purchase_price`, "
            . "%s AS `stock_quantity`, %s AS `min_stock_level`, "
            . "%s AS `unit`, %s AS `quantity_format`, %s AS `barcode`, "
            . "%s AS `pkwiu`, %s AS `cn_code`, %s AS `gtu_code`, %s AS `is_mpp_annex15`",
            $safeNameCol,
            $optStr('sku'),
            $optNum('sales_price', '0.00'),
            $optNum('purchase_price', '0.00'),
            $optNum('stock_quantity', '0.0000'),
            $optNum('min_stock_level', '0.0000'),
            isset($cols['unit']) ? "COALESCE(NULLIF(TRIM(e.`unit`), ''), :unit)" : ':unit',
            $optNum('quantity_format', ':qty_format'),
            $barcodeExpr,
            $optStr('pkwiu'),
            $optStr('cn_code'),
            $optStr('gtu_code'),
            $optNum('is_mpp_annex15', '0')
        );
        $whereParts = array_values(array_filter([
            isset($cols['special_access']) ? 'e.`special_access` = 1' : null,
            isset($cols['is_for_sale']) ? 'e.`is_for_sale` = 1' : null,
        ]));
        $whereSql = $whereParts !== [] ? self::SQL_WHERE_PREFIX . implode(self::SQL_AND_JOIN, $whereParts) : '';
        $taxJoinCond = (isset($taxCols['is_active']) ? ' AND tx.`is_active` = 1' : '')
            . (isset($taxCols['special_access']) ? ' AND tx.`special_access` = 1' : '');

        return $canJoinTax
            ? "SELECT {$selectBase}, e.`default_tax_rate_id`, tx.`rate_percent` AS `joined_tax_percent`, "
                . "tx.`tax_code` AS `joined_tax_code` FROM `{$entityTable}` e "
                . "LEFT JOIN `{$taxTable}` tx ON tx.`id` = e.`default_tax_rate_id`{$taxJoinCond} "
                . "{$whereSql} ORDER BY e.`{$safeNameCol}` ASC LIMIT {$safeLimit}"
            : "SELECT {$selectBase} FROM `{$entityTable}` e "
                . "{$whereSql} ORDER BY e.`{$safeNameCol}` ASC LIMIT {$safeLimit}";
    }

    private static function hydrateCatalogEntityTax(array $rows, array $defaultTax): array
    {
        foreach ($rows as &$r) {
            $hasJoined = isset($r['joined_tax_percent']) && is_numeric($r['joined_tax_percent']);
            $r['tax_percent'] = $hasJoined ? (float) $r['joined_tax_percent'] : $defaultTax['rate_percent'];
            $r['tax_id'] = !empty($r['default_tax_rate_id']) ? (int) $r['default_tax_rate_id'] : $defaultTax['id'];
            $r['tax_code'] = !empty($r['joined_tax_code']) ? (string) $r['joined_tax_code'] : $defaultTax['tax_code'];
        }
        unset($r);
        return $rows;
    }

    /** @return list<string> */
    private function candidatePrefixes(): array { return [$this->tablePrefix]; }

    private static function normalizePrefix(?string $prefix): string
    {
        $trimmed = trim((string) ($prefix ?? ''));
        if ($trimmed === '') {
            return (new TierPrefixResolver())->resolvePrefix();
        }
        $candidate = rtrim($trimmed, '_') . '_';

        return \App\Core\Tier\Domain\Service\TierRegistry::isValidPrefix($candidate)
            ? $candidate
            : (new TierPrefixResolver())->resolvePrefix();
    }
}
