<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Cart\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Shop\Cart\Domain\Model\CartItem;
use PDO;

/**
 * PDO persistence repository for eWallet accounts/ledgers, Gift Cards, cart coupon persistence,
 * Save-for-Later items, and bulk SKU lookup.
 */
final readonly class SqlShopCartWalletAndSavedRepository
{
    private const string TBL_ACCOUNTS = 's_mod_ewallet_accounts_records';
    private const string SQL_UPD_PREFIX = 'UPDATE `s_mod_ewallet_accounts_records` SET ';

    public function __construct(
        private PDO $pdo
    ) {
    }

    public function hasWalletSchema(): bool
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, self::TBL_ACCOUNTS) !== [];
    }

    /** @return ?array<string, mixed> */
    public function fetchWalletAccountRow(int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT `available_balance_gross`, `escrow_balance_gross`, `loyalty_points`, `currency` '
            . 'FROM `s_mod_ewallet_accounts_records` WHERE `user_id` = :uid LIMIT 1'
        );
        $stmt->execute([':uid' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function ensureWalletRow(int $userId): void
    {
        $chk = $this->pdo->prepare('SELECT `id` FROM `s_mod_ewallet_accounts_records` WHERE `user_id` = :u LIMIT 1');
        $chk->execute([':u' => $userId]);
        if ($chk->fetchColumn() !== false) {
            return;
        }
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'sqlite'
            ? 'INSERT OR IGNORE INTO `s_mod_ewallet_accounts_records` (`user_id`) VALUES (:u)'
            : 'INSERT IGNORE INTO `s_mod_ewallet_accounts_records` (`user_id`) VALUES (:u)';
        $this->pdo->prepare($sql)->execute([':u' => $userId]);
    }

    public function insertLedgerAndCreditBalance(
        int $userId,
        ?int $orderId,
        string $entryType,
        bool $isImmediate,
        float $amt,
        int $points,
        string $unlocksAt
    ): void {
        $this->ensureWalletRow($userId);
        $status = $isImmediate ? 'available' : 'escrow';
        $ins = $this->pdo->prepare(
            'INSERT INTO `s_mod_ewallet_ledger_records` '
            . '(`user_id`, `order_id`, `entry_type`, `status`, `amount_gross`, `points_delta`, `unlocks_at`) '
            . 'VALUES (:uid, :oid, :type, :st, :amt, :pts, :unl)'
        );
        $ins->execute([
            ':uid' => $userId, ':oid' => $orderId, ':type' => $entryType,
            ':st' => $status, ':amt' => $amt, ':pts' => $points, ':unl' => $unlocksAt,
        ]);

        if ($isImmediate) {
            $upd = $this->pdo->prepare(
                self::SQL_UPD_PREFIX
                . '`available_balance_gross` = `available_balance_gross` + :amt, '
                . '`loyalty_points` = `loyalty_points` + :pts WHERE `user_id` = :uid'
            );
            $upd->execute([':amt' => $amt, ':pts' => $points, ':uid' => $userId]);
            return;
        }

        $upd = $this->pdo->prepare(
            self::SQL_UPD_PREFIX . '`escrow_balance_gross` = `escrow_balance_gross` + :amt WHERE `user_id` = :uid'
        );
        $upd->execute([':amt' => $amt, ':uid' => $userId]);
    }

    public function releaseDueEscrowRows(int $userId, string $nowStr): int
    {
        return (new SqlShopEwalletEscrowAndGiftCardRepository($this->pdo))
            ->releaseDueEscrowRows($userId, $nowStr, $this->ensureWalletRow(...));
    }

    public function voidOrderEscrowRows(int $orderId): int
    {
        return (new SqlShopEwalletEscrowAndGiftCardRepository($this->pdo))
            ->voidOrderEscrowRows($orderId, $this->hasWalletSchema());
    }

    public function releaseAllDueEscrowRows(string $nowStr): int
    {
        if (!$this->hasWalletSchema()) {
            return 0;
        }
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT `user_id` FROM `s_mod_ewallet_ledger_records` '
            . "WHERE `status` = 'escrow' AND `unlocks_at` <= :now LIMIT 100"
        );
        $stmt->execute([':now' => $nowStr]);
        $released = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            $released += $this->releaseDueEscrowRows((int) $uid, $nowStr);
        }

        return $released;
    }

    /** @return ?array<string, mixed> */
    public function consumeGiftCardRow(string $code, string $nowStr): ?array
    {
        return (new SqlShopEwalletEscrowAndGiftCardRepository($this->pdo))->consumeGiftCardRow($code, $nowStr);
    }

    public function debitWalletAndRecordRedemption(int $userId, float $debit, ?int $orderId): bool
    {
        $upd = $this->pdo->prepare(
            self::SQL_UPD_PREFIX
            . '`available_balance_gross` = `available_balance_gross` - :amt '
            . 'WHERE `user_id` = :uid AND `available_balance_gross` >= :amt2'
        );
        $upd->execute([':amt' => $debit, ':uid' => $userId, ':amt2' => $debit]);
        if ($upd->rowCount() !== 1) {
            return false;
        }
        $ins = $this->pdo->prepare(
            'INSERT INTO `s_mod_ewallet_ledger_records` '
            . '(`user_id`, `order_id`, `entry_type`, `status`, `amount_gross`) '
            . "VALUES (:uid, :oid, 'redemption', 'redeemed', :amt)"
        );
        $ins->execute([':uid' => $userId, ':oid' => $orderId, ':amt' => -$debit]);

        return true;
    }

    public function hasCartCouponColumn(): bool
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_cart_records');

        return isset($cols['coupon_code']);
    }

    public function updateCartCouponCode(int $cartId, ?string $couponCode): void
    {
        if (!$this->hasCartCouponColumn() || $cartId <= 0) {
            return;
        }
        $upd = $this->pdo->prepare('UPDATE `s_mod_cart_records` SET `coupon_code` = :c WHERE `id` = :id');
        $upd->execute([':c' => $couponCode, ':id' => $cartId]);
    }

    public function fetchCartCouponCode(int $cartId): string
    {
        if (!$this->hasCartCouponColumn() || $cartId <= 0) {
            return '';
        }
        $stmt = $this->pdo->prepare('SELECT `coupon_code` FROM `s_mod_cart_records` WHERE `id` = :id LIMIT 1');
        $stmt->execute([':id' => $cartId]);

        return trim((string) ($stmt->fetchColumn() ?: ''));
    }

    public function hasSavedItemsTable(): bool
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_saved_cart_items_records') !== [];
    }

    public function insertSavedCartItem(string $sessionToken, ?int $userId, CartItem $item): void
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_saved_cart_items_records');
        $hasSnap = isset($cols['attributes_snapshot']);
        $snapCol = $hasSnap ? ', `attributes_snapshot`' : '';
        $snapVal = $hasSnap ? ', :snap' : '';
        $params = [
            ':tok' => $sessionToken, ':uid' => $userId, ':type' => $item->itemType,
            ':pid' => $item->productId, ':vid' => $item->variantId, ':sid' => $item->serviceId,
            ':name' => $item->itemName, ':sku' => $item->sku,
            ':gross' => $item->unitPriceGross, ':qty' => $item->quantity,
        ];
        if ($hasSnap) {
            $params[':snap'] = $item->attributesSnapshot !== [] ? json_encode($item->attributesSnapshot) : null;
        }
        $ins = $this->pdo->prepare(
            'INSERT INTO `s_mod_saved_cart_items_records` '
            . '(`session_token`, `user_id`, `item_type`, `product_id`, `variant_id`, `service_id`, '
            . "`item_name`, `sku`, `unit_price_gross`, `quantity`{$snapCol}) "
            . "VALUES (:tok, :uid, :type, :pid, :vid, :sid, :name, :sku, :gross, :qty{$snapVal})"
        );
        $ins->execute($params);
    }

    /** @return ?array<string, mixed> */
    public function fetchSavedCartItemRow(int $savedId): ?array
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_saved_cart_items_records');
        if ($cols === [] || $savedId <= 0) {
            return null;
        }
        $snapSel = isset($cols['attributes_snapshot']) ? ', `attributes_snapshot`' : '';
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `session_token`, `user_id`, `item_type`, `product_id`, `variant_id`, '
            . "`service_id`, `quantity`{$snapSel} FROM `s_mod_saved_cart_items_records` "
            . 'WHERE `id` = :id AND `special_access` = 1 LIMIT 1'
        );
        $stmt->execute([':id' => $savedId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function deleteSavedCartItem(int $savedId): void
    {
        $del = $this->pdo->prepare('DELETE FROM `s_mod_saved_cart_items_records` WHERE `id` = :id');
        $del->execute([':id' => $savedId]);
    }

    /** @return list<array<string, mixed>> */
    public function fetchSavedItemsForActor(string $sessionToken, ?int $userId): array
    {
        if (!$this->hasSavedItemsTable() || (($userId === null || $userId <= 0) && $sessionToken === '')) {
            return [];
        }
        $select = 'SELECT `id`, `item_type`, `item_name`, `sku`, `unit_price_gross`, `quantity` '
            . 'FROM `s_mod_saved_cart_items_records` ';
        if ($userId !== null && $userId > 0) {
            if ($sessionToken !== '') {
                $stmt = $this->pdo->prepare(
                    $select . 'WHERE (`user_id` = :uid OR (`user_id` IS NULL AND `session_token` = :tok)) '
                    . 'AND `special_access` = 1 ORDER BY `id` DESC'
                );
                $stmt->execute([':uid' => $userId, ':tok' => $sessionToken]);
            } else {
                $stmt = $this->pdo->prepare(
                    $select . 'WHERE `user_id` = :uid AND `special_access` = 1 ORDER BY `id` DESC'
                );
                $stmt->execute([':uid' => $userId]);
            }
        } else {
            $stmt = $this->pdo->prepare(
                $select . 'WHERE `user_id` IS NULL AND `session_token` = :tok '
                . 'AND `special_access` = 1 ORDER BY `id` DESC'
            );
            $stmt->execute([':tok' => $sessionToken]);
        }

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array{0: int, 1: ?int} */
    public function findProductOrVariantBySku(string $sku): array
    {
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_product_variants_records') !== []) {
            $vStmt = $this->pdo->prepare(
                'SELECT `product_id`, `id` FROM `s_mod_product_variants_records` '
                . 'WHERE UPPER(`variant_sku`) = :sku AND `is_active` = 1 LIMIT 1'
            );
            $vStmt->execute([':sku' => $sku]);
            $vRow = $vStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($vRow)) {
                return [(int) $vRow['product_id'], (int) $vRow['id']];
            }
        }
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_products_records') !== []) {
            $pStmt = $this->pdo->prepare(
                'SELECT `id` FROM `s_mod_products_records` '
                . 'WHERE UPPER(`sku`) = :sku AND `is_for_sale` = 1 AND `special_access` = 1 LIMIT 1'
            );
            $pStmt->execute([':sku' => $sku]);
            $pid = (int) ($pStmt->fetchColumn() ?: 0);
            if ($pid > 0) {
                return [$pid, null];
            }
        }

        return [0, null];
    }

    public function restoreCancelledOrderStockAndCredit(int $orderId): void
    {
        if ($orderId <= 0) {
            return;
        }
        $this->restoreCancelledOrderItemsStock($orderId);
        $this->restoreCancelledOrderB2bCredit($orderId);
    }

    private function restoreCancelledOrderItemsStock(int $orderId): void
    {
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_order_items_records') === []) {
            return;
        }
        $pCols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_products_records');
        $vCols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_product_variants_records');
        $stmt = $this->pdo->prepare(
            'SELECT `product_id`, `variant_id`, `quantity` FROM `s_mod_order_items_records` WHERE `order_id` = :oid'
        );
        $stmt->execute([':oid' => $orderId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $it) {
            $qty = max(1, (int) ($it['quantity'] ?? 1));
            $pid = (int) ($it['product_id'] ?? 0);
            $vid = (int) ($it['variant_id'] ?? 0);
            if ($vid > 0 && isset($vCols['stock_quantity'])) {
                $this->pdo->prepare(
                    'UPDATE `s_mod_product_variants_records` SET `stock_quantity` = '
                    . 'CASE WHEN `stock_quantity` IS NULL THEN NULL ELSE `stock_quantity` + :q END WHERE `id` = :id'
                )->execute([':q' => $qty, ':id' => $vid]);
            } elseif ($pid > 0 && isset($pCols['stock_quantity'])) {
                $this->pdo->prepare(
                    'UPDATE `s_mod_products_records` SET `stock_quantity` = '
                    . 'CASE WHEN `stock_quantity` IS NULL THEN NULL ELSE `stock_quantity` + :q END WHERE `id` = :id'
                )->execute([':q' => $qty, ':id' => $pid]);
            }
        }
    }

    private function restoreCancelledOrderB2bCredit(int $orderId): void
    {
        $oCols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_orders_records');
        $cCols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_companies_records');
        $wCols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_ewallet_accounts_records');
        $sel = ['`total_gross`'];
        foreach (['company_id', 'payment_method', 'user_id', 'ewallet_used_gross'] as $opt) {
            if (isset($oCols[$opt])) {
                $sel[] = "`{$opt}`";
            }
        }
        $oStmt = $this->pdo->prepare(
            'SELECT ' . implode(', ', $sel) . ' FROM `s_mod_orders_records` WHERE `id` = :oid'
        );
        $oStmt->execute([':oid' => $orderId]);
        $ord = $oStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($ord)) {
            return;
        }
        $ewalletUsed = round(max(0.0, (float) ($ord['ewallet_used_gross'] ?? 0.0)), 2);
        if ($ewalletUsed > 0.0 && !empty($ord['user_id']) && isset($wCols['available_balance_gross'])) {
            $this->pdo->prepare(
                'UPDATE `s_mod_ewallet_accounts_records` '
                . 'SET `available_balance_gross` = `available_balance_gross` + :ew WHERE `user_id` = :uid'
            )->execute([':ew' => $ewalletUsed, ':uid' => (int) $ord['user_id']]);
        }
        $payMethod = (string) ($ord['payment_method'] ?? '');
        if (
            isset($cCols['credit_used_gross'])
            && !empty($ord['company_id'])
            && in_array($payMethod, ['deferred_invoice', 'b2b_deferred', 'trade_credit'], true)
        ) {
            $gross = max(0.0, (float) ($ord['total_gross'] ?? 0.0) - $ewalletUsed);
            $this->pdo->prepare(
                'UPDATE `s_mod_companies_records` SET `credit_used_gross` = '
                . 'CASE WHEN `credit_used_gross` > :g THEN `credit_used_gross` - :g2 ELSE 0.00 END WHERE `id` = :id'
            )->execute([':g' => $gross, ':g2' => $gross, ':id' => (int) $ord['company_id']]);
        }
    }
}
