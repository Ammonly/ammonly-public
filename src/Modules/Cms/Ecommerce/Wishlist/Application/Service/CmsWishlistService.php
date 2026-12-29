<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Wishlist\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Policy\CmsViewAccessPolicy;
use App\Modules\Cms\Ecommerce\Catalog\Application\Service\CmsCatalogService;
use App\Modules\Cms\Ecommerce\Wishlist\Domain\Model\CmsWishlistItem;
use App\Modules\Cms\Ecommerce\Wishlist\Domain\Repository\CmsWishlistRepositoryInterface;
use InvalidArgumentException;

/**
 * Application service governing customer-scoped Tier 4 storefront wishlists.
 *
 * Enforces strict ownership (`customer_id`), product sale eligibility (`is_for_sale = 1`
 * and `special_access = 1`), and bounded guest-to-customer localStorage merges.
 *
 * @package App\Modules\Cms\Ecommerce\Wishlist\Application\Service
 */
final readonly class CmsWishlistService
{
    public const int MAX_MERGE_ITEMS = 50;
    private const string ERR_AUTH_REQUIRED = 'Authenticated customer is required.';

    public function __construct(
        private CmsWishlistRepositoryInterface $wishlistRepo,
        private ?CmsCatalogService $catalogService = null,
        private CmsViewAccessPolicy $viewAccessPolicy = new CmsViewAccessPolicy(),
    ) {
    }

    /**
     * Returns active wishlist entries with hydrated purchasable products for a customer.
     *
     * @return list<CmsWishlistItem>
     */
    public function listForCustomer(int $customerId, int $limit = 100, int $offset = 0): array
    {
        if ($customerId <= 0) {
            return [];
        }
        $items = $this->wishlistRepo->findActiveItemsForCustomer($customerId, $limit, $offset);
        if ($this->catalogService === null || $items === []) {
            return $items;
        }
        $visitorCtx = $this->customerVisitorContext($customerId);

        return array_values(array_filter(
            $items,
            fn(CmsWishlistItem $item): bool => $this->isProductVisible($item->productId, $visitorCtx)
        ));
    }

    /**
     * Returns distinct active product IDs saved by a customer.
     *
     * @return list<int>
     */
    public function getProductIdsForCustomer(int $customerId): array
    {
        if ($customerId <= 0) {
            return [];
        }
        $ids = $this->wishlistRepo->findActiveProductIdsForCustomer($customerId);
        if ($this->catalogService === null || $ids === []) {
            return $ids;
        }
        $visitorCtx = $this->customerVisitorContext($customerId);

        return array_values(array_filter(
            $ids,
            fn(int $pid): bool => $this->isProductVisible($pid, $visitorCtx)
        ));
    }

    /**
     * Counts active saved items for a customer.
     */
    public function countForCustomer(int $customerId): int
    {
        if ($customerId <= 0) {
            return 0;
        }
        if ($this->catalogService !== null) {
            return count($this->getProductIdsForCustomer($customerId));
        }

        return $this->wishlistRepo->countActiveForCustomer($customerId);
    }

    /**
     * Toggles a product (and optional variant) in the authenticated customer's wishlist.
     *
     * Rejects non-existent, hidden (`special_access != 1`), or non-for-sale (`is_for_sale = 0`)
     * products when adding.
     *
     * @return array{
     *     saved: bool,
     *     product_id: int,
     *     variant_id: int,
     *     count: int,
     *     product_ids: list<int>
     * }
     */
    public function toggle(int $customerId, int $productId, int $variantId = 0): array
    {
        if ($customerId <= 0) {
            throw new InvalidArgumentException(self::ERR_AUTH_REQUIRED);
        }
        if ($productId <= 0) {
            throw new InvalidArgumentException('Valid positive product_id is required.');
        }
        if ($variantId < 0) {
            throw new InvalidArgumentException('variant_id must be a non-negative integer.');
        }

        if ($this->wishlistRepo->hasActiveItem($customerId, $productId, $variantId)) {
            $this->wishlistRepo->softRemoveItem($customerId, $productId, $variantId);
            $saved = false;
        } else {
            $visitorCtx = $this->customerVisitorContext($customerId);
            if (
                !$this->isProductVisible($productId, $visitorCtx)
                || !$this->wishlistRepo->isProductEligibleForWishlist($productId, $variantId)
            ) {
                throw new InvalidArgumentException('Product is not available for sale.');
            }
            $this->wishlistRepo->upsertActiveItem($customerId, $productId, $variantId);
            $saved = true;
        }

        $productIds = $this->getProductIdsForCustomer($customerId);

        return [
            'saved'       => $saved,
            'product_id'  => $productId,
            'variant_id'  => $variantId,
            'count'       => count($productIds),
            'product_ids' => $productIds,
        ];
    }

    /**
     * Removes a product from the authenticated customer's wishlist strictly scoped to `$customerId`.
     *
     * @return array{
     *     removed: bool,
     *     product_id: int,
     *     count: int,
     *     product_ids: list<int>
     * }
     */
    public function remove(int $customerId, int $productId, ?int $variantId = null): array
    {
        if ($customerId <= 0) {
            throw new InvalidArgumentException(self::ERR_AUTH_REQUIRED);
        }
        if ($productId <= 0) {
            throw new InvalidArgumentException('Valid positive product_id is required.');
        }
        if ($variantId !== null && $variantId < 0) {
            throw new InvalidArgumentException('variant_id must be a non-negative integer.');
        }

        $affected = $this->wishlistRepo->softRemoveItem($customerId, $productId, $variantId);
        $productIds = $this->getProductIdsForCustomer($customerId);

        return [
            'removed'     => $affected > 0,
            'product_id'  => $productId,
            'count'       => count($productIds),
            'product_ids' => $productIds,
        ];
    }

    /**
     * Merges a bounded list of guest localStorage items into the customer's wishlist.
     *
     * Silently skips non-existent, hidden, or non-for-sale (`is_for_sale = 0`) items so stale
     * client localStorage never breaks login synchronization.
     *
     * @param list<int|array{product_id: int, variant_id?: int}> $items
     * @return array{
     *     merged_count: int,
     *     skipped_count: int,
     *     count: int,
     *     product_ids: list<int>
     * }
     */
    public function mergeGuestItems(int $customerId, array $items): array
    {
        if ($customerId <= 0) {
            throw new InvalidArgumentException(self::ERR_AUTH_REQUIRED);
        }

        $normalized = $this->normalizeMergeCandidates($items);
        if ($normalized === []) {
            $productIds = $this->getProductIdsForCustomer($customerId);
            return [
                'merged_count'  => 0,
                'skipped_count' => 0,
                'count'         => count($productIds),
                'product_ids'   => $productIds,
            ];
        }

        $candidateProdIds = array_values(array_unique(array_column($normalized, 'product_id')));
        $eligibleMap = array_flip($this->wishlistRepo->filterEligibleProductIds($candidateProdIds));
        $visitorCtx = $this->customerVisitorContext($customerId);

        $merged = 0;
        $skipped = 0;
        foreach ($normalized as $pair) {
            $pid = $pair['product_id'];
            $vid = $pair['variant_id'];
            $isEligible = isset($eligibleMap[$pid])
                && $this->isProductVisible($pid, $visitorCtx)
                && ($vid === 0 || $this->wishlistRepo->isProductEligibleForWishlist($pid, $vid));

            if (!$isEligible) {
                $skipped++;
                continue;
            }

            $this->wishlistRepo->upsertActiveItem($customerId, $pid, $vid);
            $merged++;
        }

        $productIds = $this->getProductIdsForCustomer($customerId);

        return [
            'merged_count'  => $merged,
            'skipped_count' => $skipped,
            'count'         => count($productIds),
            'product_ids'   => $productIds,
        ];
    }

    /**
     * @param list<int|array{product_id: int, variant_id?: int}> $items
     * @return list<array{product_id: int, variant_id: int}>
     */
    private function normalizeMergeCandidates(array $items): array
    {
        $unique = [];
        foreach (array_slice($items, 0, self::MAX_MERGE_ITEMS) as $entry) {
            if (is_int($entry)) {
                $pid = $entry;
                $vid = 0;
            } else {
                $pid = (int) ($entry['product_id'] ?? 0);
                $vid = (int) ($entry['variant_id'] ?? 0);
            }
            if ($pid <= 0 || $vid < 0) {
                continue;
            }
            $unique[$pid . ':' . $vid] = ['product_id' => $pid, 'variant_id' => $vid];
        }

        return array_values($unique);
    }

    /** @return array{is_authenticated: true, user_id: int, client_id: int, identity_space: string} */
    private function customerVisitorContext(int $customerId): array
    {
        return [
            'is_authenticated' => true,
            'user_id'          => $customerId,
            'client_id'        => $customerId,
            'identity_space'   => 'customer',
        ];
    }

    /** @param array<string, mixed> $visitorCtx */
    private function isProductVisible(int $productId, array $visitorCtx): bool
    {
        return $this->catalogService === null
            || $this->catalogService->isProductVisibleToVisitor($productId, $this->viewAccessPolicy, $visitorCtx);
    }
}
