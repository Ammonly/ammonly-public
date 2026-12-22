<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Customer\Infrastructure\Repository\SqlShopCustomerEmailVerificationRepository;
use InvalidArgumentException;
use PDO;

/**
 * Enforces paid-order eligibility, pro-rata order-level discount allocation (`discount_gross`),
 * and cumulative order refund ceiling (`max(0.0, total_gross - shipping_cost_gross)`) across returns & withdrawals.
 */
final readonly class ShopOrderRefundCapCalculator
{
    /**
     * `$forUpdate` locks the order row for the surrounding transaction: return and withdrawal requests of one
     * order are serialized, so their quantity and refund-cap checks cannot race each other.
     *
     * @return array<string, mixed>|null
     */
    public static function findCustomerOrder(PDO $pdo, int $orderId, int $customerId, bool $forUpdate = false): ?array
    {
        $hasIdentitySchema = SqlTableSchemaHelper::getTableColumns($pdo, AppTier::shop()->moduleTable('users')) !== []
            || SqlTableSchemaHelper::getTableColumns(
                $pdo,
                SqlShopCustomerEmailVerificationRepository::tableName()
            ) !== [];
        if ($hasIdentitySchema && !SqlShopCustomerEmailVerificationRepository::isCustomerEmailVerified(
            $pdo,
            $customerId
        )) {
            return null;
        }
        $shopPrefix = AppTier::shop()->prefix();
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, AppTier::shop()->moduleTable('orders'));
        $ownerCol = isset($cols['user_id']) ? 'user_id' : 'customer_id';
        $optCols = [
            'status', 'payment_status', 'discount_gross', 'total_gross',
            'shipping_cost_gross', 'delivered_at', 'updated_at',
            'billing_country', 'shipping_country',
        ];
        $extra = array_values(array_filter($optCols, static fn(string $c): bool => isset($cols[$c])));
        $select = '`id`, `order_number`, `created_at`'
            . ($extra !== [] ? ', `' . implode('`, `', $extra) . '`' : '');
        $lock = $forUpdate && (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' FOR UPDATE' : '';
        $stmt = $pdo->prepare(
            "SELECT {$select} FROM `{$shopPrefix}mod_orders_records` WHERE `id` = :oid AND `{$ownerCol}` = :cid "
                . "LIMIT 1{$lock}"
        );
        $stmt->execute([':oid' => $orderId, ':cid' => $customerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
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

    public static function fetchOrderItemsSubtotalGross(PDO $pdo, int $orderId): float
    {
        $shopPrefix = AppTier::shop()->prefix();
        $shopOrderItemsTable = AppTier::shop()->moduleTable('order_items');
        if ($orderId <= 0 || SqlTableSchemaHelper::getTableColumns($pdo, $shopOrderItemsTable) === []) {
            return 0.0;
        }
        $stmt = $pdo->prepare(
            'SELECT COALESCE(SUM(`unit_price_gross` * `quantity`), 0) '
            . "FROM `{$shopPrefix}mod_order_items_records` WHERE `order_id` = :oid"
        );
        $stmt->execute([':oid' => $orderId]);

        return round((float) $stmt->fetchColumn(), 2);
    }

    public static function fetchActiveRefundedGross(PDO $pdo, int $orderId): float
    {
        $shopPrefix = AppTier::shop()->prefix();
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, AppTier::shop()->moduleTable('returns'));
        if ($orderId <= 0 || $cols === []) {
            return 0.0;
        }
        $amountCol = isset($cols['total_refund_gross']) ? 'total_refund_gross' : 'refund_amount';
        $stmt = $pdo->prepare(
            "SELECT COALESCE(SUM(`{$amountCol}`), 0) FROM `{$shopPrefix}mod_returns_records` "
            . "WHERE `order_id` = :oid AND `status` NOT IN ('rejected', 'cancelled')"
        );
        $stmt->execute([':oid' => $orderId]);

        return round((float) $stmt->fetchColumn(), 2);
    }

    /** @param array<string, mixed> $orderRow */
    public static function computeProratedLineRefund(
        float $rawLineGross,
        float $itemsSubtotalGross,
        array $orderRow
    ): float {
        $discountGross = max(0.0, (float) ($orderRow['discount_gross'] ?? 0.0));
        if ($discountGross <= 0.0 || $itemsSubtotalGross <= 0.0 || $rawLineGross <= 0.0) {
            return max(0.0, round($rawLineGross, 2));
        }
        $discountShare = min($rawLineGross, round($discountGross * ($rawLineGross / $itemsSubtotalGross), 2));

        return max(0.0, round($rawLineGross - $discountShare, 2));
    }

    /** @param array<string, mixed> $orderRow */
    public static function resolveRemainingOrderRefundCap(PDO $pdo, int $orderId, array $orderRow): ?float
    {
        if (!array_key_exists('total_gross', $orderRow) || $orderRow['total_gross'] === null) {
            return null;
        }
        $shippingGross = max(0.0, (float) ($orderRow['shipping_cost_gross'] ?? 0.0));
        $maxOrderRefund = max(0.0, round((float) $orderRow['total_gross'] - $shippingGross, 2));
        $alreadyRefunded = self::fetchActiveRefundedGross($pdo, $orderId);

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
}
