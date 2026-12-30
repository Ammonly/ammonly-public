<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Settings\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\ActiveTierContext;
use PDO;

/**
 * PDO repository for first-party Storefront Dashboard widgets and IndexNow configuration lookups.
 */
final readonly class SqlTierDashboardAnalyticsRepository
{
    public function __construct(
        private PDO $pdo
    ) {
    }

    /**
     * @return array{
     *     products: int,
     *     pdp_views: int,
     *     carts: int,
     *     checkout_entries: int,
     *     orders: int,
     *     paid: int,
     *     recovered_carts: int,
     *     coupon_orders: int
     * }
     */
    public function fetchConversionFunnelCounts(): array
    {
        return [
            'products'         => $this->countWhere(
                $this->moduleTable('products'),
                '`is_for_sale` = 1 AND `special_access` = 1'
            ),
            'pdp_views'        => $this->sumMetric30d('pdp_views'),
            'carts'            => $this->countWhere(
                $this->moduleTable('cart'),
                '`items_count` > 0 AND `special_access` = 1'
            ),
            'checkout_entries' => $this->sumMetric30d('checkout_entries'),
            'orders'           => $this->countWhere($this->moduleTable('orders'), '`special_access` = 1'),
            'paid'             => $this->countWhere(
                $this->moduleTable('orders'),
                "`payment_status` = 'paid' AND `special_access` = 1"
            ),
            'recovered_carts'  => isset(
                SqlTableSchemaHelper::getTableColumns($this->pdo, $this->moduleTable('cart'))['is_recovered']
            ) ? $this->countWhere($this->moduleTable('cart'), '`is_recovered` = 1') : 0,
            'coupon_orders'    => isset(
                SqlTableSchemaHelper::getTableColumns($this->pdo, $this->moduleTable('orders'))['coupon_code']
            ) ? $this->countWhere(
                $this->moduleTable('orders'),
                "`coupon_code` IS NOT NULL AND `coupon_code` != '' AND `special_access` = 1"
            ) : 0,
        ];
    }

    public function incrementDailyCounter(string $metricKey): void
    {
        $shopPrefix = ActiveTierContext::prefix();
        $shopAnalyticsCountersTable = $this->moduleTable('analytics_counters');
        $cleanKey = preg_replace('/[^a-z0-9_]/', '', strtolower(trim($metricKey))) ?? '';
        if (
            $cleanKey === ''
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $shopAnalyticsCountersTable) === []
        ) {
            return;
        }
        $today = date('Y-m-d');
        $isSqlite = ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $insBase = "INSERT INTO `{$shopPrefix}mod_analytics_counters_records` (`metric_key`, `metric_date`, "
            . "`hits_count`) "
            . 'VALUES (:mk, :md, 1)';
        $sql = $isSqlite
            ? $insBase . ' ON CONFLICT(`metric_key`, `metric_date`) DO UPDATE SET `hits_count` = `hits_count` + 1'
            : $insBase . ' ON DUPLICATE KEY UPDATE `hits_count` = `hits_count` + 1';
        try {
            $this->pdo->prepare($sql)->execute([':mk' => $cleanKey, ':md' => $today]);
        } catch (\PDOException) {
            $upd = $this->pdo->prepare(
                "UPDATE `{$shopPrefix}mod_analytics_counters_records` SET `hits_count` = `hits_count` + 1 "
                . 'WHERE `metric_key` = :mk AND `metric_date` = :md'
            );
            $upd->execute([':mk' => $cleanKey, ':md' => $today]);
            if ($upd->rowCount() === 0) {
                $this->pdo->prepare($insBase)->execute([':mk' => $cleanKey, ':md' => $today]);
            }
        }
    }

    private function sumMetric30d(string $metricKey): int
    {
        $shopPrefix = ActiveTierContext::prefix();
        $shopAnalyticsCountersTable = $this->moduleTable('analytics_counters');
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $shopAnalyticsCountersTable) === []) {
            return 0;
        }
        $since = date('Y-m-d', strtotime('-30 days'));
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(`hits_count`), 0) FROM `{$shopPrefix}mod_analytics_counters_records` "
            . 'WHERE `metric_key` = :mk AND `metric_date` >= :since'
        );
        $stmt->execute([':mk' => $metricKey, ':since' => $since]);

        return (int) ($stmt->fetchColumn() ?: 0);
    }

    /** @return ?list<array<string, mixed>> `null` when table is not provisioned */
    public function fetchTopZeroResultQueries(int $limit = 8): ?array
    {
        $shopPrefix = ActiveTierContext::prefix();
        $shopSearchZeroResultsTable = $this->moduleTable('search_zero_results');
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $shopSearchZeroResultsTable) === []) {
            return null;
        }
        $safeLimit = max(1, min(20, $limit));
        $stmt = $this->pdo->prepare(
            'SELECT `raw_query`, `hits_count`, `last_searched_at` '
            . "FROM `{$shopPrefix}mod_search_zero_results_records` ORDER BY `hits_count` DESC, `id` DESC LIMIT "
            . $safeLimit
        );
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return ?array{subject: string, body_html: string} */
    public function fetchActiveMailTemplate(string $code, string $lang): ?array
    {
        $shopPrefix = ActiveTierContext::prefix();
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $this->moduleTable('mail_template')) === []) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            "SELECT `subject`, `body_html` FROM `{$shopPrefix}mod_mail_template_records` "
            . "WHERE `code` = :code AND `language_code` = :lang AND `status` = 'active' "
            . 'AND `special_access` = 1 LIMIT 1'
        );
        $stmt->execute([':code' => $code, ':lang' => $lang]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row)
            ? ['subject' => (string) $row['subject'], 'body_html' => (string) $row['body_html']]
            : null;
    }

    /** @return list<array<string, mixed>> */
    public function fetchPendingRestockAlertRows(): array
    {
        $shopPrefix = ActiveTierContext::prefix();
        $alertCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->moduleTable('stock_alerts'));
        $prodCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->moduleTable('products'));
        if ($alertCols === [] || $prodCols === []) {
            return [];
        }
        $conds = ['a.`notified_at` IS NULL', 'p.`is_for_sale` = 1', 'p.`special_access` = 1'];
        if (isset($alertCols['is_notified'])) {
            $conds[] = 'a.`is_notified` = 0';
        }
        if (isset($alertCols['confirmed_at'])) {
            $conds[] = 'a.`confirmed_at` IS NOT NULL';
        }
        if (isset($alertCols['special_access'])) {
            $conds[] = 'a.`special_access` = 1';
        }
        if (isset($prodCols['stock_quantity'])) {
            $conds[] = 'p.`stock_quantity` > 0';
        } elseif (isset($prodCols['stock_qty'])) {
            $conds[] = 'p.`stock_qty` > 0';
        }
        $stmt = $this->pdo->query(
            'SELECT a.`id`, a.`email`, a.`language_code`, p.`product_name`, p.`slug` '
            . "FROM `{$shopPrefix}mod_stock_alerts_records` a "
            . "INNER JOIN `{$shopPrefix}mod_products_records` p ON p.`id` = a.`product_id` "
            . 'WHERE ' . implode(' AND ', $conds) . ' LIMIT 100'
        );

        /** @var list<array<string, mixed>> */
        return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    public function markRestockAlertDispatched(int $alertId, string $nowStr): void
    {
        $shopPrefix = ActiveTierContext::prefix();
        $upd = $this->pdo->prepare(
            "UPDATE `{$shopPrefix}mod_stock_alerts_records` SET `is_notified` = 1, `notified_at` = :now "
                . "WHERE `id` = :id"
        );
        $upd->execute([':now' => $nowStr, ':id' => $alertId]);
    }

    /** @return list<array{id: int, slug: string}> */
    public function fetchActiveSaleProductSlugs(): array
    {
        $shopPrefix = ActiveTierContext::prefix();
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $this->moduleTable('products')) === []) {
            return [];
        }
        $stmt = $this->pdo->query(
            "SELECT `id`, `slug` FROM `{$shopPrefix}mod_products_records` WHERE `is_for_sale` = 1 "
                . "AND `special_access` = 1"
        );
        if ($stmt === false) {
            return [];
        }
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = ['id' => (int) $r['id'], 'slug' => (string) $r['slug']];
        }

        return $rows;
    }

    private function countWhere(string $table, string $where): int
    {
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $table) === []) {
            return 0;
        }
        $stmt = $this->pdo->query("SELECT COUNT(*) FROM `{$table}` WHERE {$where}");
        if ($stmt === false) {
            return 0;
        }

        return (int) ($stmt->fetchColumn() ?: 0);
    }

    private function moduleTable(string $baseName): string
    {
        return ActiveTierContext::tier()->moduleTable($baseName);
    }
}
