<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\PurchaseOrders\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Application\Service\DefaultCurrencyResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Workspace\Logistics\PurchaseOrders\Domain\Repository\PurchaseOrderCatalogReadRepositoryInterface;
use App\Modules\Workspace\Logistics\Warehouses\Domain\Enum\CatalogStockItemType;
use PDO;

/**
 * MariaDB read repository batch-loading catalog items, tax rates, and supplier security rows for Purchase Orders.
 */
final readonly class SqlPurchaseOrderCatalogReadRepository implements PurchaseOrderCatalogReadRepositoryInterface
{
    private string $prefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $raw = $tablePrefix ?? AppTier::workspace()->prefix();
        $this->prefix = TierRegistry::isValidPrefix($raw) ? $raw : AppTier::workspace()->prefix();
    }

    public function fetchCatalogReorderRows(CatalogStockItemType $itemType, array $itemIds): array
    {
        $cleanIds = array_values(array_unique(array_filter($itemIds, static fn(int $id): bool => $id > 0)));
        $rawTable = $this->prefix . $itemType->tableSuffix();
        if ($cleanIds === [] || !SqlTableSchemaHelper::tableExists($this->pdo, $rawTable)) {
            return [];
        }

        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        $catTbl = SqlIdentifierValidator::quote($rawTable);
        $nameCol = SqlIdentifierValidator::quote($itemType->nameColumn());
        $noCol = SqlIdentifierValidator::quote($itemType->numberColumn());
        $diffExpr = isset($cols['stock_min_diff'])
            ? 'c.`stock_min_diff`'
            : '(c.`stock_quantity` - c.`min_stock_level`)';

        [$supSelect, $supJoin] = $this->buildSupplierJoinFragment();
        [$taxSelect, $taxJoin] = $this->buildTaxJoinFragment();
        [$inSql, $params] = $this->buildInBindings($cleanIds, 'cid_');

        $sql = "SELECT c.`id`, c.{$noCol} AS `item_no`, c.{$nameCol} AS `item_name`, c.`sku`, c.`unit`, "
            . "c.`quantity_format`, c.`purchase_price`, c.`sales_price`, c.`stock_quantity`, "
            . "c.`min_stock_level`, {$diffExpr} AS `stock_min_diff`, c.`supplier_id`, c.`default_tax_rate_id`, "
            . "c.`owner`, c.`created_by`, c.`is_shared`, c.`shared_with`, c.`special_access`"
            . "{$supSelect}{$taxSelect} "
            . "FROM {$catTbl} c{$supJoin}{$taxJoin} "
            . "WHERE c.`id` IN ({$inSql}) AND c.`special_access` = 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[(int) $row['id']] = $row;
        }

        return $this->attachCoOwners($rawTable . '_co_owners', $rows);
    }

    public function fetchActiveSupplierSecurityRows(): array
    {
        $supRaw = $this->prefix . 'mod_suppliers_records';
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $supRaw)) {
            return [];
        }
        $supTbl = SqlIdentifierValidator::quote($supRaw);
        $stmt = $this->pdo->query(
            "SELECT `id`, `name`, `owner`, `created_by`, `is_shared`, `shared_with`, `special_access` "
            . "FROM {$supTbl} WHERE `special_access` = 1 ORDER BY `name` ASC, `id` ASC"
        );
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[(int) $row['id']] = $row;
        }

        return $this->attachCoOwners($supRaw . '_co_owners', $rows);
    }

    public function resolveTierDefaultCurrency(): string
    {
        return DefaultCurrencyResolver::resolve($this->pdo, $this->prefix, '');
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function buildSupplierJoinFragment(): array
    {
        $supRaw = $this->prefix . 'mod_suppliers_records';
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $supRaw)) {
            return [", '' AS `supplier_name`", ''];
        }
        $supTbl = SqlIdentifierValidator::quote($supRaw);

        return [
            ', COALESCE(sup.`name`, \'\') AS `supplier_name`',
            " LEFT JOIN {$supTbl} sup ON sup.`id` = c.`supplier_id` AND sup.`special_access` = 1",
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function buildTaxJoinFragment(): array
    {
        $taxRaw = $this->prefix . 'mod_tax_rates_records';
        $taxCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $taxRaw);
        if (!isset($taxCols['id'], $taxCols['rate_percent'], $taxCols['code'])) {
            return [", 0 AS `tax_percent`, '' AS `tax_code`", ''];
        }
        $taxTbl = SqlIdentifierValidator::quote($taxRaw);
        $activeClause = isset($taxCols['special_access']) ? ' AND tx.`special_access` = 1' : '';

        return [
            ', COALESCE(tx.`rate_percent`, 0) AS `tax_percent`, COALESCE(tx.`code`, \'\') AS `tax_code`',
            " LEFT JOIN {$taxTbl} tx ON tx.`id` = c.`default_tax_rate_id`{$activeClause}",
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function attachCoOwners(string $coOwnersRawTable, array $rows): array
    {
        if ($rows === [] || !SqlTableSchemaHelper::tableExists($this->pdo, $coOwnersRawTable)) {
            return $rows;
        }
        $coTbl = SqlIdentifierValidator::quote($coOwnersRawTable);
        [$inSql, $params] = $this->buildInBindings(array_keys($rows), 'co_');
        $stmt = $this->pdo->prepare(
            "SELECT `record_id`, `owner_type`, `user_id`, `structure_id` "
            . "FROM {$coTbl} WHERE `record_id` IN ({$inSql})"
        );
        $stmt->execute($params);
        $coMap = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $co) {
            $rid = (int) ($co['record_id'] ?? 0);
            $coMap[$rid][] = ($co['owner_type'] ?? 'user') === 'structure'
                ? 'structure:' . (int) ($co['structure_id'] ?? 0)
                : 'user:' . (int) ($co['user_id'] ?? 0);
        }
        foreach ($rows as $id => &$row) {
            $row['co_owners'] = $coMap[$id] ?? [];
        }
        unset($row);

        return $rows;
    }

    /**
     * @param list<int> $ids
     * @return array{0: string, 1: array<string, int>}
     */
    private function buildInBindings(array $ids, string $prefix): array
    {
        $placeholders = [];
        $params = [];
        foreach (array_values($ids) as $idx => $id) {
            $key = ':' . $prefix . $idx;
            $placeholders[] = $key;
            $params[$key] = $id;
        }

        return [implode(', ', $placeholders), $params];
    }
}
