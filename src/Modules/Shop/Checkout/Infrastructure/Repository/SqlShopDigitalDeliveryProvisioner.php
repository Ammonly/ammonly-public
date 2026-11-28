<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * Provisions `#99 Digitals` license keys and download records for paid storefront orders without N+1 queries.
 */
final readonly class SqlShopDigitalDeliveryProvisioner
{
    private const string ORDERS_TABLE = 's_mod_orders_records';
    private const string PRODUCTS_TABLE = 's_mod_products_records';

    public function __construct(private PDO $pdo)
    {
    }

    public function provisionForPaidOrder(int $orderId): int
    {
        if (
            $orderId <= 0
            || SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_digital_deliveries_records') === []
        ) {
            return 0;
        }
        $ordStmt = $this->pdo->prepare(
            'SELECT `user_id`, `payment_status` FROM `' . self::ORDERS_TABLE . '` WHERE `id` = :id LIMIT 1'
        );
        $ordStmt->execute([':id' => $orderId]);
        $ord = $ordStmt->fetch(PDO::FETCH_ASSOC);
        $custId = is_array($ord) ? (int) ($ord['user_id'] ?? 0) : 0;
        $chk = $this->pdo->prepare('SELECT COUNT(*) FROM `s_mod_digital_deliveries_records` WHERE `order_id` = :oid');
        $chk->execute([':oid' => $orderId]);
        if (
            !is_array($ord)
            || $custId <= 0
            || (string) ($ord['payment_status'] ?? '') !== 'paid'
            || (int) ($chk->fetchColumn() ?: 0) > 0
        ) {
            return 0;
        }

        return $this->insertDigitalRowsForOrder($orderId, $custId);
    }

    private function insertDigitalRowsForOrder(int $orderId, int $custId): int
    {
        $itemCols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_order_items_records');
        $nameCol = isset($itemCols['item_name']) ? 'i.`item_name`' : 'i.`name`';
        $itStmt = $this->pdo->prepare(
            "SELECT i.`item_type`, {$nameCol} AS `item_name`, i.`product_id` "
            . 'FROM `s_mod_order_items_records` i WHERE i.`order_id` = :oid'
        );
        $itStmt->execute([':oid' => $orderId]);
        $items = $itStmt->fetchAll(PDO::FETCH_ASSOC);
        $digitalProductIds = $this->resolveDigitalProductIds($items);

        $ins = $this->pdo->prepare(
            'INSERT INTO `s_mod_digital_deliveries_records` '
            . '(`order_id`, `customer_id`, `digital_name`, `license_key`, `download_url`, `special_access`) '
            . 'VALUES (:oid, :cid, :name, :lic, :url, 1)'
        );
        $created = 0;
        foreach ($items as $it) {
            $pid = (int) ($it['product_id'] ?? 0);
            $isDig = (string) ($it['item_type'] ?? '') === 'service' || isset($digitalProductIds[$pid]);
            if ($isDig) {
                $ins->execute([
                    ':oid'  => $orderId,
                    ':cid'  => $custId,
                    ':name' => (string) $it['item_name'],
                    ':lic'  => SqlShopCheckoutLogisticsRepository::allocateDocumentNumber($this->pdo, 'digitals'),
                    ':url'  => '/shop/account/orders/' . $orderId . '/pdf',
                ]);
                $created++;
            }
        }

        return $created;
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array<int, true>
     */
    private function resolveDigitalProductIds(array $items): array
    {
        $prodCols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::PRODUCTS_TABLE);
        if (!isset($prodCols['is_digital_or_custom'])) {
            return [];
        }
        $ids = [];
        foreach ($items as $it) {
            $pid = (int) ($it['product_id'] ?? 0);
            if ($pid > 0 && (string) ($it['item_type'] ?? '') !== 'service') {
                $ids[$pid] = $pid;
            }
        }
        if ($ids === []) {
            return [];
        }
        $idList = array_values($ids);
        $inSql = implode(', ', array_fill(0, count($idList), '?'));
        $stmt = $this->pdo->prepare(
            'SELECT `id` FROM `' . self::PRODUCTS_TABLE . "` WHERE `id` IN ({$inSql}) AND `is_digital_or_custom` = 1"
        );
        $stmt->execute($idList);
        $digital = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $did) {
            $digital[(int) $did] = true;
        }

        return $digital;
    }
}
