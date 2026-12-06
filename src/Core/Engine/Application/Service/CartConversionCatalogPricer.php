<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Exception\RecordConversionException;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Recalculates cart line item prices and taxes against the live catalog on conversion,
 * batch-loading referenced catalog records per table and rejecting unavailable or non-for-sale items.
 */
final readonly class CartConversionCatalogPricer
{
    private const int MAX_IDS_PER_CHUNK = 500;
    private const array ENTITY_TABLE_MAP = [
        'product'  => 'mod_products_records',
        'products' => 'mod_products_records',
        'service'  => 'mod_services_records',
        'services' => 'mod_services_records',
        'digital'  => 'mod_digitals_records',
        'digitals' => 'mod_digitals_records',
    ];

    private InventoryCalculationService $calculator;
    private string $tablePrefix;

    public function __construct(
        ?InventoryCalculationService $calculator = null,
        ?string $tablePrefix = null,
    ) {
        $this->calculator = $calculator ?? new InventoryCalculationService();
        $this->tablePrefix = $this->resolveValidatedPrefix($tablePrefix);
    }

    /**
     * Prepares normalized line items and header summary for Cart conversions.
     *
     * @param array<int, array<string, mixed>> $rawItems
     * @return array{items: array<int, array<string, mixed>>, summary: array<string, mixed>}
     * @throws RecordConversionException When a referenced catalog item is hidden, archived, deleted, or not for sale.
     */
    public function prepareCartItems(
        ?PDO $pdo,
        array $rawItems,
        string $currencyCode,
        float $exchangeRate,
        bool $recalculateCatalogPrices = true
    ): array {
        $catalogRowsByTable = ($recalculateCatalogPrices && $pdo !== null && SqlModuleCatalogReader::isRealDriver($pdo))
            ? $this->batchLoadCatalogItems($pdo, $rawItems)
            : [];

        $normalized = [];
        foreach ($rawItems as $item) {
            if ($recalculateCatalogPrices && $pdo !== null && SqlModuleCatalogReader::isRealDriver($pdo)) {
                $item = $this->applyCatalogRowOrReject($item, $catalogRowsByTable);
            }
            $normalized[] = $item;
        }

        return $this->calculator->calculateItemsSummary(
            $normalized,
            $currencyCode !== '' ? $currencyCode : 'PLN',
            $exchangeRate > 0.0 ? $exchangeRate : 1.0,
            true,
            true,
            true,
            []
        );
    }

    /**
     * Collects referenced catalog IDs grouped by physical table and loads each table in a single batch query.
     *
     * @param array<int, array<string, mixed>> $rawItems
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function batchLoadCatalogItems(PDO $pdo, array $rawItems): array
    {
        $idsByTable = [];
        foreach ($rawItems as $item) {
            [$table, $entityId] = $this->resolveItemCatalogTarget($item);
            if ($table !== null && $entityId > 0) {
                $idsByTable[$table][$entityId] = $entityId;
            }
        }

        $loaded = [];
        foreach ($idsByTable as $table => $idMap) {
            $loaded[$table] = $this->fetchCatalogBatchForTable($pdo, $table, array_values($idMap));
        }

        return $loaded;
    }

    /**
     * @param array<string, mixed>                             $item
     * @param array<string, array<int, array<string, mixed>>>  $catalogRowsByTable
     * @return array<string, mixed>
     */
    private function applyCatalogRowOrReject(array $item, array $catalogRowsByTable): array
    {
        $rawType = strtolower(trim((string) ($item['item_type'] ?? 'product')));
        [$table, $entityId] = $this->resolveItemCatalogTarget($item);
        if ($table === null || $entityId <= 0) {
            return $item;
        }

        $catalogRow = $catalogRowsByTable[$table][$entityId] ?? null;
        if ($catalogRow === null) {
            throw new RecordConversionException(
                sprintf('Catalog item %s #%d is not available for sale.', $rawType, $entityId)
            );
        }

        return $this->mergeCatalogPricing($item, $catalogRow);
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed> $catalogRow
     * @return array<string, mixed>
     */
    private function mergeCatalogPricing(array $item, array $catalogRow): array
    {
        $item['unit_price'] = (float) ($catalogRow['sales_price'] ?? $item['unit_price'] ?? 0.0);
        if (isset($catalogRow['purchase_price'])) {
            $item['purchase_cost'] = (float) $catalogRow['purchase_price'];
        }
        if (!empty($catalogRow['unit'])) {
            $item['unit'] = (string) $catalogRow['unit'];
        }
        if (!empty($catalogRow['quantity_format'])) {
            $item['quantity_format'] = (string) $catalogRow['quantity_format'];
        }
        if (!empty($catalogRow['default_tax_rate_id'])) {
            $item['tax_rate_id'] = (int) $catalogRow['default_tax_rate_id'];
        }
        if (isset($catalogRow['tax_percent'])) {
            $item['tax_percent'] = (float) $catalogRow['tax_percent'];
        }
        if (!empty($catalogRow['tax_code'])) {
            $item['tax_code'] = (string) $catalogRow['tax_code'];
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $item
     * @return array{0: string|null, 1: int}
     */
    private function resolveItemCatalogTarget(array $item): array
    {
        $rawType = strtolower(trim((string) ($item['item_type'] ?? 'product')));
        $suffix = self::ENTITY_TABLE_MAP[$rawType] ?? null;
        $fallbackId = !empty($item['product_id']) ? (int) $item['product_id'] : 0;
        $entityId = !empty($item['item_id']) ? (int) $item['item_id'] : $fallbackId;

        return [$suffix !== null ? $this->tablePrefix . $suffix : null, $entityId];
    }

    /**
     * @param list<int> $entityIds
     * @return array<int, array<string, mixed>>
     */
    private function fetchCatalogBatchForTable(PDO $pdo, string $entityTable, array $entityIds): array
    {
        $tableCols = SqlTableSchemaHelper::getTableColumns($pdo, $entityTable);
        if ($tableCols === []) {
            return [];
        }

        $quotedTable = SqlIdentifierValidator::quote($entityTable);
        $taxTableName = $this->tablePrefix . 'mod_tax_rates_records';
        $taxCols = SqlTableSchemaHelper::getTableColumns($pdo, $taxTableName);
        $hasTaxJoin = isset($taxCols['id'], $taxCols['rate_percent'], $taxCols['code']);
        $requireForSale = isset($tableCols['is_for_sale']) || $this->tablePrefix === AppTier::shop()->prefix();

        $selectSql = $this->buildCatalogSelectHead($quotedTable, $taxTableName, $hasTaxJoin, $taxCols);
        $filterSql = ' AND e.`special_access` = 1' . ($requireForSale ? ' AND e.`is_for_sale` = 1' : '');

        return $this->executeCatalogBatchQuery($pdo, $selectSql, $filterSql, $entityIds);
    }

    /** @param array<string, mixed> $taxCols */
    private function buildCatalogSelectHead(
        string $quotedTable,
        string $taxTableName,
        bool $hasTaxJoin,
        array $taxCols,
    ): string {
        $baseCols = 'e.`id`, e.`sales_price`, e.`purchase_price`, e.`unit`, '
            . 'e.`quantity_format`, e.`default_tax_rate_id`';
        if (!$hasTaxJoin) {
            return "SELECT {$baseCols} FROM {$quotedTable} e WHERE e.`id` IN ";
        }

        $quotedTaxTable = SqlIdentifierValidator::quote($taxTableName);
        $taxActiveClause = isset($taxCols['special_access']) ? ' AND tx.`special_access` = 1' : '';

        return "SELECT {$baseCols}, tx.`rate_percent` AS `tax_percent`, tx.`code` AS `tax_code` "
            . "FROM {$quotedTable} e "
            . "LEFT JOIN {$quotedTaxTable} tx ON tx.`id` = e.`default_tax_rate_id`{$taxActiveClause} "
            . 'WHERE e.`id` IN ';
    }

    /**
     * @param list<int> $entityIds
     * @return array<int, array<string, mixed>>
     */
    private function executeCatalogBatchQuery(
        PDO $pdo,
        string $selectSql,
        string $filterSql,
        array $entityIds,
    ): array {
        $rowsById = [];
        try {
            foreach (array_chunk($entityIds, self::MAX_IDS_PER_CHUNK) as $chunk) {
                $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
                $stmt = $pdo->prepare($selectSql . "({$placeholders})" . $filterSql);
                if ($stmt === false) {
                    continue;
                }
                $stmt->execute($chunk);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $id = (int) ($row['id'] ?? 0);
                    if ($id > 0) {
                        $rowsById[$id] = $row;
                    }
                }
                $stmt->closeCursor();
            }
        } catch (PDOException $e) {
            error_log('[CartConversionCatalogPricer] catalog batch lookup failed: ' . $e->getMessage());
            throw new RecordConversionException('Failed to verify catalog pricing.', 0, $e);
        }

        return $rowsById;
    }

    private function resolveValidatedPrefix(?string $tablePrefix): string
    {
        if ($tablePrefix !== null && trim($tablePrefix) !== '') {
            $candidate = trim($tablePrefix);
            if (!TierRegistry::isValidPrefix((string) ($candidate))) {
                throw new InvalidArgumentException(sprintf('Invalid catalog table prefix "%s".', $candidate));
            }

            return $candidate;
        }
        $resolved = trim((new TierPrefixResolver())->resolvePrefix('crm'));

        return TierRegistry::isValidPrefix((string) ($resolved)) ? $resolved : AppTier::crm()->prefix();
    }
}
