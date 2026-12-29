<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain repository contract for Grace Window accessory catalog eligibility, category visibility, and parcel weight.
 */
interface CmsGraceAccessoryCatalogRepositoryInterface
{
    /**
     * Loads a purchasable storefront accessory product row or returns null when unavailable.
     *
     * @return ?array<string, mixed>
     */
    public function findAvailableAccessoryProduct(int $productId): ?array;

    /**
     * Loads the storefront category hierarchy access map keyed by category ID, or null when unprovisioned.
     *
     * @return ?array<int, array<string, mixed>>
     */
    public function fetchCategoryAccessHierarchyMap(): ?array;

    /**
     * Sums total physical weight in kilograms across all items currently attached to an order.
     */
    public function sumOrderItemsWeightKg(int $orderId): float;
}
