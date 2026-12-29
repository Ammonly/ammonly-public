<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use PDO;

/**
 * Provisions `#99 Digitals` license keys and download records for paid storefront orders without N+1 queries.
 */
final readonly class SqlCmsDigitalDeliveryProvisioner
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? CmsTierContext::prefix();
    }

    public function provisionForPaidOrder(int $orderId): int
    {
        $deliveriesTable = $this->digitalDeliveriesTable();
        if ($orderId <= 0 || SqlTableSchemaHelper::getTableColumns($this->pdo, $deliveriesTable) === []) {
            return 0;
        }
        $ordersTable = $this->tablePrefix . 'mod_orders_records';
        $ordStmt = $this->pdo->prepare(
            "SELECT `user_id`, `payment_status` FROM `{$ordersTable}` WHERE `id` = :id LIMIT 1"
        );
        $ordStmt->execute([':id' => $orderId]);
        $ord = $ordStmt->fetch(PDO::FETCH_ASSOC);
        $custId = is_array($ord) ? (int) ($ord['user_id'] ?? 0) : 0;
        $chk = $this->pdo->prepare("SELECT COUNT(*) FROM `{$deliveriesTable}` WHERE `order_id` = :oid");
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
        $itemsTable = $this->tablePrefix . 'mod_order_items_records';
        $itemCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $itemsTable);
        $nameCol = isset($itemCols['item_name']) ? 'i.`item_name`' : 'i.`name`';
        $itStmt = $this->pdo->prepare(
            "SELECT i.`item_type`, {$nameCol} AS `item_name`, i.`product_id` "
            . "FROM `{$itemsTable}` i WHERE i.`order_id` = :oid"
        );
        $itStmt->execute([':oid' => $orderId]);
        $items = $itStmt->fetchAll(PDO::FETCH_ASSOC);
        $digitalProductIds = $this->resolveDigitalProductIds($items);

        $tuples = [];
        $flat = [];
        $created = 0;
        foreach ($items as $it) {
            $pid = (int) ($it['product_id'] ?? 0);
            $isDig = (string) ($it['item_type'] ?? '') === 'service' || isset($digitalProductIds[$pid]);
            if ($isDig) {
                $tuples[] = '(?, ?, ?, ?, ?, 1)';
                array_push(
                    $flat,
                    $orderId,
                    $custId,
                    (string) $it['item_name'],
                    SqlCmsCheckoutLogisticsRepository::allocateDocumentNumber($this->pdo, 'digitals'),
                    '/cms/account/orders/' . $orderId . '/pdf'
                );
                $created++;
            }
        }
        if ($tuples !== []) {
            $this->pdo->prepare(
                'INSERT INTO `' . $this->digitalDeliveriesTable() . '` '
                . '(`order_id`, `customer_id`, `digital_name`, `license_key`, `download_url`, `special_access`) '
                . 'VALUES ' . implode(', ', $tuples)
            )->execute($flat);
        }

        return $created;
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array<int, true>
     */
    private function resolveDigitalProductIds(array $items): array
    {
        $productsTable = $this->tablePrefix . 'mod_products_records';
        $prodCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $productsTable);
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
            "SELECT `id` FROM `{$productsTable}` WHERE `id` IN ({$inSql}) AND `is_digital_or_custom` = 1"
        );
        $stmt->execute($idList);
        $digital = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $did) {
            $digital[(int) $did] = true;
        }

        return $digital;
    }

    private function digitalDeliveriesTable(): string
    {
        return $this->tablePrefix . 'mod_digital_deliveries_records';
    }
}
