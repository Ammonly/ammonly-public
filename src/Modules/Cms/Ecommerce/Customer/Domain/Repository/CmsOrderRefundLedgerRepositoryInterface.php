<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Customer\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain repository contract for verified customer order lookup (with optional row locking)
 * and cumulative order items / active return refund totals.
 */
interface CmsOrderRefundLedgerRepositoryInterface
{
    /**
     * Finds an order owned by a verified customer, optionally acquiring a `FOR UPDATE` transaction lock.
     *
     * @return array<string, mixed>|null
     */
    public function findVerifiedCustomerOrder(int $orderId, int $customerId, bool $forUpdate = false): ?array;

    /**
     * Sums gross line-item subtotals (`unit_price_gross * quantity`) for the specified order.
     */
    public function sumOrderItemsSubtotalGross(int $orderId): float;

    /**
     * Sums active (non-rejected, non-cancelled) return refund amounts already allocated against the order.
     */
    public function sumActiveRefundedGross(int $orderId): float;
}
