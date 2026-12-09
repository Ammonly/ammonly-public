<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Sync\Domain\Policy\SharedRecordPolicy;
use App\Core\Sync\Domain\Repository\ShopOrderSyncRepositoryInterface;
use App\Core\Sync\Infrastructure\Security\ShopToCrmCorrelationOwnershipGuard;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/** SQL implementation of ShopOrderSyncRepositoryInterface supporting MariaDB and SQLite test engines. */
final readonly class SqlShopOrderSyncRepository implements ShopOrderSyncRepositoryInterface
{
    private SqlShopCustomerSyncHelper $helper;
    private SqlShopOrderReconciliationReader $reconciliationReader;

    public function __construct(PDO $pdo, ?SqlShopCustomerSyncHelper $helper = null)
    {
        $this->helper = $helper ?? new SqlShopCustomerSyncHelper($pdo);
        $this->reconciliationReader = new SqlShopOrderReconciliationReader($this->helper);
    }

    public function hasOrderTables(): bool
    {
        return $this->helper->tableExists(AppTier::crm()->moduleTable('orders'))
            && $this->helper->tableExists(AppTier::shop()->moduleTable('orders'));
    }

    public function canAccessTier(string $tier): bool
    {
        return match ($tier) {
            'crm'   => $this->helper->tableExists(AppTier::crm()->moduleTable('orders')),
            'shop'  => $this->helper->tableExists(AppTier::shop()->moduleTable('orders')),
            default => false,
        };
    }

    public function resolveOrCreateCrmCompany(string $name, string $vatId, array $cleanData): ?int
    {
        return $this->helper->resolveOrCreateCrmCompany($name, $vatId, $cleanData);
    }

    public function resolveOrCreateCrmContact(
        string $first, string $last, string $email, ?string $phone, ?int $crmCompanyId, array $cleanData
    ): ?int {
        return $this->helper->resolveOrCreateCrmContact($first, $last, $email, $phone, $crmCompanyId, $cleanData);
    }

    public function findShopOrderWithLinks(int $shopOrderId): ?array
    {
        $shopPrefix = AppTier::shop()->prefix();
        if (!$this->helper->tableExists(AppTier::shop()->moduleTable('orders'))) {
            return null;
        }
        $hasCmp = $this->helper->tableExists(AppTier::shop()->moduleTable('companies'));
        $hasCnt = $this->helper->tableExists(AppTier::shop()->moduleTable('contacts'));
        $ordersTable = AppTier::shop()->moduleTable('orders');
        $shopPdo = $this->helper->pdoForTable($ordersTable);
        $ordCols = $this->helper->getColumns($ordersTable);
        $optCols = array_intersect(
            [
                'is_shared', 'user_id', 'owner', 'shared_with', 'billing_address',
                'exchange_rate', 'currency_table_no', 'currency_rate_date', 'discount_gross', 'coupon_code',
            ],
            $ordCols
        );
        $optParts = array_map(static fn(string $c): string => "o.`{$c}`", $optCols);
        $coExpr = (new CoOwnerSnapshotColumn())->expressionForTable($shopPdo, $ordersTable, '`o`');
        if ($coExpr !== null) {
            $optParts[] = $coExpr;
        } elseif (in_array(CoOwnerSnapshotColumn::COLUMN, $ordCols, true)) {
            $optParts[] = 'o.`' . CoOwnerSnapshotColumn::COLUMN . '`';
        }
        $optSelect = $optParts !== [] ? implode(', ', $optParts) . ', ' : '';
        $cmpCol = $hasCmp ? 'cmp.`crm_company_id`' : 'NULL AS `crm_company_id`';
        $cntCol = $hasCnt ? 'cnt.`crm_contact_id`' : 'NULL AS `crm_contact_id`';
        $joins = ($hasCmp ? " LEFT JOIN `{$shopPrefix}mod_companies_records` cmp ON cmp.`id` = o.`company_id`" : '')
            . ($hasCnt ? " LEFT JOIN `{$shopPrefix}mod_contacts_records` cnt ON cnt.`id` = o.`contact_id`" : '');

        $sql = 'SELECT o.`id`, o.`order_number`, o.`order_type`, o.`status`, o.`company_id`, o.`contact_id`, '
            . $optSelect
            . 'o.`shipping_address`, o.`shipping_method`, o.`shipping_cost_gross`, o.`payment_method`, '
            . 'o.`payment_status`, o.`total_net`, o.`total_tax`, o.`total_gross`, o.`currency`, '
            . 'o.`crm_order_id`, o.`customer_note`, ' . $cmpCol . ', ' . $cntCol
            . " FROM `{$shopPrefix}mod_orders_records` o" . $joins . ' WHERE o.`id` = :id LIMIT 1';
        $stmt = $shopPdo->prepare($sql);
        $stmt->execute([':id' => $shopOrderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !SharedRecordPolicy::isRecordShared($row)) {
            return null;
        }
        $this->helper->backfillCustomerCrmLinksForOrder($row);

        return $row;
    }

    public function findShopOrderItemsWithCrmLinks(int $shopOrderId): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        if (!$this->helper->tableExists(AppTier::shop()->moduleTable('order_items'))) {
            return [];
        }

        $hasProd = $this->helper->tableExists(AppTier::shop()->moduleTable('products'));
        $hasSrv = $this->helper->tableExists(AppTier::shop()->moduleTable('services'));
        $oiCols = $this->helper->getColumns(AppTier::shop()->moduleTable('order_items'));
        $attrCol = in_array('attributes_snapshot', $oiCols, true)
            ? 'oi.`attributes_snapshot`, '
            : 'NULL AS `attributes_snapshot`, ';
        $prodCols = $hasProd
            ? 'p.`crm_product_id`, p.`unit` AS `product_unit`'
            : 'NULL AS `crm_product_id`, NULL AS `product_unit`';
        $srvCols = $hasSrv
            ? 's.`crm_service_id`, s.`unit` AS `service_unit`'
            : 'NULL AS `crm_service_id`, NULL AS `service_unit`';
        $joins = ($hasProd ? " LEFT JOIN `{$shopPrefix}mod_products_records` p ON p.`id` = oi.`product_id`" : '')
            . ($hasSrv ? " LEFT JOIN `{$shopPrefix}mod_services_records` s ON s.`id` = oi.`service_id`" : '');

        $sql = 'SELECT oi.`id`, oi.`item_type`, oi.`product_id`, oi.`service_id`, oi.`sku`, oi.`name`, '
            . 'oi.`unit_price_net`, oi.`unit_price_gross`, oi.`tax_rate`, oi.`quantity`, oi.`total_gross`, '
            . $attrCol . $prodCols . ', ' . $srvCols
            . " FROM `{$shopPrefix}mod_order_items_records` oi" . $joins
            . ' WHERE oi.`order_id` = :oid ORDER BY oi.`id` ASC';
        $stmt = $this->helper->pdoForTable(AppTier::shop()->moduleTable('order_items'))->prepare($sql);
        $stmt->execute([':oid' => $shopOrderId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findCrmOrderById(int $crmOrderId): ?array
    {
        $crmPrefix = AppTier::crm()->prefix();
        $cols = array_values(array_intersect(
            ['id', 'order_number', 'order_status', 'status', 'special_access', 'shop_order_id', 'order_source'],
            $this->helper->getColumns(AppTier::crm()->moduleTable('orders'))
        ));
        if ($cols === []) {
            return null;
        }
        $colList = '`' . implode('`, `', $cols) . '`';
        $stmt = $this->helper->pdoForTable(AppTier::crm()->moduleTable('orders'))->prepare(
            "SELECT {$colList} FROM `{$crmPrefix}mod_orders_records` WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $crmOrderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findCrmOrderIdByShopOrderId(int $shopOrderId): ?int
    {
        $crmOrdersTable = AppTier::crm()->moduleTable('orders');
        return ShopToCrmCorrelationOwnershipGuard::findCrmOrderIdByShopOrderId(
            $this->helper->pdoForTable($crmOrdersTable),
            $this->helper->getColumns($crmOrdersTable),
            $shopOrderId
        );
    }

    public function findCrmOrderIdByNumber(string $orderNumber): ?int
    {
        $crmPrefix = AppTier::crm()->prefix();
        if ($orderNumber === '' || !$this->helper->tableExists(AppTier::crm()->moduleTable('orders'))) {
            return null;
        }
        $stmt = $this->helper->pdoForTable(AppTier::crm()->moduleTable('orders'))->prepare(
            "SELECT `id` FROM `{$crmPrefix}mod_orders_records` WHERE `order_number` = :num LIMIT 1"
        );
        $stmt->execute([':num' => $orderNumber]);
        $id = $stmt->fetchColumn();

        return ($id !== false && (int) $id > 0) ? (int) $id : null;
    }

    public function findShopOrderForCrmOrder(int $crmOrderId, string $orderNumber, ?int $mappedShopId = null): ?array
    {
        $shopPrefix = AppTier::shop()->prefix();
        if (!$this->helper->tableExists(AppTier::shop()->moduleTable('orders'))) {
            return null;
        }
        $sql = "SELECT `id`, `order_number`, `status`, `payment_status`, `crm_order_id` "
            . "FROM `{$shopPrefix}mod_orders_records` "
            . 'WHERE (:mapped_id IS NOT NULL AND `id` = :mapped_id2) OR `crm_order_id` = :crm_id '
            . "OR (:ord_num <> '' AND `order_number` = :ord_num2) "
            . 'ORDER BY CASE WHEN `crm_order_id` = :crm_id2 THEN 0 ELSE 1 END, `id` DESC LIMIT 1';
        $stmt = $this->helper->pdoForTable(AppTier::shop()->moduleTable('orders'))->prepare($sql);
        $stmt->execute([
            ':mapped_id' => $mappedShopId, ':mapped_id2' => $mappedShopId,
            ':crm_id' => $crmOrderId, ':crm_id2' => $crmOrderId,
            ':ord_num' => $orderNumber, ':ord_num2' => $orderNumber,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function resolveCrmCurrencyId(string $currencyCode): int
    {
        return $this->helper->resolveCrmCurrencyId($currencyCode);
    }

    public function upsertCrmOrderHeader(array $headerData, ?int $existingCrmOrderId = null): int
    {
        $crmPrefix = AppTier::crm()->prefix();
        $headerData['is_shared'] ??= 1;
        $available = array_flip($this->helper->getColumns(AppTier::crm()->moduleTable('orders')));
        $filtered = array_intersect_key($headerData, $available);
        if ($filtered === []) {
            return 0;
        }

        $crmPdo = $this->helper->pdoForTable(AppTier::crm()->moduleTable('orders'));
        if ($existingCrmOrderId !== null && $existingCrmOrderId > 0) {
            return $this->updateExistingCrmOrderHeader($crmPdo, $filtered, $available, $existingCrmOrderId);
        }

        $cols = array_keys($filtered);
        $colSql = '`' . implode('`, `', $cols) . '`';
        $valSql = ':' . implode(', :', $cols);
        $params = [];
        foreach ($filtered as $col => $val) {
            $params[":{$col}"] = $val;
        }
        $crmPdo->prepare("INSERT INTO `{$crmPrefix}mod_orders_records` ({$colSql}) "
            . "VALUES ({$valSql})")->execute($params);

        return (int) $crmPdo->lastInsertId();
    }

    public function replaceCrmOrderInventoryItems(int $crmOrderId, array $inventoryRows): int
    {
        $crmPrefix = AppTier::crm()->prefix();
        if ($crmOrderId <= 0 || !$this->helper->tableExists(AppTier::crm()->prefix() . 'mod_orders_inventory')) {
            return 0;
        }

        $crmPdo = $this->helper->pdoForTable(AppTier::crm()->prefix() . 'mod_orders_inventory');
        $startedTx = !$crmPdo->inTransaction();
        if ($startedTx) {
            $crmPdo->beginTransaction();
        }
        try {
            $crmPdo->prepare("DELETE FROM `{$crmPrefix}mod_orders_inventory` WHERE `record_id` = :rid")
                ->execute([':rid' => $crmOrderId]);

            $ins = $crmPdo->prepare(
                "INSERT INTO `{$crmPrefix}mod_orders_inventory` ("
                . '`record_id`, `item_id`, `item_type`, `item_name`, `currency`, `exchange_rate`, `unit`, '
                . '`quantity`, `unit_price`, `net_amount`, `discount_percent`, `discount_amount`, '
                . '`price_after_discount`, `tax_percent`, `tax_amount`, `gross_amount`, `comment`, `sort_order`, '
                . '`created_by`, `owner`) VALUES ('
                . ':rid, :iid, :itype, :iname, :curr, :exrate, :unit, :qty, :uprice, :net, 0.00, 0.00000000, '
                . ':pad, :taxp, :taxa, :gross, :comm, :sort, 1, 1)'
            );

            $inserted = 0;
            foreach ($inventoryRows as $idx => $row) {
                $netAmt = (float) ($row['net_amount'] ?? 0.0);
                $exRate = isset($row['exchange_rate']) && (float) $row['exchange_rate'] > 0.0
                    ? round((float) $row['exchange_rate'], 8)
                    : 1.0;
                $ins->execute([
                    ':rid' => $crmOrderId, ':iid' => $row['item_id'] ?? null,
                    ':itype' => (string) ($row['item_type'] ?? 'product'),
                    ':iname' => (string) ($row['item_name'] ?? ''),
                    ':curr' => (string) ($row['currency'] ?? 'EUR'), ':exrate' => $exRate,
                    ':unit' => (string) ($row['unit'] ?? 'szt'),
                    ':qty' => (float) ($row['quantity'] ?? 1.0), ':uprice' => (float) ($row['unit_price'] ?? 0.0),
                    ':net' => $netAmt, ':pad' => $netAmt, ':taxp' => (float) ($row['tax_percent'] ?? 0.0),
                    ':taxa' => (float) ($row['tax_amount'] ?? 0.0), ':gross' => (float) ($row['gross_amount'] ?? 0.0),
                    ':comm' => $row['comment'] ?? null, ':sort' => ($idx + 1) * 10,
                ]);
                $inserted++;
            }
            if ($startedTx) {
                $crmPdo->commit();
            }

            return $inserted;
        } catch (PDOException $e) {
            if ($startedTx && $crmPdo->inTransaction()) {
                $crmPdo->rollBack();
            }
            throw $e;
        }
    }

    public function linkShopOrderToCrm(int $shopOrderId, int $crmOrderId): void
    {
        $shopPrefix = AppTier::shop()->prefix();
        if (!$this->helper->tableExists(AppTier::shop()->moduleTable('orders'))) {
            return;
        }
        $this->helper->pdoForTable(AppTier::shop()->moduleTable('orders'))
            ->prepare("UPDATE `{$shopPrefix}mod_orders_records` SET `crm_order_id` = :cid WHERE `id` = :sid")
            ->execute([':cid' => $crmOrderId, ':sid' => $shopOrderId]);
    }

    public function updateShopOrderStatus(int $shopOrderId, string $newStatus, int $crmOrderId): bool
    {
        $shopPrefix = AppTier::shop()->prefix();
        if (!$this->helper->tableExists(AppTier::shop()->moduleTable('orders'))) {
            return false;
        }
        $shopCols = $this->helper->getColumns(AppTier::shop()->moduleTable('orders'));
        $extraSql = ($newStatus === 'delivered' && in_array('delivered_at', $shopCols, true))
            ? ', `delivered_at` = COALESCE(`delivered_at`, CURRENT_TIMESTAMP)'
            : '';
        $params = [':st' => $newStatus, ':cid' => $crmOrderId, ':sid' => $shopOrderId];
        if ($crmOrderId > 0 && $this->helper->tableExists(AppTier::crm()->moduleTable('orders'))) {
            $crmMeta = $this->helper->fetchCrmOrderLogisticsAndPaymentMeta($crmOrderId);
            if (!empty($crmMeta['tracking_number']) && in_array('tracking_number', $shopCols, true)) {
                $extraSql .= ', `tracking_number` = :trk';
                $params[':trk'] = (string) $crmMeta['tracking_number'];
            }
            if (!empty($crmMeta['carrier_url']) && in_array('carrier_url', $shopCols, true)) {
                $extraSql .= ', `carrier_url` = :curl';
                $params[':curl'] = (string) $crmMeta['carrier_url'];
            }
            $crmPaid = ($crmMeta['payment_status'] ?? '') === 'paid'
                || ($crmMeta['invoicing_status'] ?? '') === 'invoiced';
            if ($crmPaid && in_array('payment_status', $shopCols, true)) {
                $extraSql .= ", `payment_status` = CASE WHEN `payment_status` = 'pending' "
                    . "THEN 'paid' ELSE `payment_status` END";
            }
        }
        $stmt = $this->helper->pdoForTable(AppTier::shop()->moduleTable('orders'))->prepare(
            "UPDATE `{$shopPrefix}mod_orders_records` SET `status` = :st, `crm_order_id` = COALESCE(`crm_order_id`, "
                . ":cid)"
            . $extraSql . ' WHERE `id` = :sid'
        );
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    public function findUnsyncedShopOrderIds(int $limit = 100): array
    {
        return $this->reconciliationReader->findUnsyncedShopOrderIds($limit);
    }

    public function findLinkedOrderPairsForReconciliation(int $limit = 200): array
    {
        return $this->reconciliationReader->findLinkedOrderPairsForReconciliation($limit);
    }

    public function enqueueRetryJob(
        string $sourceTier, string $targetTier, string $moduleName, int $sourceRecordId, string $op, string $err
    ): void {
        $this->helper->enqueueRetryJob($sourceTier, $targetTier, $moduleName, $sourceRecordId, $op, $err);
    }

    /**
     * @param array<string, mixed> $filtered
     * @param array<string, int>   $available
     */
    private function updateExistingCrmOrderHeader(
        PDO $crmPdo,
        array $filtered,
        array $available,
        int $existingCrmOrderId
    ): int {
        $crmPrefix = AppTier::crm()->prefix();
        $nextSt = (string) ($filtered['order_status'] ?? '');
        unset(
            $filtered['created_by'], $filtered['owner'], $filtered['order_number'],
            $filtered['order_status'], $filtered['special_access'], $filtered['shop_order_id'],
            $filtered['order_source']
        );
        $sets = [];
        $params = [':id' => $existingCrmOrderId];
        foreach ($filtered as $col => $val) {
            $sets[] = "`{$col}` = :u_{$col}";
            $params[":u_{$col}"] = $val;
        }
        if (isset($available['order_status']) && $nextSt === 'cancelled') {
            $sets[] = "`order_status` = 'cancelled'";
        } elseif (isset($available['order_status']) && $nextSt === 'in_progress') {
            $sets[] = "`order_status` = CASE WHEN `order_status` = 'created' "
                . "THEN 'in_progress' ELSE `order_status` END";
        }
        $accessGuard = isset($available['special_access']) ? ' AND `special_access` = 1' : '';
        if ($sets !== []) {
            $sql = "UPDATE `{$crmPrefix}mod_orders_records` SET " . implode(', ', $sets)
                . " WHERE `id` = :id{$accessGuard}";
            $crmPdo->prepare($sql)->execute($params);
        }

        return $existingCrmOrderId;
    }
}
