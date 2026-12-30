<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Catalog\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\ActiveTierContext;
use PDO;

/**
 * O(1) batch query repository fetching listing metrics (review averages, regular prices,
 * creation timestamps, wholesale volume tier floors, and catalog price bounds) with zero N+1 queries.
 *
 * @package App\Core\Commerce\Catalog\Infrastructure\Repository
 */
final readonly class SqlTierCatalogListingMetricsRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    /**
     * Fetches approved review average ratings and counts for a batch of products in 1 query.
     *
     * @param list<int> $productIds
     * @return array<int, array{avg: float, count: int}>
     */
    public function fetchBatchRatings(array $productIds): array
    {
        $shopPrefix = ActiveTierContext::prefix();
        $shopReviewsTable = ActiveTierContext::tier()->moduleTable('reviews');
        $ids = $this->normalizeIds($productIds);
        if ($ids === [] || SqlTableSchemaHelper::getTableColumns($this->pdo, $shopReviewsTable) === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT `product_id`, AVG(`rating`) AS `avg_rating`, COUNT(*) AS `review_count` '
            . "FROM `{$shopPrefix}mod_reviews_records` WHERE `product_id` IN ({$placeholders}) "
            . 'AND `status` = \'approved\' GROUP BY `product_id`'
        );
        $stmt->execute($ids);

        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pid = (int) ($row['product_id'] ?? 0);
            $cnt = (int) ($row['review_count'] ?? 0);
            if ($pid > 0 && $cnt > 0) {
                $map[$pid] = [
                    'avg'   => round((float) ($row['avg_rating'] ?? 0.0), 1),
                    'count' => $cnt,
                ];
            }
        }

        return $map;
    }

    /**
     * Fetches `regular_price_gross` and `created_at` metadata for a batch of products in 1 query.
     *
     * @param list<int> $productIds
     * @return array<int, array{regular_price_gross: ?float, created_at: ?string}>
     */
    public function fetchBatchProductPricingMeta(array $productIds): array
    {
        $shopPrefix = ActiveTierContext::prefix();
        $ids = $this->normalizeIds($productIds);
        if ($ids === []) {
            return [];
        }

        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, ActiveTierContext::tier()->moduleTable('products'));
        $hasRegular = isset($cols['regular_price_gross']);
        $hasCreated = isset($cols['created_at']);
        if (!$hasRegular && !$hasCreated) {
            return [];
        }

        $select = ['`id`'];
        if ($hasRegular) {
            $select[] = '`regular_price_gross`';
        }
        if ($hasCreated) {
            $select[] = '`created_at`';
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT ' . implode(', ', $select)
            . " FROM `{$shopPrefix}mod_products_records` WHERE `id` IN ({$placeholders})"
        );
        $stmt->execute($ids);

        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pid = (int) ($row['id'] ?? 0);
            if ($pid > 0) {
                $map[$pid] = $this->normalizePricingMetaRow($row, $hasRegular, $hasCreated);
            }
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{regular_price_gross: ?float, created_at: ?string}
     */
    private function normalizePricingMetaRow(array $row, bool $hasRegular, bool $hasCreated): array
    {
        $regVal = null;
        if ($hasRegular) {
            $regRaw = $row['regular_price_gross'] ?? null;
            if ($regRaw !== null && is_numeric($regRaw) && (float) $regRaw > 0.0) {
                $regVal = round((float) $regRaw, 2);
            }
        }
        $createdRaw = $hasCreated ? trim((string) ($row['created_at'] ?? '')) : '';

        return [
            'regular_price_gross' => $regVal,
            'created_at'          => $createdRaw !== '' ? $createdRaw : null,
        ];
    }

    /**
     * Fetches the lowest active B2B volume tier gross/net unit price per product in 1 query.
     *
     * @param list<int> $productIds
     * @return array<int, array{min_gross: float, min_net: float}>
     */
    public function fetchBatchVolumeMinPrices(array $productIds): array
    {
        $shopPrefix = ActiveTierContext::prefix();
        $shopProductPriceTiersTable = ActiveTierContext::tier()->moduleTable('product_price_tiers');
        $ids = $this->normalizeIds($productIds);
        if (
            $ids === []
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $shopProductPriceTiersTable) === []
        ) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT `product_id`, MIN(`unit_price_gross`) AS `min_gross`, MIN(`unit_price_net`) AS `min_net` '
            . "FROM `{$shopPrefix}mod_product_price_tiers_records` "
            . "WHERE `special_access` = 1 AND `product_id` IN ({$placeholders}) GROUP BY `product_id`"
        );
        $stmt->execute($ids);

        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pid = (int) ($row['product_id'] ?? 0);
            $minGross = (float) ($row['min_gross'] ?? 0.0);
            if ($pid > 0 && $minGross > 0.0) {
                $map[$pid] = [
                    'min_gross' => round($minGross, 2),
                    'min_net'   => round((float) ($row['min_net'] ?? 0.0), 2),
                ];
            }
        }

        return $map;
    }

    /**
     * Resolves min/max active gross prices for the catalog dual-range price slider.
     *
     * @param list<int> $supplierIds
     * @return array{min: float, max: float}
     */
    public function fetchPriceRangeBounds(?int $categoryId = null, array $supplierIds = []): array
    {
        $shopPrefix = ActiveTierContext::prefix();
        $productsTable = ActiveTierContext::tier()->moduleTable('products');
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $productsTable) === []) {
            return ['min' => 0.0, 'max' => 0.0];
        }

        $where = ['`is_for_sale` = 1', '`special_access` = 1'];
        $params = [];
        if ($categoryId !== null && $categoryId > 0) {
            $categoriesTable = ActiveTierContext::tier()->moduleTable('categories');
            if (SqlTableSchemaHelper::getTableColumns($this->pdo, $categoriesTable) !== []) {
                $where[] = '(`category_id` = :cid OR `category_id` IN ('
                    . "SELECT sub.`id` FROM `{$shopPrefix}mod_categories_records` sub "
                    . "INNER JOIN `{$shopPrefix}mod_categories_records` par ON par.`id` = :cid_par "
                    . "AND par.`special_access` = 1 "
                    . 'WHERE sub.`special_access` = 1 '
                    . 'AND ((par.`lft` > 0 AND sub.`lft` BETWEEN par.`lft` AND par.`rgt`) '
                    . 'OR sub.`parent_id` = :cid_sub)))';
                $params += [':cid' => $categoryId, ':cid_par' => $categoryId, ':cid_sub' => $categoryId];
            } else {
                $where[] = '`category_id` = :cid';
                $params[':cid'] = $categoryId;
            }
        }
        $cleanSupIds = $this->normalizeIds($supplierIds);
        if ($cleanSupIds !== []) {
            $phs = [];
            foreach ($cleanSupIds as $idx => $sid) {
                $ph = ':sup_' . $idx;
                $phs[] = $ph;
                $params[$ph] = $sid;
            }
            $where[] = '`supplier_id` IN (' . implode(', ', $phs) . ')';
        }

        $stmt = $this->pdo->prepare(
            'SELECT MIN(`sales_price_gross`) AS `min_p`, MAX(`sales_price_gross`) AS `max_p` '
            . "FROM `{$shopPrefix}mod_products_records` WHERE " . implode(' AND ', $where)
        );
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return [
            'min' => $row !== false && $row['min_p'] !== null ? floor((float) $row['min_p']) : 0.0,
            'max' => $row !== false && $row['max_p'] !== null ? ceil((float) $row['max_p']) : 0.0,
        ];
    }

    /**
     * @param list<int> $rawIds
     * @return list<int>
     */
    private function normalizeIds(array $rawIds): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', $rawIds),
            static fn(int $id): bool => $id > 0
        )));
    }
}
