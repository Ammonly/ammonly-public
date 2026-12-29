<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlParameterSanitizer;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use DateTimeImmutable;
use PDO;

/**
 * Builds parameterized SQL `WHERE` and `ORDER BY` clauses for `SqlCmsCatalogRepository` product queries,
 * enforcing pre-pagination accessible category filtering.
 *
 * @package App\Modules\Cms\Ecommerce\Catalog\Infrastructure\Repository
 */
final readonly class CmsCatalogSqlQueryBuilder
{
    public const string PROD_AVAILABILITY =
        'p.`is_for_sale` = 1 AND p.`special_access` = 1 '
        . 'AND (p.`sale_start_date` IS NULL OR p.`sale_start_date` <= :p_today_start) '
        . 'AND (p.`sale_end_date` IS NULL OR p.`sale_end_date` >= :p_today_end)';

    /**
     * @param array<string, mixed> $filters
     * @return array{0: string, 1: array<string, mixed>}
     */
    public static function buildProductsQuery(
        string $selectProductsSql,
        array $filters,
        bool $isCount,
        ?DateTimeImmutable $now = null,
        ?PDO $pdo = null,
    ): array {
        $shopPrefix = CmsTierContext::prefix();
        $today = ($now ?? new DateTimeImmutable())->format('Y-m-d');
        $where = [self::PROD_AVAILABILITY];
        $params = [':p_today_start' => $today, ':p_today_end' => $today];

        self::appendAccessibleCategoriesClause($filters, $where, $params);
        self::appendCategoryFilterClause($filters, $where, $params);
        self::appendSearchAndScalarClauses($filters, $where, $params, $pdo);

        $whereClause = ' WHERE ' . implode(' AND ', $where);
        if ($isCount) {
            return [
                "SELECT COUNT(*) FROM `{$shopPrefix}mod_products_records` p "
                . "LEFT JOIN `{$shopPrefix}mod_suppliers_records` sup ON p.`supplier_id` = sup.`id`" . $whereClause,
                $params,
            ];
        }

        $orderBy = match ((string) ($filters['sort'] ?? 'newest')) {
            'price_asc'             => 'p.`sales_price_gross` ASC',
            'price_desc'            => 'p.`sales_price_gross` DESC',
            'name_asc', 'title_asc' => 'p.`product_name` ASC',
            'title_desc'            => 'p.`product_name` DESC',
            'manual_order'          => 'p.`id` ASC',
            default                 => 'p.`is_featured` DESC, p.`id` DESC',
        };

        return [$selectProductsSql . $whereClause . ' ORDER BY ' . $orderBy, $params];
    }

    /**
     * @param array<string, mixed> $filters
     * @param list<string>         $where
     * @param array<string, mixed> $params
     */
    private static function appendAccessibleCategoriesClause(array $filters, array &$where, array &$params): void
    {
        if (!array_key_exists('accessible_category_ids', $filters) || !is_array($filters['accessible_category_ids'])) {
            return;
        }
        $allowed = [];
        foreach ($filters['accessible_category_ids'] as $rawId) {
            $cid = (int) $rawId;
            if ($cid > 0) {
                $allowed[$cid] = $cid;
            }
        }
        if ($allowed === []) {
            $where[] = '(p.`category_id` IS NULL OR p.`category_id` <= 0)';
            return;
        }
        $placeholders = [];
        $idx = 0;
        foreach ($allowed as $cid) {
            $ph = ':acc_cid_' . $idx++;
            $placeholders[] = $ph;
            $params[$ph] = $cid;
        }
        $where[] = '(p.`category_id` IS NULL OR p.`category_id` <= 0 OR p.`category_id` IN ('
            . implode(', ', $placeholders) . '))';
    }

    /**
     * @param array<string, mixed> $filters
     * @param list<string>         $where
     * @param array<string, mixed> $params
     */
    private static function appendCategoryFilterClause(array $filters, array &$where, array &$params): void
    {
        $shopPrefix = CmsTierContext::prefix();
        $rawIds = $filters['category_ids'] ?? null;
        if (is_array($rawIds) && count($rawIds) > 1) {
            $phs = [];
            $parPhs = [];
            foreach (array_values(array_unique(array_map('intval', $rawIds))) as $idx => $cid) {
                if ($cid > 0) {
                    $ph = ":cassoc_{$idx}";
                    $parPh = ":cpar_{$idx}";
                    $phs[] = $ph;
                    $parPhs[] = $parPh;
                    $params[$ph] = $cid;
                    $params[$parPh] = $cid;
                }
            }
            if ($phs !== []) {
                $inList = implode(', ', $phs);
                $parList = implode(', ', $parPhs);
                $where[] = "(p.`category_id` IN ({$inList}) OR p.`category_id` IN ("
                    . "SELECT sub.`id` FROM `{$shopPrefix}mod_categories_records` sub "
                    . "INNER JOIN `{$shopPrefix}mod_categories_records` par ON par.`id` IN ({$parList}) "
                    . 'AND par.`special_access` = 1 WHERE sub.`special_access` = 1 '
                    . 'AND ((par.`lft` > 0 AND sub.`lft` BETWEEN par.`lft` AND par.`rgt`) '
                    . 'OR sub.`parent_id` = par.`id`)))';
                return;
            }
        }
        if (empty($filters['category_id'])) {
            return;
        }
        $cid = (int) $filters['category_id'];
        $where[] = '(p.`category_id` = :cid OR p.`category_id` IN ('
            . "SELECT sub.`id` FROM `{$shopPrefix}mod_categories_records` sub "
            . "INNER JOIN `{$shopPrefix}mod_categories_records` par ON par.`id` = :cid_par "
            . 'AND par.`special_access` = 1 '
            . 'WHERE sub.`special_access` = 1 '
            . 'AND ((par.`lft` > 0 AND sub.`lft` BETWEEN par.`lft` AND par.`rgt`) '
            . 'OR sub.`parent_id` = :cid_sub)))';
        $params += [':cid' => $cid, ':cid_par' => $cid, ':cid_sub' => $cid];
    }

    /**
     * @param array<string, mixed> $filters
     * @param list<string>         $where
     * @param array<string, mixed> $params
     */
    private static function appendSearchAndScalarClauses(
        array $filters,
        array &$where,
        array &$params,
        ?PDO $pdo = null,
    ): void {
        $shopPrefix = CmsTierContext::prefix();
        if (!empty($filters['query'])) {
            $escaped = SqlParameterSanitizer::escapeLikeWildcards(trim((string) $filters['query']));
            $esc = $pdo !== null ? SqlParameterSanitizer::likeEscapeClause($pdo) : '';
            $term = '%' . $escaped . '%';
            $transClause = !empty($filters['has_product_translations'])
                ? " OR EXISTS (SELECT 1 FROM `{$shopPrefix}mod_product_translations_records` pt "
                    . 'WHERE pt.`product_id` = p.`id` '
                    . "AND (pt.`product_name` LIKE :q_tr_name{$esc} "
                    . "OR pt.`short_description` LIKE :q_tr_desc{$esc}))"
                : '';
            $where[] = "(p.`product_name` LIKE :q_name{$esc} "
                . "OR p.`sku` LIKE :q_sku{$esc} "
                . "OR p.`short_description` LIKE :q_desc{$esc}{$transClause})";
            $params += [':q_name' => $term, ':q_sku' => $term, ':q_desc' => $term];
            if ($transClause !== '') {
                $params += [':q_tr_name' => $term, ':q_tr_desc' => $term];
            }
        }
        if (!empty($filters['min_price'])) {
            $where[] = 'p.`sales_price_gross` >= :min_price';
            $params[':min_price'] = (float) $filters['min_price'];
        }
        if (!empty($filters['max_price'])) {
            $where[] = 'p.`sales_price_gross` <= :max_price';
            $params[':max_price'] = (float) $filters['max_price'];
        }
        self::appendSupplierClauses($filters, $where, $params);
        if (!empty($filters['in_stock'])) {
            $where[] = '(p.`stock_quantity` > 0 OR (p.`has_variants` = 1 AND EXISTS ('
                . "SELECT 1 FROM `{$shopPrefix}mod_product_variants_records` pv "
                . 'WHERE pv.`product_id` = p.`id` AND pv.`special_access` = 1 AND pv.`stock_quantity` > 0)))';
        }
        self::appendProductIdClauses($filters, $where, $params);
    }

    /**
     * @param array<string, mixed> $filters
     * @param list<string>         $where
     * @param array<string, mixed> $params
     */
    private static function appendSupplierClauses(array $filters, array &$where, array &$params): void
    {
        if (!empty($filters['supplier_ids']) && is_array($filters['supplier_ids'])) {
            $supIds = self::extractPositiveIntList($filters['supplier_ids']);
            if ($supIds !== []) {
                self::appendIntInClause('p.`supplier_id`', ':sup_id_m_', $supIds, $where, $params);
            }
        } elseif (!empty($filters['supplier_id'])) {
            $where[] = 'p.`supplier_id` = :sup_id';
            $params[':sup_id'] = (int) $filters['supplier_id'];
        }
        if (!empty($filters['supplier_slugs']) && is_array($filters['supplier_slugs'])) {
            $slugs = array_values(array_unique(array_filter(
                array_map(static fn(mixed $v): string => trim((string) $v), $filters['supplier_slugs']),
                static fn(string $s): bool => $s !== ''
            )));
            if ($slugs !== []) {
                $phs = [];
                foreach ($slugs as $idx => $slug) {
                    $ph = ':sup_slug_m_' . $idx;
                    $phs[] = $ph;
                    $params[$ph] = $slug;
                }
                $where[] = 'sup.`slug` IN (' . implode(', ', $phs) . ')';
            }
        } elseif (!empty($filters['supplier'])) {
            $where[] = 'sup.`slug` = :sup_slug';
            $params[':sup_slug'] = (string) $filters['supplier'];
        }
    }

    /**
     * @param array<string, mixed> $filters
     * @param list<string>         $where
     * @param array<string, mixed> $params
     */
    private static function appendProductIdClauses(array $filters, array &$where, array &$params): void
    {
        if (!array_key_exists('product_ids', $filters) || !is_array($filters['product_ids'])) {
            return;
        }
        $ids = self::extractPositiveIntList($filters['product_ids']);
        if ($ids === []) {
            $where[] = '1 = 0';
            return;
        }
        self::appendIntInClause('p.`id`', ':pid_flt_', $ids, $where, $params);
    }

    /**
     * @param array<int|string, mixed> $raw
     * @return list<int>
     */
    private static function extractPositiveIntList(array $raw): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', $raw),
            static fn(int $id): bool => $id > 0
        )));
    }

    /**
     * @param list<int>            $values
     * @param list<string>         $where
     * @param array<string, mixed> $params
     */
    private static function appendIntInClause(
        string $column,
        string $prefix,
        array $values,
        array &$where,
        array &$params
    ): void {
        $phs = [];
        foreach ($values as $idx => $val) {
            $ph = $prefix . $idx;
            $phs[] = $ph;
            $params[$ph] = $val;
        }
        $where[] = $column . ' IN (' . implode(', ', $phs) . ')';
    }
}
