<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Cart\Domain\Model\CartItem;
use App\Modules\Cms\Ecommerce\Checkout\Domain\Model\Order;
use App\Modules\Cms\Ecommerce\Checkout\Domain\Model\OrderItem;

/**
 * Contract for storefront customer order persistence.
 *
 * @package App\Modules\Cms\Ecommerce\Checkout\Domain\Repository
 */
interface CmsOrderRepositoryInterface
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

    public function findByNumber(string $orderNumber): ?Order;
}
