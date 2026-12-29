<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Wishlist\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Wishlist\Domain\Model\CmsWishlistItem;

/**
 * Persistence contract for customer-scoped Tier 4 storefront wishlists (`s_mod_shop_wishlist_records`).
 *
 * Every query MUST enforce strict `customer_id` ownership and `special_access = 1` isolation.
 *
 * @package App\Modules\Cms\Ecommerce\Wishlist\Domain\Repository
 */
interface CmsWishlistRepositoryInterface
{
    /**
     * Lists active wishlist entries with hydrated purchasable products for a single customer.
     *
     * @return list<CmsWishlistItem>
     */
    public function findActiveItemsForCustomer(int $customerId, int $limit = 100, int $offset = 0): array;

    /**
     * Returns distinct active product IDs saved by the customer (only purchasable products).
     *
     * @return list<int>
     */
    public function findActiveProductIdsForCustomer(int $customerId): array;

    /**
     * Counts active saved wishlist entries backed by purchasable products for a customer.
     */
    public function countActiveForCustomer(int $customerId): int;

    /**
     * Checks whether a specific product/variant pair is currently active in the customer's wishlist.
     */
    public function hasActiveItem(int $customerId, int $productId, int $variantId = 0): bool;

    /**
     * Inserts or reactivates a customer wishlist item (`special_access = 1`).
     */
    public function upsertActiveItem(int $customerId, int $productId, int $variantId = 0): bool;

    /**
     * Soft-deletes (`special_access = 3`) wishlist item(s) strictly owned by the given customer.
     *
     * @param int|null $variantId When null, removes all variants of the product for the customer.
     * @return int Number of rows transitioned to deleted.
     */
    public function softRemoveItem(int $customerId, int $productId, ?int $variantId = null): int;

    /**
     * Verifies that the product exists, is marked `is_for_sale = 1`, and has `special_access = 1`
     * (and that any requested non-zero variant belongs to the product and is active).
     */
    public function isProductEligibleForWishlist(int $productId, int $variantId = 0): bool;

    /**
     * Batch-filters candidate product IDs down to those that exist with `is_for_sale = 1` and `special_access = 1`.
     *
     * @param list<int> $productIds
     * @return list<int>
     */
    public function filterEligibleProductIds(array $productIds): array;
}
