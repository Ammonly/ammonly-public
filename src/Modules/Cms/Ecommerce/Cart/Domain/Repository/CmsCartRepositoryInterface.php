<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Cart\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Cart\Domain\Model\Cart;
use App\Modules\Cms\Ecommerce\Cart\Domain\Model\CartItem;

/**
 * Storage contract for customer shopping carts and line items.
 *
 * @package App\Modules\Cms\Ecommerce\Cart\Domain\Repository
 */
interface CmsCartRepositoryInterface
{
    /**
     * Resolves cart by guest session token.
     */
    public function findByToken(string $sessionToken): ?Cart;

    /**
     * Resolves cart by authenticated customer user ID.
     */
    public function findByUserId(int $userId): ?Cart;

    /**
     * Persists or updates cart aggregate summary header.
     */
    public function save(Cart $cart): void;

    /**
     * Inserts new line item into cart.
     */
    public function addItem(Cart $cart, CartItem $item): CartItem;

    /**
     * Updates existing cart line item quantity and total.
     */
    public function updateItem(CartItem $item): void;

    /**
     * Deletes line item from cart.
     */
    public function removeItem(int $cartId, int $itemId): void;

    /**
     * Clears all line items from cart.
     */
    public function clear(int $cartId): void;
}
