<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use InvalidArgumentException;
use PDO;

/**
 * Ledger of gateway transactions already settled against an order (`<prefix>mod_order_payment_transactions_records`),
 * paired with order payment state queries and settlement mutations.
 *
 * The webhook signature covers `order|status|transaction|amount` only, so a re-delivered (or captured) "paid"
 * notification is indistinguishable from a new one by signature alone. An order can return to `pending` after a
 * Grace Window add-on, therefore idempotency must be transaction based: a transaction id settles an order once.
 */
final readonly class SqlCmsOrderPaymentLedgerRepository
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? CmsTierContext::prefix();
    }

    /**
     * Must be called with the order row locked (`FOR UPDATE`) so concurrent deliveries are serialized.
     *
     * @param array<string, mixed> $orderRow Order payment state (`id`, `payment_transaction_id`).
     */
    public function isAlreadySettled(array $orderRow, string $transactionId): bool
    {
        $tx = self::normalize($transactionId);
        if ($tx === '') {
            throw new InvalidArgumentException('Paid webhook notification requires a gateway transaction id.');
        }
        if (hash_equals(self::normalize((string) ($orderRow['payment_transaction_id'] ?? '')), $tx)) {
            return true;
        }
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM `' . $this->ledgerTable() . '` WHERE `order_id` = :oid AND `transaction_id` = :tx LIMIT 1'
        );
        $stmt->execute([':oid' => (int) $orderRow['id'], ':tx' => $tx]);

        return $stmt->fetchColumn() !== false;
    }

    public function recordSettlement(int $orderId, string $transactionId, float $amountGross): bool
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO `' . $this->ledgerTable() . '` '
            . '(`order_id`, `transaction_id`, `amount_gross`) VALUES (:oid, :tx, :amt)'
        );
        return $stmt->execute([
            ':oid' => $orderId, ':tx' => self::normalize($transactionId), ':amt' => round($amountGross, 2),
        ]);
    }

    /** @return ?array<string, mixed> */
    public function findOrderPaymentState(string $orderNumber, bool $forUpdate = false): ?array
    {
        $ordersTable = $this->ordersTable();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $ordersTable);
        $extra = (isset($cols['status']) ? ', `status`' : '')
            . (isset($cols['paid_amount_gross']) ? ', `paid_amount_gross`' : '')
            . (isset($cols['billing_address']) ? ', `billing_address`' : '')
            . (isset($cols['ewallet_used_gross']) ? ', `ewallet_used_gross`' : '')
            . (isset($cols['payment_transaction_id']) ? ', `payment_transaction_id`' : '');
        $access = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $lock = ($forUpdate && (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite')
            ? ' FOR UPDATE' : '';
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `payment_status`, `total_gross`{$extra} FROM `{$ordersTable}` "
            . "WHERE `order_number` = :no{$access} LIMIT 1{$lock}"
        );
        $stmt->execute([':no' => $orderNumber]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function markOrderPaid(int $orderId, string $transactionId, ?float $paidGross = null): bool
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->ordersTable());
        $sets = ["`payment_status` = 'paid'", "`status` = 'paid'"];
        $params = [':id' => $orderId];
        if (isset($cols['payment_transaction_id'])) {
            $sets[] = '`payment_transaction_id` = :tx';
            $params[':tx'] = self::normalize($transactionId);
        }
        if (isset($cols['paid_amount_gross'])) {
            $sets[] = '`paid_amount_gross` = COALESCE(:paid_amt, `total_gross`)';
            $params[':paid_amt'] = $paidGross;
        }
        $upd = $this->pdo->prepare(
            $this->updateOrdersSql() . implode(', ', $sets)
            . " WHERE `id` = :id AND COALESCE(`payment_status`, '') <> 'paid' "
            . "AND COALESCE(`status`, '') NOT IN ('cancelled', 'returned')"
        );
        $upd->execute($params);

        return $upd->rowCount() === 1;
    }

    public function markOrderPaymentFailed(int $orderId): void
    {
        $upd = $this->pdo->prepare($this->updateOrdersSql() . "`payment_status` = 'failed' WHERE `id` = :id");
        $upd->execute([':id' => $orderId]);
    }

    public function updateOrderEwalletSettlement(
        int $orderId,
        float $ewalletUsed,
        string $paymentStatus,
        string $orderStatus
    ): void {
        $this->pdo->prepare(
            $this->updateOrdersSql()
            . '`ewallet_used_gross` = :ew, `paid_amount_gross` = :paid, '
            . '`payment_status` = :pst, `status` = :ost WHERE `id` = :id'
        )->execute([
            ':ew' => $ewalletUsed, ':paid' => $ewalletUsed,
            ':pst' => $paymentStatus, ':ost' => $orderStatus, ':id' => $orderId,
        ]);
    }

    public function assignKsefReferenceNumberIfEmpty(int $orderId, string $refNo): void
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->ordersTable());
        if (!isset($cols['ksef_reference_number'])) {
            return;
        }
        $this->pdo->prepare(
            $this->updateOrdersSql() . '`ksef_reference_number` = :ref '
            . 'WHERE `id` = :id AND (`ksef_reference_number` IS NULL OR `ksef_reference_number` = \'\')'
        )->execute([':ref' => $refNo, ':id' => $orderId]);
    }

    private function ledgerTable(): string
    {
        return $this->tablePrefix . 'mod_order_payment_transactions_records';
    }

    private function ordersTable(): string
    {
        return $this->tablePrefix . 'mod_orders_records';
    }

    private function updateOrdersSql(): string
    {
        return 'UPDATE `' . $this->ordersTable() . '` SET ';
    }

    private static function normalize(string $transactionId): string
    {
        return substr(trim($transactionId), 0, 128);
    }
}
