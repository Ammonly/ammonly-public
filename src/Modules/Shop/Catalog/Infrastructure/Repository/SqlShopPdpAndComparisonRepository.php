<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * PDO repository for PDP 2.0 merchandising (`volume_price_tiers`, `cpq_schema_json`, `#101 KnowledgeBase`,
 * `s_mod_stock_alerts_records`), GPSR `#96 Suppliers` compliance, and `/shop/compare` batch attributes.
 */
final readonly class SqlShopPdpAndComparisonRepository
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? AppTier::shop()->prefix();
    }

    /** @return list<array<string, mixed>> */
    public function fetchVolumePriceTiers(int $productId): array
    {
        $priceTiersTable = $this->tablePrefix . 'mod_product_price_tiers_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $priceTiersTable) === []) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT `min_quantity`, `unit_price_net`, `unit_price_gross`, `discount_percent` '
            . "FROM `{$priceTiersTable}` "
            . 'WHERE `product_id` = :pid AND `special_access` = 1 ORDER BY `min_quantity` ASC'
        );
        $stmt->execute([':pid' => $productId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function fetchProductCpqSchemaJson(int $productId): string
    {
        $productsTable = $this->productsTable();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $productsTable);
        if (!isset($cols['cpq_schema_json'])) {
            return '';
        }
        $stmt = $this->pdo->prepare("SELECT `cpq_schema_json` FROM `{$productsTable}` WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $productId]);
        $raw = $stmt->fetchColumn();

        return is_string($raw) ? trim($raw) : '';
    }

    /** @return list<array<string, mixed>> */
    public function fetchLinkedKnowledgeBaseArticles(?int $crmProductId, ?int $shopProductId = null): array
    {
        $kbTable = $this->tablePrefix . 'mod_kb_articles_records';
        $kbCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $kbTable);
        if (!isset($kbCols['title'])) {
            return [];
        }
        $clauses = [];
        $params = [];
        if ($shopProductId !== null && $shopProductId > 0 && isset($kbCols['product_id'])) {
            $clauses[] = '`product_id` = :spid';
            $params[':spid'] = $shopProductId;
        }
        if ($crmProductId !== null && $crmProductId > 0 && isset($kbCols['crm_product_id'])) {
            $clauses[] = '`crm_product_id` = :cpid';
            $params[':cpid'] = $crmProductId;
        }
        if ($clauses === []) {
            return [];
        }
        $summaryCol = isset($kbCols['summary']) ? '`summary`' : "'' AS `summary`";
        $whereSql = implode(' OR ', $clauses);
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `article_no`, `title`, {$summaryCol} FROM `{$kbTable}` "
            . "WHERE ({$whereSql}) AND `special_access` = 1 ORDER BY `id` DESC LIMIT 6"
        );
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function upsertBackInStockAlert(
        int $productId,
        string $email,
        ?int $variantId,
        string $lang
    ): bool {
        $alertsTable = $this->tablePrefix . 'mod_stock_alerts_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $alertsTable);
        if ($cols === []) {
            return false;
        }
        $tbl = '`' . $alertsTable . '`';
        $resetNotifiedAt = isset($cols['notified_at']) ? ', `notified_at` = NULL' : '';
        $resetAccess = isset($cols['special_access']) ? ', `special_access` = 1' : '';
        $isSqlite = ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';

        if ($isSqlite) {
            $sql = "INSERT INTO {$tbl} (`product_id`, `variant_id`, `email`, `language_code`) "
                . 'VALUES (:pid, :vid, :em, :lang) '
                . 'ON CONFLICT(`product_id`, `email`) DO UPDATE SET '
                . "`is_notified` = 0{$resetNotifiedAt}, `variant_id` = excluded.`variant_id`, "
                . "`language_code` = excluded.`language_code`{$resetAccess}";
        } else {
            $sql = "INSERT INTO {$tbl} (`product_id`, `variant_id`, `email`, `language_code`) "
                . 'VALUES (:pid, :vid, :em, :lang) '
                . 'ON DUPLICATE KEY UPDATE '
                . "`is_notified` = 0{$resetNotifiedAt}, `variant_id` = VALUES(`variant_id`), "
                . "`language_code` = VALUES(`language_code`){$resetAccess}";
        }

        try {
            $this->pdo->prepare($sql)->execute([
                ':pid'  => $productId,
                ':vid'  => $variantId,
                ':em'   => $email,
                ':lang' => $lang,
            ]);
        } catch (\PDOException) {
            // Fallback for test SQLite schemas lacking UNIQUE(product_id, email)
            $upd = $this->pdo->prepare(
                "UPDATE {$tbl} SET `is_notified` = 0{$resetNotifiedAt}, `variant_id` = :vid, "
                . "`language_code` = :lang{$resetAccess} WHERE `product_id` = :pid AND `email` = :em"
            );
            $upd->execute([':vid' => $variantId, ':lang' => $lang, ':pid' => $productId, ':em' => $email]);
            if ($upd->rowCount() === 0) {
                $this->pdo->prepare(
                    "INSERT INTO {$tbl} (`product_id`, `variant_id`, `email`, `language_code`) "
                    . 'VALUES (:pid, :vid, :em, :lang)'
                )->execute([':pid' => $productId, ':vid' => $variantId, ':em' => $email, ':lang' => $lang]);
            }
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function fetchProductGpsrExtendedRow(int $productId): array
    {
        $productsTable = $this->productsTable();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $productsTable);
        $wanted = [
            'regular_price_gross', 'unit_price_factor', 'unit_price_base',
            'is_digital_or_custom', 'gpsr_safety_warnings', 'ce_certificate_url',
        ];
        $present = array_values(array_filter($wanted, static fn(string $c): bool => isset($cols[$c])));
        if ($present === []) {
            return [];
        }
        $select = '`' . implode('`, `', $present) . '`';
        $stmt = $this->pdo->prepare("SELECT {$select} FROM `{$productsTable}` WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $productId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }

    /** @return array<string, mixed> */
    public function fetchSupplierGpsrRow(int $supplierId): array
    {
        $suppliersTable = $this->tablePrefix . 'mod_suppliers_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $suppliersTable);
        $wanted = [
            'name', 'website', 'email', 'postal_address', 'country_code',
            'eu_responsible_name', 'eu_responsible_address', 'eu_responsible_email', 'safety_info',
        ];
        $present = array_values(array_filter($wanted, static fn(string $c): bool => isset($cols[$c])));
        if ($present === []) {
            return [];
        }
        $select = '`' . implode('`, `', $present) . '`';
        $stmt = $this->pdo->prepare("SELECT {$select} FROM `{$suppliersTable}` WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }

    /**
     * @param list<int> $productIds
     * @return list<array<string, mixed>>
     */
    public function fetchProductAttributesByProductIds(array $productIds): array
    {
        $attributesTable = $this->tablePrefix . 'mod_product_attributes_records';
        if ($productIds === [] || SqlTableSchemaHelper::getTableColumns($this->pdo, $attributesTable) === []) {
            return [];
        }
        $placeholders = [];
        $params = [];
        foreach ($productIds as $idx => $id) {
            $k = ':p' . $idx;
            $placeholders[] = $k;
            $params[$k] = $id;
        }
        $inSql = implode(', ', $placeholders);
        $stmt = $this->pdo->prepare(
            'SELECT `product_id`, `attribute_name`, `options_json` '
            . "FROM `{$attributesTable}` WHERE `product_id` IN ({$inSql}) "
            . 'ORDER BY `sort_order` ASC'
        );
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function fetchMinOmnibusPrice30d(
        int $productId,
        ?int $variantId,
        string $currency,
        string $cutoff
    ): ?float {
        $stmt = $this->pdo->prepare(
            'SELECT MIN(`price_gross`) AS `min_price` '
            . 'FROM `' . $this->priceHistoryTable() . '` '
            . 'WHERE `product_id` = :pid '
            . 'AND ((:vid IS NULL AND `variant_id` IS NULL) OR `variant_id` = :vid2) '
            . 'AND `currency` = :cur '
            . 'AND (`valid_to` IS NULL OR `valid_to` >= :cutoff)'
        );
        $stmt->execute([
            ':pid'    => $productId,
            ':vid'    => $variantId,
            ':vid2'   => $variantId,
            ':cur'    => $currency,
            ':cutoff' => $cutoff,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) && $row['min_price'] !== null ? (float) $row['min_price'] : null;
    }

    /**
     * @param list<int> $productIds
     * @return array<int, float>
     */
    public function fetchBatchMinOmnibusPrices30d(array $productIds, string $currency, string $cutoff): array
    {
        $placeholders = [];
        $params = [':cur' => $currency, ':cutoff' => $cutoff];
        foreach (array_values(array_unique($productIds)) as $idx => $pid) {
            $k = ':p' . $idx;
            $placeholders[] = $k;
            $params[$k] = $pid;
        }
        $inSql = implode(', ', $placeholders);
        $stmt = $this->pdo->prepare(
            'SELECT `product_id`, MIN(`price_gross`) AS `min_price` '
            . 'FROM `' . $this->priceHistoryTable() . '` '
            . "WHERE `product_id` IN ({$inSql}) AND `variant_id` IS NULL AND `currency` = :cur "
            . 'AND (`valid_to` IS NULL OR `valid_to` >= :cutoff) '
            . 'GROUP BY `product_id`'
        );
        $stmt->execute($params);
        $mins = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['min_price'] !== null) {
                $mins[(int) $r['product_id']] = (float) $r['min_price'];
            }
        }

        return $mins;
    }

    public function recordPriceHistorySnapshot(
        int $productId,
        ?int $variantId,
        float $net,
        float $gross,
        string $currency,
        ?int $userId,
        string $now
    ): void {
        $historyTable = $this->priceHistoryTable();
        $this->pdo->prepare(
            "UPDATE `{$historyTable}` "
            . 'SET `valid_to` = :now '
            . 'WHERE `product_id` = :pid '
            . 'AND ((:vid IS NULL AND `variant_id` IS NULL) OR `variant_id` = :vid2) '
            . 'AND `valid_to` IS NULL'
        )->execute([
            ':now'  => $now,
            ':pid'  => $productId,
            ':vid'  => $variantId,
            ':vid2' => $variantId,
        ]);

        $this->pdo->prepare(
            "INSERT INTO `{$historyTable}` "
            . '(`product_id`, `variant_id`, `price_net`, `price_gross`, `currency`, `valid_from`, `created_by`) '
            . 'VALUES (:pid, :vid, :net, :gross, :cur, :now, :uid)'
        )->execute([
            ':pid'   => $productId,
            ':vid'   => $variantId,
            ':net'   => round($net, 2),
            ':gross' => round($gross, 2),
            ':cur'   => strtoupper($currency),
            ':now'   => $now,
            ':uid'   => $userId,
        ]);
    }

    private function productsTable(): string
    {
        return $this->tablePrefix . 'mod_products_records';
    }

    private function priceHistoryTable(): string
    {
        return $this->tablePrefix . 'mod_price_history_records';
    }
}
