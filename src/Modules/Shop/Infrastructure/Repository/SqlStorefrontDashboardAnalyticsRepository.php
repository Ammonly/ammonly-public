<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * PDO repository for first-party Storefront Dashboard widgets and IndexNow configuration lookups.
 */
final readonly class SqlStorefrontDashboardAnalyticsRepository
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
                's_mod_products_records',
                '`is_for_sale` = 1 AND `special_access` = 1'
            ),
            'pdp_views'        => $this->sumMetric30d('pdp_views'),
            'carts'            => $this->countWhere(
                's_mod_cart_records',
                '`items_count` > 0 AND `special_access` = 1'
            ),
            'checkout_entries' => $this->sumMetric30d('checkout_entries'),
            'orders'           => $this->countWhere('s_mod_orders_records', '`special_access` = 1'),
            'paid'             => $this->countWhere(
                's_mod_orders_records',
                "`payment_status` = 'paid' AND `special_access` = 1"
            ),
            'recovered_carts'  => isset(
                SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_cart_records')['is_recovered']
            ) ? $this->countWhere('s_mod_cart_records', '`is_recovered` = 1') : 0,
            'coupon_orders'    => isset(
                SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_orders_records')['coupon_code']
            ) ? $this->countWhere(
                's_mod_orders_records',
                "`coupon_code` IS NOT NULL AND `coupon_code` != '' AND `special_access` = 1"
            ) : 0,
        ];
    }

    public function incrementDailyCounter(string $metricKey): void
    {
        $cleanKey = preg_replace('/[^a-z0-9_]/', '', strtolower(trim($metricKey))) ?? '';
        if (
            $cleanKey === ''
            || SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_analytics_counters_records') === []
        ) {
            return;
        }
        $today = date('Y-m-d');
        $isSqlite = ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $insBase = 'INSERT INTO `s_mod_analytics_counters_records` (`metric_key`, `metric_date`, `hits_count`) '
            . 'VALUES (:mk, :md, 1)';
        $sql = $isSqlite
            ? $insBase . ' ON CONFLICT(`metric_key`, `metric_date`) DO UPDATE SET `hits_count` = `hits_count` + 1'
            : $insBase . ' ON DUPLICATE KEY UPDATE `hits_count` = `hits_count` + 1';
        try {
            $this->pdo->prepare($sql)->execute([':mk' => $cleanKey, ':md' => $today]);
        } catch (\PDOException) {
            $upd = $this->pdo->prepare(
                'UPDATE `s_mod_analytics_counters_records` SET `hits_count` = `hits_count` + 1 '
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
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_analytics_counters_records') === []) {
            return 0;
        }
        $since = date('Y-m-d', strtotime('-30 days'));
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(`hits_count`), 0) FROM `s_mod_analytics_counters_records` '
            . 'WHERE `metric_key` = :mk AND `metric_date` >= :since'
        );
        $stmt->execute([':mk' => $metricKey, ':since' => $since]);

        return (int) ($stmt->fetchColumn() ?: 0);
    }

    /** @return ?list<array<string, mixed>> `null` when table is not provisioned */
    public function fetchTopZeroResultQueries(int $limit = 8): ?array
    {
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_search_zero_results_records') === []) {
            return null;
        }
        $safeLimit = max(1, min(20, $limit));
        $stmt = $this->pdo->prepare(
            'SELECT `raw_query`, `hits_count`, `last_searched_at` '
            . 'FROM `s_mod_search_zero_results_records` ORDER BY `hits_count` DESC, `id` DESC LIMIT ' . $safeLimit
        );
        $stmt->execute();

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array{0: string, 1: string} */
    public function fetchIndexNowSettings(): array
    {
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, 's_core_settings_records') === []) {
            return ['', ''];
        }
        $stmt = $this->pdo->query(
            'SELECT `setting_key`, `setting_value` FROM `s_core_settings_records` '
            . "WHERE `setting_key` IN ('shop.indexnow_api_url', 'shop.indexnow_api_key')"
        );
        $map = [];
        if ($stmt !== false) {
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $map[(string) $row['setting_key']] = trim((string) ($row['setting_value'] ?? ''));
            }
        }

        return [$map['shop.indexnow_api_url'] ?? '', $map['shop.indexnow_api_key'] ?? ''];
    }

    /** @return ?array{subject: string, body_html: string} */
    public function fetchActiveMailTemplate(string $code, string $lang): ?array
    {
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_mail_template_records') === []) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT `subject`, `body_html` FROM `s_mod_mail_template_records` '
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
        $alertCols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_stock_alerts_records');
        $prodCols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_products_records');
        if ($alertCols === [] || $prodCols === []) {
            return [];
        }
        $conds = ['a.`notified_at` IS NULL', 'p.`is_for_sale` = 1', 'p.`special_access` = 1'];
        if (isset($alertCols['is_notified'])) {
            $conds[] = 'a.`is_notified` = 0';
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
            . 'FROM `s_mod_stock_alerts_records` a '
            . 'INNER JOIN `s_mod_products_records` p ON p.`id` = a.`product_id` '
            . 'WHERE ' . implode(' AND ', $conds) . ' LIMIT 100'
        );

        /** @var list<array<string, mixed>> */
        return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
    }

    public function markRestockAlertDispatched(int $alertId, string $nowStr): void
    {
        $upd = $this->pdo->prepare(
            'UPDATE `s_mod_stock_alerts_records` SET `is_notified` = 1, `notified_at` = :now WHERE `id` = :id'
        );
        $upd->execute([':now' => $nowStr, ':id' => $alertId]);
    }

    /** @return list<array{id: int, slug: string}> */
    public function fetchActiveSaleProductSlugs(): array
    {
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_products_records') === []) {
            return [];
        }
        $stmt = $this->pdo->query(
            'SELECT `id`, `slug` FROM `s_mod_products_records` WHERE `is_for_sale` = 1 AND `special_access` = 1'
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
}
