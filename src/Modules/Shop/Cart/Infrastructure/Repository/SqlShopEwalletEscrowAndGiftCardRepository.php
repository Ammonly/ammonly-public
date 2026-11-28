<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Cart\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;
use PDOException;
use PDOStatement;

/**
 * Atomic eWallet loyalty escrow settlement, order-cancellation voiding, and transactional Gift Card consumption.
 */
final readonly class SqlShopEwalletEscrowAndGiftCardRepository
{
    private const string SQL_UPD_ACCOUNTS = 'UPDATE `s_mod_ewallet_accounts_records` SET ';
    private const string SQL_WHERE_ESCROW_ID = "WHERE `id` = :id AND `status` = 'escrow'";

    public function __construct(
        private PDO $pdo
    ) {
    }

    public function releaseDueEscrowRows(int $userId, string $nowStr, callable $ensureWalletRow): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `order_id`, `amount_gross`, `points_delta` FROM `s_mod_ewallet_ledger_records` '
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
            $hasOrders = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_orders_records') !== [];
            $markRel = $this->pdo->prepare(
                "UPDATE `s_mod_ewallet_ledger_records` SET `status` = 'released' " . self::SQL_WHERE_ESCROW_ID
            );
            $markVoid = $this->pdo->prepare(
                "UPDATE `s_mod_ewallet_ledger_records` SET `status` = 'voided' " . self::SQL_WHERE_ESCROW_ID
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
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `user_id`, `amount_gross` FROM `s_mod_ewallet_ledger_records` '
            . "WHERE `order_id` = :oid AND `status` = 'escrow'"
        );
        $stmt->execute([':oid' => $orderId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return 0;
        }
        $markVoid = $this->pdo->prepare(
            "UPDATE `s_mod_ewallet_ledger_records` SET `status` = 'voided' " . self::SQL_WHERE_ESCROW_ID
        );
        $clampFn = $this->resolveClampFunction();
        $decAcct = $this->pdo->prepare(
            self::SQL_UPD_ACCOUNTS
            . "`escrow_balance_gross` = {$clampFn}(0, `escrow_balance_gross` - :esc) WHERE `user_id` = :uid"
        );
        $voided = 0;
        foreach ($rows as $row) {
            $markVoid->execute([':id' => (int) $row['id']]);
            if ($markVoid->rowCount() === 1) {
                $decAcct->execute([':esc' => round((float) $row['amount_gross'], 2), ':uid' => (int) $row['user_id']]);
                $voided++;
            }
        }

        return $voided;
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
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_orders_records');
        $payCol = isset($cols['payment_status']) ? ', `payment_status`' : ", 'paid' AS `payment_status`";
        $stCol = isset($cols['status']) ? '`status`' : "'paid' AS `status`";
        $stmt = $this->pdo->prepare("SELECT {$stCol}{$payCol} FROM `s_mod_orders_records` WHERE `id` = :id LIMIT 1");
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
            self::SQL_UPD_ACCOUNTS
            . "`escrow_balance_gross` = {$clampFn}(0, `escrow_balance_gross` - :esc), "
            . '`available_balance_gross` = `available_balance_gross` + :amt, '
            . '`loyalty_points` = `loyalty_points` + :pts WHERE `user_id` = :uid'
        );
        $upd->execute([':esc' => $escrowDelta, ':amt' => $availDelta, ':pts' => $pts, ':uid' => $userId]);
    }

    /** @return ?array<string, mixed> */
    private function lockAndZeroGiftCard(string $code, string $nowStr): ?array
    {
        $isSqlite = ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $lockSql = $isSqlite ? '' : ' FOR UPDATE';
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `remaining_amount_gross` FROM `s_mod_gift_cards_records` '
            . 'WHERE `code` = :code AND `special_access` = 1 '
            . "AND (`expires_at` IS NULL OR `expires_at` > :now) LIMIT 1{$lockSql}"
        );
        $stmt->execute([':code' => $code, ':now' => $nowStr]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || (float) $row['remaining_amount_gross'] <= 0.0) {
            return null;
        }
        $zero = $this->pdo->prepare(
            'UPDATE `s_mod_gift_cards_records` SET `remaining_amount_gross` = 0.00 '
            . 'WHERE `id` = :id AND `remaining_amount_gross` > 0'
        );
        $zero->execute([':id' => (int) $row['id']]);

        return $zero->rowCount() === 1 ? $row : null;
    }

    private function resolveClampFunction(): string
    {
        return ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite' ? 'MAX' : 'GREATEST';
    }
}
