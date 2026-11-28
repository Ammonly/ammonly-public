<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;
use PDOException;

/**
 * PDO repository for Customer Portal 2.0 RMA Threading (`#50/#2050 Tickets` + `#85/#2085 Comments`),
 * Shopping Lists, `+10%` eWallet Return Bonuses, and EU 2023/2673 2-Step Electronic Contract Withdrawal.
 */
final readonly class SqlShopAftersalesExtendedRepository
{
    private const string RETURNS_TABLE = 's_mod_returns_records';
    private const string LISTS_TABLE = 's_mod_shopping_lists_records';
    private const string SHOP_COMMENTS_TABLE = 's_mod_complaint_comments_records';
    private const string SQL_INS_PREFIX = 'INSERT INTO `';
    private const string SQL_FROM_PREFIX = 'FROM `';

    public function __construct(private PDO $pdo)
    {
    }

    /** @return ?array<string, mixed> */
    public function findCustomerComplaintWithOrder(int $complaintId, int $customerId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.`id`, c.`complaint_number`, c.`order_id`, c.`customer_id`, c.`crm_ticket_id`, '
            . 'c.`helpdesk_ticket_id`, c.`ticket_no`, c.`contact_person`, c.`contact_email`, c.`contact_phone`, '
            . 'c.`status`, c.`resolution_type`, c.`defect_description`, c.`attachments_json`, '
            . 'c.`internal_notes`, c.`assigned_user_id`, c.`resolved_at`, c.`created_at`, c.`updated_at`, '
            . 'o.`order_number` '
            . 'FROM `s_mod_complaints_records` c '
            . 'INNER JOIN `s_mod_orders_records` o ON o.`id` = c.`order_id` '
            . 'WHERE c.`id` = :id AND c.`customer_id` = :cid LIMIT 1'
        );
        $stmt->execute([':id' => $complaintId, ':cid' => $customerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function updateComplaintAttachments(int $complaintId, string $attachmentsJson): void
    {
        $upd = $this->pdo->prepare(
            'UPDATE `s_mod_complaints_records` SET `attachments_json` = :att WHERE `id` = :id'
        );
        $upd->execute([':att' => $attachmentsJson, ':id' => $complaintId]);
    }

    public function insertComplaintComment(
        int $complaintId,
        string $cleanMsg,
        string $author,
        ?string $attachmentsJson = null
    ): int {
        if (
            $complaintId <= 0
            || SqlTableSchemaHelper::getTableColumns($this->pdo, self::SHOP_COMMENTS_TABLE) === []
        ) {
            return 0;
        }
        $ins = $this->pdo->prepare(
            self::SQL_INS_PREFIX . self::SHOP_COMMENTS_TABLE . '` '
            . '(`complaint_id`, `content`, `author_display_name`, `author_origin_type`, '
            . '`attachments_json`, `is_synced`, `special_access`) '
            . "VALUES (:cid, :cnt, :auth, 'helpdesk_contact', :att, 0, 1)"
        );
        $ins->execute([
            ':cid'  => $complaintId,
            ':cnt'  => $cleanMsg,
            ':auth' => $author,
            ':att'  => $attachmentsJson,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @return list<array<string, mixed>> */
    public function fetchComplaintComments(int $complaintId): array
    {
        if (
            $complaintId <= 0
            || SqlTableSchemaHelper::getTableColumns($this->pdo, self::SHOP_COMMENTS_TABLE) === []
        ) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `crm_comment_id`, `content`, `author_display_name`, `author_origin_type`, '
            . '`attachments_json`, `is_synced`, `created_at` '
            . self::SQL_FROM_PREFIX . self::SHOP_COMMENTS_TABLE . '` '
            . 'WHERE `complaint_id` = :cid AND `special_access` = 1 '
            . 'ORDER BY `id` ASC LIMIT 100'
        );
        $stmt->execute([':cid' => $complaintId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<array<string, mixed>> $items */
    public function insertShoppingListWithItems(int $customerId, string $cleanName, array $items): int
    {
        $ins = $this->pdo->prepare(
            self::SQL_INS_PREFIX . self::LISTS_TABLE . '` (`customer_id`, `list_name`) VALUES (:cid, :nm)'
        );
        $ins->execute([':cid' => $customerId, ':nm' => $cleanName]);
        $listId = (int) $this->pdo->lastInsertId();

        $itemStmt = $this->pdo->prepare(
            'INSERT INTO `s_mod_shopping_list_items_records` '
            . '(`list_id`, `item_type`, `product_id`, `variant_id`, `service_id`, `item_name`, `sku`, `quantity`) '
            . 'VALUES (:lid, :tp, :pid, :vid, :sid, :nm, :sku, :qty)'
        );
        foreach ($items as $it) {
            $itemStmt->execute([
                ':lid' => $listId,
                ':tp'  => $it['item_type'],
                ':pid' => $it['product_id'],
                ':vid' => $it['variant_id'],
                ':sid' => $it['service_id'],
                ':nm'  => $it['item_name'],
                ':sku' => $it['sku'],
                ':qty' => $it['quantity'],
            ]);
        }

        return $listId;
    }

    /** @return list<array<string, mixed>> */
    public function fetchShoppingLists(int $customerId): array
    {
        if ($customerId <= 0 || SqlTableSchemaHelper::getTableColumns($this->pdo, self::LISTS_TABLE) === []) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT l.`id`, l.`list_name`, l.`created_at`, COUNT(i.`id`) AS `items_count` '
            . self::SQL_FROM_PREFIX . self::LISTS_TABLE . '` l '
            . 'LEFT JOIN `s_mod_shopping_list_items_records` i ON i.`list_id` = l.`id` '
            . 'WHERE l.`customer_id` = :cid AND l.`special_access` = 1 '
            . 'GROUP BY l.`id`, l.`list_name`, l.`created_at` ORDER BY l.`id` DESC LIMIT 25'
        );
        $stmt->execute([':cid' => $customerId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return ?list<array<string, mixed>> `null` when shopping list is not owned by customer */
    public function fetchOwnedShoppingListItems(int $listId, int $customerId): ?array
    {
        $chk = $this->pdo->prepare(
            'SELECT `id` ' . self::SQL_FROM_PREFIX . self::LISTS_TABLE . '` '
            . 'WHERE `id` = :lid AND `customer_id` = :cid AND `special_access` = 1 LIMIT 1'
        );
        $chk->execute([':lid' => $listId, ':cid' => $customerId]);
        if (!$chk->fetchColumn()) {
            return null;
        }
        $itemsStmt = $this->pdo->prepare(
            'SELECT `item_type`, `product_id`, `variant_id`, `service_id`, `quantity` '
            . 'FROM `s_mod_shopping_list_items_records` WHERE `list_id` = :lid'
        );
        $itemsStmt->execute([':lid' => $listId]);

        /** @var list<array<string, mixed>> */
        return $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function markReturnAsEwalletBonus(int $returnId, int $customerId, float $bonusGross): void
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::RETURNS_TABLE);
        if (isset($cols['refund_payout_method'])) {
            $tbl = self::RETURNS_TABLE;
            $upd = $this->pdo->prepare(
                "UPDATE `{$tbl}` SET `refund_payout_method` = 'ewallet_bonus', "
                . '`total_refund_gross` = :amt WHERE `id` = :id AND `customer_id` = :cid'
            );
            $upd->execute([':amt' => $bonusGross, ':id' => $returnId, ':cid' => $customerId]);
        }
    }

    public function stageReturnPayoutMethod(int $returnId, int $customerId, string $payoutMethod): void
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::RETURNS_TABLE);
        if (isset($cols['refund_payout_method']) && in_array($payoutMethod, ['iban', 'ewallet_bonus'], true)) {
            $tbl = self::RETURNS_TABLE;
            $upd = $this->pdo->prepare(
                "UPDATE `{$tbl}` SET `refund_payout_method` = :pm "
                . "WHERE `id` = :id AND `customer_id` = :cid AND `status` = 'submitted'"
            );
            $upd->execute([':pm' => $payoutMethod, ':id' => $returnId, ':cid' => $customerId]);
        }
    }

    public function settleApprovedReturnAsEwalletBonus(int $returnId, int $customerId, float $bonusGross): bool
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::RETURNS_TABLE);
        if ($cols === []) {
            return false;
        }
        $tbl = self::RETURNS_TABLE;
        $pmSql = isset($cols['refund_payout_method']) ? "`refund_payout_method` = 'ewallet_bonus', " : '';
        $refAtSql = isset($cols['refunded_at']) ? ', `refunded_at` = :now' : '';
        $amtCol = isset($cols['total_refund_gross']) ? 'total_refund_gross' : 'refund_amount';
        $params = [':amt' => $bonusGross, ':id' => $returnId, ':cid' => $customerId];
        if (isset($cols['refunded_at'])) {
            $params[':now'] = gmdate('Y-m-d H:i:s');
        }
        $upd = $this->pdo->prepare(
            "UPDATE `{$tbl}` SET `status` = 'refunded', {$pmSql}`{$amtCol}` = :amt{$refAtSql} "
            . "WHERE `id` = :id AND `customer_id` = :cid AND `status` = 'received'"
        );
        $upd->execute($params);

        return $upd->rowCount() === 1;
    }

    public function isEwalletTableAvailable(): bool
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_ewallet_accounts_records') !== [];
    }

    /** @return ?array<string, mixed> */
    public function findOrderByNumber(string $orderNumber): ?array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_orders_records');
        $opt = [];
        foreach (['payment_status', 'delivered_at', 'discount_gross', 'total_gross', 'shipping_cost_gross'] as $c) {
            if (isset($cols[$c])) {
                $opt[] = '`' . $c . '`';
            }
        }
        $optSql = $opt !== [] ? ', ' . implode(', ', $opt) : '';
        $accessSql = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `order_number`, `user_id`, `order_type`, `status`, `currency`, `billing_address`, '
            . "`created_at`, `updated_at`{$optSql} FROM `s_mod_orders_records` "
            . "WHERE `order_number` = :ono{$accessSql} LIMIT 1"
        );
        $stmt->execute([':ono' => $orderNumber]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function lockOrderRow(int $orderId): void
    {
        if ($orderId <= 0 || (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return;
        }
        $stmt = $this->pdo->prepare('SELECT `id` FROM `s_mod_orders_records` WHERE `id` = :oid FOR UPDATE');
        $stmt->execute([':oid' => $orderId]);
        $stmt->fetchColumn();
    }

    /** @return array<int, int> Map of `order_item_id => active_returned_qty` */
    public function sumActiveReturnedQuantitiesByOrder(int $orderId): array
    {
        $hasItems = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_return_items_records') !== [];
        $hasReturns = SqlTableSchemaHelper::getTableColumns($this->pdo, self::RETURNS_TABLE) !== [];
        if ($orderId <= 0 || !$hasItems || !$hasReturns) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT ri.`order_item_id`, COALESCE(SUM(ri.`quantity`), 0) AS `ret_qty` '
            . 'FROM `s_mod_return_items_records` ri '
            . 'INNER JOIN `' . self::RETURNS_TABLE . '` r ON r.`id` = ri.`return_id` '
            . "WHERE r.`order_id` = :oid AND r.`status` NOT IN ('rejected', 'cancelled') "
            . 'GROUP BY ri.`order_item_id`'
        );
        $stmt->execute([':oid' => $orderId]);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $map[(int) $r['order_item_id']] = (int) $r['ret_qty'];
        }

        return $map;
    }

    /** @return list<array<string, mixed>> */
    public function fetchOrderItemsForWithdrawal(int $orderId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `product_id`, `variant_id`, `sku`, `name`, `unit_price_gross`, `quantity` '
            . 'FROM `s_mod_order_items_records` WHERE `order_id` = :oid ORDER BY `id` ASC'
        );
        $stmt->execute([':oid' => $orderId]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed>      $payload
     * @param list<array<string, mixed>> $items
     */
    public function persistConfirmedWithdrawal(array $payload, array $items): int
    {
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $returnId = $this->insertReturnHeader($payload);
            $stmt = $this->pdo->prepare(
                'INSERT INTO `s_mod_return_items_records` '
                . '(`return_id`, `order_item_id`, `product_id`, `variant_id`, `product_name`, `sku`, '
                . '`unit_price_gross`, `quantity`, `refund_gross`, `total_gross`) '
                . 'VALUES (:rid, :oiid, :pid, :vid, :pname, :sku, :ugross, :qty, :rgross, :tgross)'
            );
            foreach ($items as $it) {
                $stmt->execute([
                    ':rid' => $returnId, ':oiid' => $it['order_item_id'], ':pid' => $it['product_id'],
                    ':vid' => $it['variant_id'], ':pname' => $it['product_name'], ':sku' => $it['sku'],
                    ':ugross' => $it['unit_price_gross'], ':qty' => $it['quantity'],
                    ':rgross' => $it['refund_gross'], ':tgross' => $it['refund_gross'],
                ]);
            }
            if ($ownTx) {
                $this->pdo->commit();
            }
            return $returnId;
        } catch (PDOException $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return ?array{header: array<string, mixed>, items: list<array<string, mixed>>} */
    public function fetchReturnWithItemsByNumber(string $returnNumber): ?array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::RETURNS_TABLE);
        if (!isset($cols['access_token_hash'])) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT r.`id`, r.`return_number`, r.`order_id`, r.`guest_email`, r.`iban`, r.`return_reason`, '
            . 'r.`total_refund_gross`, r.`confirmed_at`, r.`created_at`, r.`access_token_hash`, '
            . 'o.`order_number`, o.`currency`, o.`billing_address`, o.`created_at` AS `order_date` '
            . self::SQL_FROM_PREFIX . self::RETURNS_TABLE . '` r '
            . 'JOIN `s_mod_orders_records` o ON o.`id` = r.`order_id` '
            . 'WHERE r.`return_number` = :rno LIMIT 1'
        );
        $stmt->execute([':rno' => $returnNumber]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $itemStmt = $this->pdo->prepare(
            'SELECT `product_name`, `sku`, `quantity`, `unit_price_gross`, `refund_gross` '
            . 'FROM `s_mod_return_items_records` WHERE `return_id` = :rid ORDER BY `id` ASC'
        );
        $itemStmt->execute([':rid' => (int) $row['id']]);

        return ['header' => $row, 'items' => $itemStmt->fetchAll(PDO::FETCH_ASSOC)];
    }

    /** @param array<string, mixed> $payload */
    private function insertReturnHeader(array $payload): int
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, self::RETURNS_TABLE);
        $data = [
            'return_number'      => $payload['return_number'],
            'order_id'           => $payload['order_id'],
            'customer_id'        => $payload['customer_id'],
            'status'             => 'submitted',
            'iban'               => $payload['iban'],
            'return_reason'      => $payload['return_reason'],
            'total_refund_gross' => $payload['total_refund_gross'],
        ];
        foreach (['guest_email', 'access_token_hash', 'confirmed_at'] as $optCol) {
            if (isset($cols[$optCol])) {
                $data[$optCol] = $payload[$optCol] ?? null;
            }
        }
        $colNames = array_keys($data);
        $sqlCols = '`' . implode('`, `', $colNames) . '`';
        $sqlVals = ':' . implode(', :', $colNames);
        $params = [];
        foreach ($data as $k => $v) {
            $params[':' . $k] = $v;
        }
        $this->pdo->prepare(
            self::SQL_INS_PREFIX . self::RETURNS_TABLE . "` ({$sqlCols}) VALUES ({$sqlVals})"
        )->execute($params);

        return (int) $this->pdo->lastInsertId();
    }
}
