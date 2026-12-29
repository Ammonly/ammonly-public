<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use DateTimeImmutable;
use PDO;

/**
 * Infrastructure PDO repository persisting SmartSearch 2.0 index rows (`s_mod_search_documents`)
 * and marking restocked Back-in-Stock alerts (`s_mod_stock_alerts_records`).
 */
final readonly class SqlCmsSearchDocumentIndexRepository
{
    private const string SQL_DT_FMT = 'Y-m-d H:i:s';

    public function isSearchDocumentTableAvailable(PDO $pdo, string $prefix): bool
    {
        return SqlTableSchemaHelper::getTableColumns($pdo, $prefix . 'mod_search_documents') !== [];
    }

    /**
     * @param list<array<string, mixed>> $documents
     */
    public function replaceAllDocuments(PDO $pdo, string $prefix, array $documents): int
    {
        if (!$this->isSearchDocumentTableAvailable($pdo, $prefix)) {
            return 0;
        }
        $docTable = SqlIdentifierValidator::quote($prefix . 'mod_search_documents');
        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }
        try {
            $pdo->exec("DELETE FROM {$docTable}");
            $count = $this->insertDocumentsInChunks($pdo, $docTable, $documents);
            if ($startedTx) {
                $pdo->commit();
            }

            return $count;
        } catch (\Exception $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @param list<array<string, mixed>> $documents */
    private function insertDocumentsInChunks(PDO $pdo, string $docTable, array $documents): int
    {
        if ($documents === []) {
            return 0;
        }
        $keys = [
            ':et', ':eid', ':lang', ':cat', ':tit', ':slg', ':sum', ':norm',
            ':sku', ':bar', ':brd', ':thm', ':prc', ':cur', ':avl', ':bst',
        ];
        $rowPh = '(' . implode(', ', array_fill(0, count($keys), '?')) . ', 1)';
        $colsSql = '(`entity_type`, `entity_id`, `language_code`, `category_id`, `title`, `slug`, `summary`, '
            . '`normalized_text`, `sku_code`, `barcode`, `brand_name`, `thumbnail_url`, `price_gross`, '
            . '`currency`, `is_available`, `boost_weight`, `special_access`)';

        foreach (array_chunk($documents, 40) as $chunk) {
            $tuples = [];
            $flat = [];
            foreach ($chunk as $doc) {
                $tuples[] = $rowPh;
                foreach ($keys as $k) {
                    $flat[] = $doc[$k] ?? null;
                }
            }
            $pdo->prepare(
                "INSERT INTO {$docTable} {$colsSql} VALUES " . implode(', ', $tuples)
            )->execute($flat);
        }

        return count($documents);
    }

    /** @return list<array<string, mixed>> */
    public function fetchActiveProductsWithBrand(PDO $pdo, string $prefix): array
    {
        $prodRaw = $prefix . 'mod_products_records';
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $prodRaw);
        if ($cols === []) {
            return [];
        }
        $prodTable = SqlIdentifierValidator::quote($prodRaw);
        $supRaw = $prefix . 'mod_suppliers_records';
        $hasSup = isset($cols['supplier_id']) && SqlTableSchemaHelper::getTableColumns($pdo, $supRaw) !== [];
        $supJoin = $hasSup
            ? ' LEFT JOIN ' . SqlIdentifierValidator::quote($supRaw) . ' sup ON sup.`id` = p.`supplier_id`'
            : '';
        $supSel = $hasSup ? ', sup.`name` AS `brand_name`' : ', NULL AS `brand_name`';
        $forSaleCond = isset($cols['is_for_sale']) ? ' AND p.`is_for_sale` = 1' : '';
        $stmt = $pdo->query(
            'SELECT p.`id`, p.`product_name`, p.`slug`, p.`category_id`, p.`short_description`, p.`sku`, '
            . 'p.`barcode`, p.`thumbnail_url`, p.`sales_price_gross`, p.`currency`, p.`is_for_sale`, '
            . 'p.`sale_start_date`, p.`sale_end_date`, p.`is_featured`'
            . "{$supSel} FROM {$prodTable} p{$supJoin} WHERE p.`special_access` = 1{$forSaleCond}"
        );

        /** @var list<array<string, mixed>> */
        return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    /** @return array<int, string> */
    public function fetchActiveVariantTokensByProduct(PDO $pdo, string $prefix): array
    {
        $varRaw = $prefix . 'mod_product_variants_records';
        if (SqlTableSchemaHelper::getTableColumns($pdo, $varRaw) === []) {
            return [];
        }
        $varTable = SqlIdentifierValidator::quote($varRaw);
        $stmt = $pdo->query(
            "SELECT `product_id`, `variant_name`, `variant_sku`, `barcode` FROM {$varTable} WHERE `special_access` = 1"
        );
        if ($stmt === false) {
            return [];
        }
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $pid = (int) $r['product_id'];
            $chunk = trim(
                ($r['variant_name'] ?? '') . ' ' . ($r['variant_sku'] ?? '') . ' ' . ($r['barcode'] ?? '')
            );
            $map[$pid] = isset($map[$pid]) ? ($map[$pid] . ' ' . $chunk) : $chunk;
        }

        return $map;
    }

    /** @return list<array<string, mixed>> */
    public function fetchActiveServices(PDO $pdo, string $prefix): array
    {
        $srvRaw = $prefix . 'mod_services_records';
        $srvCols = SqlTableSchemaHelper::getTableColumns($pdo, $srvRaw);
        if ($srvCols === []) {
            return [];
        }
        $srvTable = SqlIdentifierValidator::quote($srvRaw);
        $forSaleCond = isset($srvCols['is_for_sale']) ? ' AND `is_for_sale` = 1' : '';
        $stmt = $pdo->query(
            'SELECT `id`, `service_name`, `slug`, `category_id`, `short_description`, `sku`, `thumbnail_url`, '
            . '`sales_price_gross`, `currency`, `is_for_sale`, `sale_start_date`, `sale_end_date` '
            . "FROM {$srvTable} WHERE `special_access` = 1{$forSaleCond}"
        );

        /** @var list<array<string, mixed>> */
        return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    /** @return list<array<string, mixed>> */
    public function fetchActiveCategories(PDO $pdo, string $prefix): array
    {
        $catRaw = $prefix . 'mod_categories_records';
        if (SqlTableSchemaHelper::getTableColumns($pdo, $catRaw) === []) {
            return [];
        }
        $catTable = SqlIdentifierValidator::quote($catRaw);
        $stmt = $pdo->query(
            'SELECT `id`, `category_name`, `slug`, `language_code`, `description` '
            . "FROM {$catTable} WHERE `special_access` = 1"
        );

        /** @var list<array<string, mixed>> */
        return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    /** @return list<array<string, mixed>> */
    public function fetchActiveArticles(PDO $pdo, string $prefix): array
    {
        $pageRaw = $prefix . 'mod_pages_records';
        if (SqlTableSchemaHelper::getTableColumns($pdo, $pageRaw) === []) {
            return [];
        }
        $pageTable = SqlIdentifierValidator::quote($pageRaw);
        $stmt = $pdo->query(
            'SELECT `id`, `title`, `slug`, `language_code`, `category_id`, `excerpt` '
            . "FROM {$pageTable} WHERE `is_active` = 1 AND `special_access` = 1"
        );

        /** @var list<array<string, mixed>> */
        return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    /**
     * @param list<int> $cleanIds
     * @return list<array{id: int, product_id: int, variant_id: ?int, email: string}>
     */
    public function markAndFetchPendingStockAlerts(PDO $pdo, string $prefix, array $cleanIds): array
    {
        $alertTableRaw = $prefix . 'mod_stock_alerts_records';
        $cols = $cleanIds !== [] ? SqlTableSchemaHelper::getTableColumns($pdo, $alertTableRaw) : [];
        if ($cols === []) {
            return [];
        }
        $placeholders = [];
        $params = [];
        foreach ($cleanIds as $idx => $pid) {
            $k = ':pid' . $idx;
            $placeholders[] = $k;
            $params[$k] = $pid;
        }
        $inSql = implode(', ', $placeholders);
        $table = SqlIdentifierValidator::quote($alertTableRaw);
        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }
        try {
            $rows = $this->lockAndClaimAlertRows($pdo, $table, $inSql, $params, $cols);
            if ($startedTx) {
                $pdo->commit();
            }
        } catch (\Exception $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $this->hydratePendingAlertRows($rows);
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $cols
     * @return list<array<string, mixed>>
     */
    private function lockAndClaimAlertRows(
        PDO $pdo,
        string $table,
        string $inSql,
        array $params,
        array $cols
    ): array {
        $isSqlite = ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $lockSuffix = $isSqlite ? '' : ' FOR UPDATE';
        $sel = $pdo->prepare(
            "SELECT `id`, `product_id`, `variant_id`, `email` FROM {$table} "
            . "WHERE `product_id` IN ({$inSql}) AND `is_notified` = 0 AND `special_access` = 1{$lockSuffix}"
        );
        $sel->execute($params);
        /** @var list<array<string, mixed>> $rows */
        $rows = $sel->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }
        $idPh = [];
        $updParams = [];
        foreach ($rows as $i => $row) {
            $k = ':rid' . $i;
            $idPh[] = $k;
            $updParams[$k] = (int) $row['id'];
        }
        $setNotifiedAt = isset($cols['notified_at']) ? ', `notified_at` = :now' : '';
        if ($setNotifiedAt !== '') {
            $updParams[':now'] = (new DateTimeImmutable())->format(self::SQL_DT_FMT);
        }
        $pdo->prepare(
            "UPDATE {$table} SET `is_notified` = 1{$setNotifiedAt} "
            . 'WHERE `id` IN (' . implode(', ', $idPh) . ') AND `is_notified` = 0'
        )->execute($updParams);

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{id: int, product_id: int, variant_id: ?int, email: string}>
     */
    private function hydratePendingAlertRows(array $rows): array
    {
        $alerts = [];
        foreach ($rows as $r) {
            $alerts[] = [
                'id'         => (int) $r['id'],
                'product_id' => (int) $r['product_id'],
                'variant_id' => isset($r['variant_id']) ? (int) $r['variant_id'] : null,
                'email'      => (string) $r['email'],
            ];
        }

        return $alerts;
    }
}
