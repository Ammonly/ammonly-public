<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Sync\Domain\Policy\SharedRecordPolicy;
use App\Core\Sync\Domain\Repository\CmsOrderSyncRepositoryInterface;
use App\Core\Sync\Infrastructure\Security\CmsToWorkspaceCorrelationOwnershipGuard;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/** SQL implementation of CmsOrderSyncRepositoryInterface supporting MariaDB and SQLite test engines. */
final readonly class SqlCmsOrderSyncRepository implements CmsOrderSyncRepositoryInterface
{
    private SqlCmsCustomerSyncHelper $helper;
    private SqlCmsOrderReconciliationReader $reconciliationReader;

    public function __construct(PDO $pdo, ?SqlCmsCustomerSyncHelper $helper = null)
    {
        $this->helper = $helper ?? new SqlCmsCustomerSyncHelper($pdo);
        $this->reconciliationReader = new SqlCmsOrderReconciliationReader($this->helper);
    }

    public function hasOrderTables(): bool
    {
        return $this->helper->tableExists(AppTier::workspace()->moduleTable('orders'))
            && $this->helper->tableExists(AppTier::cms()->moduleTable('orders'));
    }

    public function canAccessTier(string $tier): bool
    {
        return match ($tier) {
            'workspace', 'crm' => $this->helper->tableExists(AppTier::workspace()->moduleTable('orders')),
            'cms', 'shop'      => $this->helper->tableExists(AppTier::cms()->moduleTable('orders')),
            default            => false,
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
        $ordersTable = AppTier::cms()->moduleTable('orders');
        if (!$this->helper->tableExists($ordersTable)) {
            return null;
        }
        $shopPdo = $this->helper->getPdo();
        $ordCols = $this->helper->getColumns($ordersTable);
        $optParts = array_map(
            static fn(string $c): string => "o.`{$c}`",
            array_intersect(
                [
                    'is_shared', 'user_id', 'owner', 'shared_with', 'billing_address',
                    'exchange_rate', 'currency_table_no', 'currency_rate_date', 'discount_gross', 'coupon_code',
                ],
                $ordCols
            )
        );
        $coExpr = (new CoOwnerSnapshotColumn())->expressionForTable($shopPdo, $ordersTable, '`o`');
        if ($coExpr !== null) {
            $optParts[] = $coExpr;
        } elseif (in_array(CoOwnerSnapshotColumn::COLUMN, $ordCols, true)) {
            $optParts[] = 'o.`' . CoOwnerSnapshotColumn::COLUMN . '`';
        }
        $optSelect = $optParts !== [] ? implode(', ', $optParts) . ', ' : '';

        $sql = 'SELECT o.`id`, o.`order_number`, o.`order_type`, o.`status`, o.`company_id`, o.`contact_id`, '
            . $optSelect . 'o.`shipping_address`, o.`shipping_method`, o.`shipping_cost_gross`, o.`payment_method`, '
            . 'o.`payment_status`, o.`total_net`, o.`total_tax`, o.`total_gross`, o.`currency`, o.`customer_note`'
            . " FROM `{$ordersTable}` o WHERE o.`id` = :id LIMIT 1";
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
        $itemsTable = AppTier::cms()->moduleTable('order_items');
        if (!$this->helper->tableExists($itemsTable)) {
            return [];
        }
        $shopPrefix = AppTier::cms()->prefix();
        $hasProd = $this->helper->tableExists(AppTier::cms()->moduleTable('products'));
        $hasSrv = $this->helper->tableExists(AppTier::cms()->moduleTable('services'));
        $oiCols = $this->helper->getColumns($itemsTable);
        $pCols = $hasProd ? $this->helper->getColumns(AppTier::cms()->moduleTable('products')) : [];
        $sCols = $hasSrv ? $this->helper->getColumns(AppTier::cms()->moduleTable('services')) : [];
        $attrCol = in_array('attributes_snapshot', $oiCols, true)
            ? 'oi.`attributes_snapshot`, ' : 'NULL AS `attributes_snapshot`, ';
        $pUnitExpr = in_array('unit', $pCols, true)
            ? 'p.`unit` AS `product_unit`' : 'NULL AS `product_unit`';
        $sUnitExpr = in_array('unit', $sCols, true)
            ? 's.`unit` AS `service_unit`' : 'NULL AS `service_unit`';
        $joins = ($hasProd ? " LEFT JOIN `{$shopPrefix}mod_products_records` p ON p.`id` = oi.`product_id`" : '')
            . ($hasSrv ? " LEFT JOIN `{$shopPrefix}mod_services_records` s ON s.`id` = oi.`service_id`" : '');

        $sql = 'SELECT oi.`id`, oi.`item_type`, oi.`product_id`, oi.`service_id`, oi.`sku`, oi.`name`, '
            . 'oi.`unit_price_net`, oi.`unit_price_gross`, oi.`tax_rate`, oi.`quantity`, oi.`total_gross`, '
            . "{$attrCol}{$pUnitExpr}, {$sUnitExpr}"
            . " FROM `{$itemsTable}` oi{$joins}"
            . ' WHERE oi.`order_id` = :oid ORDER BY oi.`id` ASC';
        $stmt = $this->helper->getPdo()->prepare($sql);
        $stmt->execute([':oid' => $shopOrderId]);

        return $this->enrichOrderItemsWorkspaceCatalogIds($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function enrichOrderItemsWorkspaceCatalogIds(array $rows): array
    {
        $inspector = new SqlCmsSalesSyncSchemaInspector($this->helper->getPdo(), $this->helper);
        foreach ($rows as &$item) {
            $pId = isset($item['product_id']) ? (int) $item['product_id'] : 0;
            $sId = isset($item['service_id']) ? (int) $item['service_id'] : 0;
            $item['workspace_product_id'] = $pId > 0 ? $inspector->resolveCrmProductId($pId) : null;
            $item['workspace_service_id'] = $sId > 0 ? $inspector->resolveCrmServiceId($sId) : null;
        }
        unset($item);

        return $rows;
    }

    public function findCrmOrderById(int $crmOrderId): ?array
    {
        $table = AppTier::workspace()->moduleTable('orders');
        $cols = array_values(array_intersect(
            ['id', 'order_number', 'order_status', 'status', 'special_access', 'order_source'],
            $this->helper->getColumns($table)
        ));
        if ($cols === []) {
            return null;
        }
        $stmt = $this->helper->getPdo()->prepare(
            'SELECT `' . implode('`, `', $cols) . "` FROM `{$table}` WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $crmOrderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findCrmOrderIdByShopOrderId(int $shopOrderId): ?int
    {
        return CmsToWorkspaceCorrelationOwnershipGuard::findCrmOrderIdByShopOrderId(
            $this->helper->getPdo(),
            $this->helper->getColumns(AppTier::workspace()->moduleTable('orders')),
            $shopOrderId
        );
    }

    public function findCrmOrderIdByNumber(string $orderNumber): ?int
    {
        $table = AppTier::workspace()->moduleTable('orders');
        if ($orderNumber === '' || !$this->helper->tableExists($table)) {
            return null;
        }
        $stmt = $this->helper->getPdo()->prepare("SELECT `id` FROM `{$table}` WHERE `order_number` = :num LIMIT 1");
        $stmt->execute([':num' => $orderNumber]);
        $id = $stmt->fetchColumn();

        return ($id !== false && (int) $id > 0) ? (int) $id : null;
    }

    public function findShopOrderForCrmOrder(int $crmOrderId, string $orderNumber, ?int $mappedShopId = null): ?array
    {
        $ordersTable = AppTier::cms()->moduleTable('orders');
        if (!$this->helper->tableExists($ordersTable)) {
            return null;
        }
        $resolvedMapId = $mappedShopId
            ?? (new SqlSyncIdentityMapRepository($this->helper->getPdo()))
                ->resolveTargetId('workspace', 'orders', $crmOrderId, 'cms', 'cms_orders');
        $sql = "SELECT `id`, `order_number`, `status`, `payment_status` FROM `{$ordersTable}` "
            . 'WHERE (:mapped_id IS NOT NULL AND `id` = :mapped_id2) '
            . "OR (:ord_num <> '' AND `order_number` = :ord_num2) "
            . 'ORDER BY CASE WHEN :mapped_id3 IS NOT NULL AND `id` = :mapped_id4 THEN 0 ELSE 1 END, `id` DESC LIMIT 1';
        $stmt = $this->helper->getPdo()->prepare($sql);
        $stmt->execute([
            ':mapped_id'  => $resolvedMapId,
            ':mapped_id2' => $resolvedMapId,
            ':mapped_id3' => $resolvedMapId,
            ':mapped_id4' => $resolvedMapId,
            ':ord_num'    => $orderNumber,
            ':ord_num2'   => $orderNumber,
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
        $table = AppTier::workspace()->moduleTable('orders');
        $headerData['is_shared'] ??= 1;
        $available = array_flip($this->helper->getColumns($table));
        $filtered = array_intersect_key($headerData, $available);
        if ($filtered === []) {
            return 0;
        }
        $crmPdo = $this->helper->getPdo();
        if ($existingCrmOrderId !== null && $existingCrmOrderId > 0) {
            return $this->updateExistingCrmOrderHeader($crmPdo, $filtered, $available, $existingCrmOrderId);
        }
        $cols = array_keys($filtered);
        $params = [];
        foreach ($filtered as $col => $val) {
            $params[":{$col}"] = $val;
        }
        $crmPdo->prepare(
            "INSERT INTO `{$table}` (`" . implode('`, `', $cols) . '`) VALUES (:' . implode(', :', $cols) . ')'
        )->execute($params);

        return (int) $crmPdo->lastInsertId();
    }

    public function replaceWorkspaceOrderLineItems(int $workspaceOrderId, array $lineItemRows): int
    {
        $table = AppTier::workspace()->prefix() . 'mod_orders_line_items';
        if ($workspaceOrderId <= 0 || !$this->helper->tableExists($table)) {
            return 0;
        }
        $crmPdo = $this->helper->getPdo();
        $startedTx = !$crmPdo->inTransaction();
        if ($startedTx) {
            $crmPdo->beginTransaction();
        }
        try {
            $crmPdo->prepare("DELETE FROM `{$table}` WHERE `record_id` = :rid")
                ->execute([':rid' => $workspaceOrderId]);
            $ins = $crmPdo->prepare(
                "INSERT INTO `{$table}` ("
                . '`record_id`, `item_id`, `item_type`, `item_name`, `currency`, `exchange_rate`, `unit`, '
                . '`quantity`, `unit_price`, `net_amount`, `discount_percent`, `discount_amount`, '
                . '`price_after_discount`, `tax_percent`, `tax_amount`, `gross_amount`, `comment`, `sort_order`, '
                . '`created_by`, `owner`) VALUES ('
                . ':rid, :iid, :itype, :iname, :curr, :exrate, :unit, :qty, :uprice, :net, 0.00, 0.00000000, '
                . ':pad, :taxp, :taxa, :gross, :comm, :sort, 1, 1)'
            );
            foreach ($lineItemRows as $idx => $row) {
                $netAmt = (float) ($row['net_amount'] ?? 0.0);
                $exRate = isset($row['exchange_rate']) && (float) $row['exchange_rate'] > 0.0
                    ? round((float) $row['exchange_rate'], 8) : 1.0;
                $ins->execute([
                    ':rid' => $workspaceOrderId, ':iid' => $row['item_id'] ?? null,
                    ':itype' => (string) ($row['item_type'] ?? 'product'),
                    ':iname' => (string) ($row['item_name'] ?? ''),
                    ':curr' => (string) ($row['currency'] ?? ''), ':exrate' => $exRate,
                    ':unit' => (string) ($row['unit'] ?? 'pcs'),
                    ':qty' => (float) ($row['quantity'] ?? 1.0), ':uprice' => (float) ($row['unit_price'] ?? 0.0),
                    ':net' => $netAmt, ':pad' => $netAmt, ':taxp' => (float) ($row['tax_percent'] ?? 0.0),
                    ':taxa' => (float) ($row['tax_amount'] ?? 0.0), ':gross' => (float) ($row['gross_amount'] ?? 0.0),
                    ':comm' => $row['comment'] ?? null, ':sort' => ($idx + 1) * 10,
                ]);
            }
            if ($startedTx) {
                $crmPdo->commit();
            }

            return count($lineItemRows);
        } catch (PDOException $e) {
            if ($startedTx && $crmPdo->inTransaction()) {
                $crmPdo->rollBack();
            }
            throw $e;
        }
    }

    public function linkShopOrderToCrm(int $shopOrderId, int $crmOrderId): void
    {
        unset($shopOrderId, $crmOrderId);
    }

    public function updateShopOrderStatus(int $shopOrderId, string $newStatus, int $crmOrderId): bool
    {
        $ordersTable = AppTier::cms()->moduleTable('orders');
        if (!$this->helper->tableExists($ordersTable)) {
            return false;
        }
        $shopCols = $this->helper->getColumns($ordersTable);
        $extraSql = ($newStatus === 'delivered' && in_array('delivered_at', $shopCols, true))
            ? ', `delivered_at` = COALESCE(`delivered_at`, CURRENT_TIMESTAMP)'
            : '';
        $params = [':st' => $newStatus, ':sid' => $shopOrderId];
        if ($crmOrderId > 0 && $this->helper->tableExists(AppTier::workspace()->moduleTable('orders'))) {
            $extraSql .= $this->helper->appendOrderLogisticsSyncSql($crmOrderId, $shopCols, $params);
        }
        $stmt = $this->helper->getPdo()->prepare(
            "UPDATE `{$ordersTable}` SET `status` = :st{$extraSql} WHERE `id` = :sid"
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
        $table = AppTier::workspace()->moduleTable('orders');
        $nextSt = (string) ($filtered['order_status'] ?? '');
        unset(
            $filtered['created_by'], $filtered['owner'], $filtered['order_number'],
            $filtered['order_status'], $filtered['special_access'], $filtered['order_source']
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
            $sql = "UPDATE `{$table}` SET " . implode(', ', $sets) . " WHERE `id` = :id{$accessGuard}";
            $crmPdo->prepare($sql)->execute($params);
        }

        return $existingCrmOrderId;
    }
}
