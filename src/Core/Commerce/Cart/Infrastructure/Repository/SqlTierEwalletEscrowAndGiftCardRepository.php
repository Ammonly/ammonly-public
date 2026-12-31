<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Cart\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\ActiveTierContext;
use PDO;
use PDOException;
use PDOStatement;

/**
 * Atomic eWallet loyalty escrow settlement, order-cancellation voiding, and transactional Gift Card consumption.
 */
final readonly class SqlTierEwalletEscrowAndGiftCardRepository
{
    private const string SQL_WHERE_ESCROW_ID = "WHERE `id` = :id AND `status` = 'escrow'";
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? ActiveTierContext::prefix();
    }

    public function releaseDueEscrowRows(int $userId, string $nowStr, callable $ensureWalletRow): int
    {
        $ordersTable = $this->ordersTable();
        $ledgerTable = $this->ledgerTable();
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `order_id`, `amount_gross`, `points_delta` FROM `{$ledgerTable}` "
            . "WHERE `user_id` = :uid AND `status` = 'escrow' AND `unlocks_at` <= :now"
        );
        $stmt->execute([':uid' => $userId, ':now' => $nowStr]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return 0;
        }

        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $hasOrders = SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable) !== [];
            $markRel = $this->pdo->prepare(
                "UPDATE `{$ledgerTable}` SET `status` = 'released' " . self::SQL_WHERE_ESCROW_ID
            );
            $markVoid = $this->pdo->prepare(
                "UPDATE `{$ledgerTable}` SET `status` = 'voided' " . self::SQL_WHERE_ESCROW_ID
            );
            [$sumAmt, $sumPts, $voidedAmt, $releasedCnt] = [0.0, 0, 0.0, 0];
            foreach ($rows as $row) {
                [$dAmt, $dPts, $dVoid, $dCnt] = $this->processDueEscrowRow($row, $hasOrders, $markRel, $markVoid);
                $sumAmt += $dAmt;
                $sumPts += $dPts;
                $voidedAmt += $dVoid;
                $releasedCnt += $dCnt;
            }

            $totalEscrowDelta = round($sumAmt + $voidedAmt, 2);
            if ($totalEscrowDelta > 0.0 || $sumPts > 0) {
                $ensureWalletRow($userId);
                $this->applyWalletEscrowAdjustment($userId, $totalEscrowDelta, round($sumAmt, 2), $sumPts);
            }
            if ($ownTx) {
                $this->pdo->commit();
            }

            return $releasedCnt;
        } catch (PDOException $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function voidOrderEscrowRows(int $orderId, bool $hasWalletSchema): int
    {
        if ($orderId <= 0 || !$hasWalletSchema) {
            return 0;
        }
        $ledgerTable = $this->ledgerTable();
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `user_id`, `amount_gross` FROM `{$ledgerTable}` "
            . "WHERE `order_id` = :oid AND `status` = 'escrow'"
        );
        $stmt->execute([':oid' => $orderId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return 0;
        }
        $ids = array_values(array_map(static fn(array $r): int => (int) $r['id'], $rows));
        $inSql = implode(', ', array_fill(0, count($ids), '?'));
        $markVoid = $this->pdo->prepare(
            "UPDATE `{$ledgerTable}` SET `status` = 'voided' WHERE `id` IN ({$inSql}) AND `status` = 'escrow'"
        );
        $markVoid->execute($ids);
        $voided = $markVoid->rowCount();
        if ($voided > 0) {
            $byUser = [];
            foreach ($rows as $row) {
                $uid = (int) $row['user_id'];
                $byUser[$uid] = round(($byUser[$uid] ?? 0.0) + (float) $row['amount_gross'], 2);
            }
            $this->decrementAccountsEscrowBatch($byUser);
        }

        return $voided;
    }

    /** @param array<int, float> $byUser */
    private function decrementAccountsEscrowBatch(array $byUser): void
    {
        if ($byUser === []) {
            return;
        }
        $clampFn = $this->resolveClampFunction();
        $cases = [];
        $ids = [];
        $params = [];
        $idx = 0;
        foreach ($byUser as $uid => $amt) {
            $uKey = ':u' . $idx;
            $aKey = ':a' . $idx;
            $idKey = ':id' . $idx++;
            $cases[] = "WHEN {$uKey} THEN {$clampFn}(0, `escrow_balance_gross` - {$aKey})";
            $ids[] = $idKey;
            $params[$uKey] = $uid;
            $params[$aKey] = $amt;
            $params[$idKey] = $uid;
        }
        $this->pdo->prepare(
            $this->updateAccountsSql()
            . '`escrow_balance_gross` = CASE `user_id` ' . implode(' ', $cases) . ' ELSE `escrow_balance_gross` END '
            . 'WHERE `user_id` IN (' . implode(', ', $ids) . ')'
        )->execute($params);
    }

    /** @return ?array<string, mixed> */
    public function consumeGiftCardRow(string $code, string $nowStr): ?array
    {
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $consumed = $this->lockAndZeroGiftCard($code, $nowStr);
            if ($ownTx) {
                $consumed !== null ? $this->pdo->commit() : $this->pdo->rollBack();
            }

            return $consumed;
        } catch (PDOException $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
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
        $itemsTable = $this->tablePrefix . 'mod_order_items_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $itemsTable) === []) {
            return;
        }
        $productsTable = $this->tablePrefix . 'mod_products_records';
        $variantsTable = $this->tablePrefix . 'mod_product_variants_records';
        $pCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $productsTable);
        $vCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $variantsTable);
        $stmt = $this->pdo->prepare(
            "SELECT `product_id`, `variant_id`, `quantity` FROM `{$itemsTable}` WHERE `order_id` = :oid"
        );
        $stmt->execute([':oid' => $orderId]);
        $variantQty = [];
        $productQty = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $it) {
            $qty = max(1, (int) ($it['quantity'] ?? 1));
            $pid = (int) ($it['product_id'] ?? 0);
            $vid = (int) ($it['variant_id'] ?? 0);
            if ($vid > 0 && isset($vCols['stock_quantity'])) {
                $variantQty[$vid] = ($variantQty[$vid] ?? 0) + $qty;
            } elseif ($pid > 0 && isset($pCols['stock_quantity'])) {
                $productQty[$pid] = ($productQty[$pid] ?? 0) + $qty;
            }
        }
        $this->incrementStockQuantitiesBatch($variantsTable, $variantQty);
        $this->incrementStockQuantitiesBatch($productsTable, $productQty);
    }

    /** @param array<int, int> $qtyById */
    private function incrementStockQuantitiesBatch(string $table, array $qtyById): void
    {
        if ($qtyById === []) {
            return;
        }
        $cases = [];
        $inKeys = [];
        $params = [];
        $idx = 0;
        foreach ($qtyById as $id => $qty) {
            $wKey = ':w' . $idx;
            $qKey = ':q' . $idx;
            $iKey = ':i' . $idx++;
            $cases[] = "WHEN {$wKey} THEN `stock_quantity` + {$qKey}";
            $inKeys[] = $iKey;
            $params[$wKey] = $id;
            $params[$qKey] = $qty;
            $params[$iKey] = $id;
        }
        $this->pdo->prepare(
            "UPDATE `{$table}` SET `stock_quantity` = CASE WHEN `stock_quantity` IS NULL THEN NULL "
            . 'ELSE (CASE `id` ' . implode(' ', $cases) . ' ELSE `stock_quantity` END) END '
            . 'WHERE `id` IN (' . implode(', ', $inKeys) . ')'
        )->execute($params);
    }

    private function restoreCancelledOrderB2bCredit(int $orderId): void
    {
        $ordersTable = $this->ordersTable();
        $companiesTable = $this->tablePrefix . 'mod_companies_records';
        $oCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable);
        $cCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $companiesTable);
        $wCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->accountsTable());
        $sel = ['`total_gross`'];
        foreach (['company_id', 'payment_method', 'user_id', 'ewallet_used_gross'] as $opt) {
            if (isset($oCols[$opt])) {
                $sel[] = "`{$opt}`";
            }
        }
        $oStmt = $this->pdo->prepare('SELECT ' . implode(', ', $sel) . " FROM `{$ordersTable}` WHERE `id` = :oid");
        $oStmt->execute([':oid' => $orderId]);
        $ord = $oStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($ord)) {
            return;
        }
        $ewalletUsed = round(max(0.0, (float) ($ord['ewallet_used_gross'] ?? 0.0)), 2);
        if ($ewalletUsed > 0.0 && !empty($ord['user_id']) && isset($wCols['available_balance_gross'])) {
            $this->pdo->prepare(
                $this->updateAccountsSql()
                . '`available_balance_gross` = `available_balance_gross` + :ew WHERE `user_id` = :uid'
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
                "UPDATE `{$companiesTable}` SET `credit_used_gross` = "
                . 'CASE WHEN `credit_used_gross` > :g THEN `credit_used_gross` - :g2 ELSE 0.00 END WHERE `id` = :id'
            )->execute([':g' => $gross, ':g2' => $gross, ':id' => (int) $ord['company_id']]);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: float, 1: int, 2: float, 3: int}
     */
    private function processDueEscrowRow(
        array $row,
        bool $hasOrders,
        PDOStatement $markRel,
        PDOStatement $markVoid
    ): array {
        $eligibility = ($hasOrders && !empty($row['order_id']))
            ? $this->evaluateEscrowOrderEligibility((int) $row['order_id'])
            : 'release';
        if ($eligibility === 'void') {
            $markVoid->execute([':id' => (int) $row['id']]);
            $voided = $markVoid->rowCount() === 1 ? (float) $row['amount_gross'] : 0.0;

            return [0.0, 0, $voided, 0];
        }
        if ($eligibility !== 'release') {
            return [0.0, 0, 0.0, 0];
        }
        $markRel->execute([':id' => (int) $row['id']]);

        return $markRel->rowCount() === 1
            ? [(float) $row['amount_gross'], (int) $row['points_delta'], 0.0, 1]
            : [0.0, 0, 0.0, 0];
    }

    private function evaluateEscrowOrderEligibility(int $orderId): string
    {
        $ordersTable = $this->ordersTable();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable);
        $payCol = isset($cols['payment_status']) ? ', `payment_status`' : ", 'paid' AS `payment_status`";
        $stCol = isset($cols['status']) ? '`status`' : "'paid' AS `status`";
        $stmt = $this->pdo->prepare("SELECT {$stCol}{$payCol} FROM `{$ordersTable}` WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $orderId]);
        $ord = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($ord)) {
            return 'void';
        }
        $status = strtolower(trim((string) ($ord['status'] ?? '')));
        $payStatus = strtolower(trim((string) ($ord['payment_status'] ?? '')));
        if (in_array($status, ['cancelled', 'returned'], true) || $payStatus === 'refunded') {
            return 'void';
        }

        return $payStatus === 'paid' ? 'release' : 'hold';
    }

    private function applyWalletEscrowAdjustment(int $userId, float $escrowDelta, float $availDelta, int $pts): void
    {
        $clampFn = $this->resolveClampFunction();
        $upd = $this->pdo->prepare(
            $this->updateAccountsSql()
            . "`escrow_balance_gross` = {$clampFn}(0, `escrow_balance_gross` - :esc), "
            . '`available_balance_gross` = `available_balance_gross` + :amt, '
            . '`loyalty_points` = `loyalty_points` + :pts WHERE `user_id` = :uid'
        );
        $upd->execute([':esc' => $escrowDelta, ':amt' => $availDelta, ':pts' => $pts, ':uid' => $userId]);
    }

    /** @return ?array<string, mixed> */
    private function lockAndZeroGiftCard(string $code, string $nowStr): ?array
    {
        $giftCardsTable = $this->tablePrefix . 'mod_gift_cards_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $giftCardsTable);
        $currencyCol = isset($cols['currency']) ? ', `currency`' : '';
        $isSqlite = ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $lockSql = $isSqlite ? '' : ' FOR UPDATE';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `remaining_amount_gross`{$currencyCol} FROM `{$giftCardsTable}` "
            . 'WHERE `code` = :code AND `special_access` = 1 '
            . "AND (`expires_at` IS NULL OR `expires_at` > :now) LIMIT 1{$lockSql}"
        );
        $stmt->execute([':code' => $code, ':now' => $nowStr]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || (float) $row['remaining_amount_gross'] <= 0.0) {
            return null;
        }
        $zero = $this->pdo->prepare(
            "UPDATE `{$giftCardsTable}` SET `remaining_amount_gross` = 0.00 "
            . 'WHERE `id` = :id AND `remaining_amount_gross` > 0'
        );
        $zero->execute([':id' => (int) $row['id']]);

        return $zero->rowCount() === 1 ? $row : null;
    }

    private function resolveClampFunction(): string
    {
        return ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite' ? 'MAX' : 'GREATEST';
    }

    private function accountsTable(): string
    {
        return $this->tablePrefix . 'mod_ewallet_accounts_records';
    }

    private function updateAccountsSql(): string
    {
        return 'UPDATE `' . $this->accountsTable() . '` SET ';
    }

    private function ledgerTable(): string
    {
        return $this->tablePrefix . 'mod_ewallet_ledger_records';
    }

    private function ordersTable(): string
    {
        return $this->tablePrefix . 'mod_orders_records';
    }
}
