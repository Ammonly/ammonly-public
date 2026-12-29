<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Customer\Domain\Repository\CmsOrderRefundLedgerRepositoryInterface;
use App\Modules\Cms\Ecommerce\Customer\Infrastructure\Repository\SqlCmsOrderRefundLedgerRepository;
use InvalidArgumentException;
use PDO;

/**
 * Enforces paid-order eligibility, pro-rata order-level discount allocation (`discount_gross`),
 * and cumulative order refund ceiling (`max(0.0, total_gross - shipping_cost_gross)`) across returns & withdrawals.
 */
final readonly class CmsOrderRefundCapCalculator
{
    /**
     * `$forUpdate` locks the order row for the surrounding transaction: return and withdrawal requests of one
     * order are serialized, so their quantity and refund-cap checks cannot race each other.
     *
     * @return array<string, mixed>|null
     */
    public static function findCustomerOrder(
        CmsOrderRefundLedgerRepositoryInterface|PDO $source,
        int $orderId,
        int $customerId,
        bool $forUpdate = false,
    ): ?array {
        if ($orderId <= 0 || $customerId <= 0) {
            return null;
        }

        return self::resolveLedger($source)->findVerifiedCustomerOrder($orderId, $customerId, $forUpdate);
    }

    /** @param array<string, mixed> $orderRow */
    public static function resolveWithdrawalStartDate(array $orderRow): string
    {
        if (!empty($orderRow['delivered_at'])) {
            return (string) $orderRow['delivered_at'];
        }
        $status = strtolower(trim((string) ($orderRow['status'] ?? '')));
        if (in_array($status, ['delivered', 'completed'], true) && !empty($orderRow['updated_at'])) {
            return (string) $orderRow['updated_at'];
        }

        return (string) $orderRow['created_at'];
    }

    /** @param array<string, mixed> $orderRow */
    public static function assertOrderReturnable(array $orderRow): void
    {
        $status = strtolower(trim((string) ($orderRow['status'] ?? '')));
        if ($status === 'cancelled') {
            throw new InvalidArgumentException('Cannot submit a return for a cancelled order.');
        }
        if (array_key_exists('payment_status', $orderRow)) {
            $payStatus = strtolower(trim((string) ($orderRow['payment_status'] ?? '')));
            if ($payStatus !== 'paid') {
                throw new InvalidArgumentException('Returns can only be submitted for paid orders.');
            }
        }
    }

    public static function fetchOrderItemsSubtotalGross(
        CmsOrderRefundLedgerRepositoryInterface|PDO $source,
        int $orderId,
    ): float {
        if ($orderId <= 0) {
            return 0.0;
        }

        return max(0.0, round(self::resolveLedger($source)->sumOrderItemsSubtotalGross($orderId), 2));
    }

    public static function fetchActiveRefundedGross(
        CmsOrderRefundLedgerRepositoryInterface|PDO $source,
        int $orderId,
    ): float {
        if ($orderId <= 0) {
            return 0.0;
        }

        return max(0.0, round(self::resolveLedger($source)->sumActiveRefundedGross($orderId), 2));
    }

    /** @param array<string, mixed> $orderRow */
    public static function computeProratedLineRefund(
        float $rawLineGross,
        float $itemsSubtotalGross,
        array $orderRow,
    ): float {
        $discountGross = max(0.0, (float) ($orderRow['discount_gross'] ?? 0.0));
        if ($discountGross <= 0.0 || $itemsSubtotalGross <= 0.0 || $rawLineGross <= 0.0) {
            return max(0.0, round($rawLineGross, 2));
        }
        $discountShare = min($rawLineGross, round($discountGross * ($rawLineGross / $itemsSubtotalGross), 2));

        return max(0.0, round($rawLineGross - $discountShare, 2));
    }

    /** @param array<string, mixed> $orderRow */
    public static function resolveRemainingOrderRefundCap(
        CmsOrderRefundLedgerRepositoryInterface|PDO $source,
        int $orderId,
        array $orderRow,
    ): ?float {
        if (!array_key_exists('total_gross', $orderRow) || $orderRow['total_gross'] === null) {
            return null;
        }
        $shippingGross = max(0.0, (float) ($orderRow['shipping_cost_gross'] ?? 0.0));
        $maxOrderRefund = max(0.0, round((float) $orderRow['total_gross'] - $shippingGross, 2));
        $alreadyRefunded = self::fetchActiveRefundedGross($source, $orderId);

        return max(0.0, round($maxOrderRefund - $alreadyRefunded, 2));
    }

    public static function clampLineRefundToCap(float $proratedLineRefund, ?float &$remainingCap): float
    {
        $safeLine = max(0.0, round($proratedLineRefund, 2));
        if ($remainingCap === null) {
            return $safeLine;
        }
        $clamped = min($safeLine, max(0.0, $remainingCap));
        $remainingCap = max(0.0, round($remainingCap - $clamped, 2));

        return round($clamped, 2);
    }

    private static function resolveLedger(
        CmsOrderRefundLedgerRepositoryInterface|PDO $source,
    ): CmsOrderRefundLedgerRepositoryInterface {
        return $source instanceof CmsOrderRefundLedgerRepositoryInterface
            ? $source
            : new SqlCmsOrderRefundLedgerRepository($source);
    }
}
