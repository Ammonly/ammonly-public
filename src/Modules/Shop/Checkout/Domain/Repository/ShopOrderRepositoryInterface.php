<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Cart\Domain\Model\CartItem;
use App\Modules\Shop\Checkout\Domain\Model\Order;
use App\Modules\Shop\Checkout\Domain\Model\OrderItem;

/**
 * Contract for storefront customer order persistence.
 *
 * @package App\Modules\Shop\Checkout\Domain\Repository
 */
interface ShopOrderRepositoryInterface
{
    /**
     * @param array<string, mixed> $orderData
     */
    public function insertOrder(array $orderData): int;

    /**
     * @param int            $orderId
     * @param list<CartItem> $cartItems
     * @param bool           $zeroRated
     * @return list<OrderItem>
     */
    public function insertOrderItems(int $orderId, array $cartItems, bool $zeroRated): array;

    public function updateCrmOrderId(int $orderId, int $crmOrderId): void;

    public function findByNumber(string $orderNumber): ?Order;
}
