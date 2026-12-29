<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Cart\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Tier\Policy\CmsViewAccessPolicy;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Ecommerce\Cart\Domain\Exception\CmsCartException;
use App\Modules\Cms\Ecommerce\Cart\Domain\Model\Cart;
use App\Modules\Cms\Ecommerce\Cart\Domain\Model\CartItem;
use App\Modules\Cms\Ecommerce\Cart\Domain\Repository\CmsCartRepositoryInterface;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Category;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\Product;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Model\ProductVariant;
use App\Modules\Cms\Ecommerce\Catalog\Domain\Repository\CmsCatalogRepositoryInterface;

/** Service orchestrating cart sessions, item additions, server-side price validation, and recalculation. */
final readonly class CmsCartService
{
    private CmsViewAccessPolicy $accessPolicy;

    public function __construct(
        private CmsCartRepositoryInterface $cartRepo, private CmsCatalogRepositoryInterface $catalogRepo,
        ?CmsViewAccessPolicy $accessPolicy = null, private ?CmsCartSyncCoordinator $syncCoordinator = null,
        private ?CmsItemPricingCascadeService $pricingCascade = null,
        private ?CmsConfigService $configService = null,
    ) {
        $this->accessPolicy = $accessPolicy ?? new CmsViewAccessPolicy();
    }

    /** Resolves active cart by guest session token or creates a new one while preventing cross-customer BOLA. */
    public function getOrCreateCart(string $sessionToken, ?int $userId = null): Cart
    {
        $uid = ($userId !== null && $userId > 0) ? $userId : null;
        $cart = $sessionToken !== '' ? $this->cartRepo->findByToken($sessionToken) : null;
        if ($cart !== null && $this->isForeignUserCart($cart, $uid)) {
            [$cart, $sessionToken] = [null, ''];
        }
        if ($cart !== null && $uid !== null && $cart->userId === null) {
            $cart->userId = $uid;
            $this->cartRepo->save($cart);
            $this->syncCoordinator?->syncCartMutation($cart, $uid, 'active', true, 0);
            return $cart;
        }
        $cart ??= ($uid !== null ? $this->cartRepo->findByUserId($uid) : null);
        if ($cart === null) {
            $cart = new Cart(id: 0, sessionToken: $sessionToken ?: bin2hex(random_bytes(16)), userId: $uid);
            $this->cartRepo->save($cart);
            $this->syncCoordinator?->syncCartMutation($cart, $uid);
        }
        return $cart;
    }

    /** Read-only lookup of an existing cart without inserting a new database record. */
    public function findExistingCart(string $sessionToken, ?int $userId = null): ?Cart
    {
        $uid = ($userId !== null && $userId > 0) ? $userId : null;
        $cart = $sessionToken !== '' ? $this->cartRepo->findByToken($sessionToken) : null;
        if ($cart !== null && $this->isForeignUserCart($cart, $uid)) {
            $cart = null;
        }
        return $cart ?? ($uid !== null ? $this->cartRepo->findByUserId($uid) : null);
    }

    /** Resolves a read-only cart for storefront viewing without persisting empty rows, rotating foreign tokens. */
    public function resolveSafeViewCart(string $sessionToken, ?int $userId = null): Cart
    {
        $uid = ($userId !== null && $userId > 0) ? $userId : null;
        $cart = $sessionToken !== '' ? $this->cartRepo->findByToken($sessionToken) : null;
        if ($cart !== null && $this->isForeignUserCart($cart, $uid)) {
            [$cart, $sessionToken] = [null, bin2hex(random_bytes(16))];
        }
        $cart ??= ($uid !== null ? $this->cartRepo->findByUserId($uid) : null);
        return $cart ?? new Cart(id: 0, sessionToken: $sessionToken ?: bin2hex(random_bytes(16)), userId: $uid);
    }

    private function isForeignUserCart(Cart $cart, ?int $uid): bool {
        return $cart->userId !== null && ($uid === null || $cart->userId !== $uid);
    }
    public function getCartItemCount(string $sessionToken, ?int $userId = null): int {
        return $this->findExistingCart($sessionToken, $userId)?->totalQuantity() ?? 0;
    }

    /** @param array<string, string> $customAttributes */
    public function addItem(
        string $sessionToken, ?int $userId, string $itemType, int $itemId,
        ?int $variantId = null, int $quantity = 1, array $customAttributes = []
    ): Cart {
        $cart = $this->getOrCreateCart($sessionToken, $userId);
        $this->assertCartNotLockedByPicklistState($cart);
        $safeQty = max(1, min(999, $quantity));
        $effectiveUserId = ($userId !== null && $userId > 0) ? $userId : $cart->userId;
        $visitorCtx = [
            'is_authenticated' => $effectiveUserId !== null && $effectiveUserId > 0,
            'user_id'          => ($effectiveUserId !== null && $effectiveUserId > 0) ? $effectiveUserId : null,
        ];

        if ($itemType === 'product') {
            $this->addProduct($cart, $itemId, $variantId, $safeQty, $visitorCtx, $customAttributes);
            $this->syncCoordinator?->syncCartMutation($cart, $effectiveUserId);
            return $cart;
        }

        if ($itemType === 'service') {
            $this->addService($cart, $itemId, $safeQty, $visitorCtx);
            $this->syncCoordinator?->syncCartMutation($cart, $effectiveUserId);
            return $cart;
        }

        throw new CmsCartException('Unsupported cart item type.');
    }

    /** @param array<string, mixed> $visitorCtx @param array<string, string> $customAttributes */
    private function addProduct(
        Cart $cart, int $itemId, ?int $variantId, int $safeQty, array $visitorCtx, array $customAttributes = []
    ): void {
        $product = $this->catalogRepo->findProductById($itemId);
        $valid = $product !== null
            && $product->isAvailableForSale()
            && $this->isCategoryIdAccessible($product->categoryId, $visitorCtx);
        if (!$valid) {
            throw new CmsCartException('The selected product is currently unavailable for sale.');
        }

        $snap = $this->resolveProductSnapshot($product, $variantId);
        $validCpq = $this->pricingCascade !== null
            ? $this->pricingCascade->validateAndNormalizeCpqOptions($itemId, $customAttributes)
            : $customAttributes;
        if ($validCpq !== []) {
            $snap['attrs']['cpq'] = $validCpq;
        }
        $userId = is_int($visitorCtx['user_id'] ?? null) ? $visitorCtx['user_id'] : null;
        $this->appendOrIncrementItem($cart, [
            'item_type' => 'product', 'product_id' => $itemId, 'variant_id' => $variantId, 'service_id' => null,
            'cat_id' => $product->categoryId, 'user_id' => $userId,
            'name' => $snap['name'], 'sku' => $snap['sku'], 'net' => $snap['net'], 'gross' => $snap['gross'],
            'tax_rate' => $product->taxRate, 'attrs' => $snap['attrs'], 'thumb' => $snap['thumb'],
        ], $safeQty);
    }

    /** @return array{name: string, sku: string, net: float, gross: float, attrs: array<string, mixed>, thumb: ?string}
     */
    private function resolveProductSnapshot(Product $product, ?int $variantId): array
    {
        $metaAttrs = [
            'category_id'         => $product->categoryId,
            'regular_price_gross' => $product->salesPriceGross,
            'is_discounted'       => false,
        ];
        $snapshot = [
            'name' => $product->productName, 'sku' => $product->sku,
            'net' => $product->salesPriceNet, 'gross' => $product->salesPriceGross,
            'attrs' => $metaAttrs, 'thumb' => $product->thumbnailUrl,
        ];
        if ($variantId === null) {
            return $snapshot;
        }
        if ($variantId <= 0) {
            throw new CmsCartException('Invalid product variant identifier.');
        }
        $variant = array_find($product->variants, static fn(ProductVariant $v): bool => $v->id === $variantId);
        if ($variant === null || !$variant->isActive || $variant->productId !== $product->id) {
            throw new CmsCartException('The selected product variant is invalid or unavailable.');
        }
        if (!$variant->isInStock()) {
            throw new CmsCartException('The selected product variant is out of stock.');
        }
        $gross = $variant->priceOverrideGross ?? $snapshot['gross'];
        $net = $variant->priceOverrideGross !== null
            ? ($variant->priceOverrideNet ?? round($gross / (1 + ($product->taxRate / 100)), 2))
            : $snapshot['net'];
        $metaAttrs['is_discounted'] = $gross + 0.005 < $product->salesPriceGross;

        return [
            'name' => $snapshot['name'] . ' - ' . $variant->variantName, 'sku' => $variant->variantSku,
            'net' => $net, 'gross' => $gross, 'attrs' => array_replace($variant->attributes, $metaAttrs),
            'thumb' => $variant->thumbnailUrl ?? $snapshot['thumb'],
        ];
    }

    /** @param array<string, mixed> $visitorCtx */
    private function addService(Cart $cart, int $itemId, int $safeQty, array $visitorCtx): void
    {
        $service = $this->catalogRepo->findServiceById($itemId);
        $valid = $service !== null
            && $service->isAvailableForSale()
            && $this->isCategoryIdAccessible($service->categoryId, $visitorCtx);
        if (!$valid) {
            throw new CmsCartException('The selected service is currently unavailable for sale.');
        }

        $this->appendOrIncrementItem($cart, [
            'item_type' => 'service', 'product_id' => null, 'variant_id' => null, 'service_id' => $itemId,
            'name' => $service->serviceName, 'sku' => $service->sku, 'net' => $service->salesPriceNet,
            'gross' => $service->salesPriceGross, 'tax_rate' => $service->taxRate, 'attrs' => [],
            'thumb' => $service->thumbnailUrl,
        ], $safeQty);
    }

    /** @param array<string, mixed> $spec */
    private function appendOrIncrementItem(Cart $cart, array $spec, int $safeQty): void
    {
        $existing = $cart->findMatchingItem(
            $spec['item_type'], $spec['product_id'], $spec['variant_id'], $spec['service_id'], $spec['attrs']
        );
        if ($existing !== null) {
            $existing->quantity = min(999, $existing->quantity + $safeQty);
            $this->recalculateProductCascade($existing, $spec['cat_id'] ?? null, $spec['user_id'] ?? null);
            $existing->recalculate();
            $this->cartRepo->updateItem($existing);
            $cart->recalculateTotals();
            $this->cartRepo->save($cart);
            return;
        }
        [$gross, $net] = [$spec['gross'], $spec['net']];
        if ($spec['item_type'] === 'product' && $this->pricingCascade !== null && $spec['product_id'] !== null) {
            $priceSpec = [
                'gross' => $gross, 'net' => $net, 'tax_rate' => (float) $spec['tax_rate'],
                'locked_gross' => $gross, 'locked_net' => $net,
            ];
            [$gross, $net] = $this->pricingCascade->resolveProductUnitPrices(
                (int) $spec['product_id'], $spec['cat_id'] ?? null, $safeQty,
                $priceSpec, $spec['user_id'] ?? null, $spec['attrs']
            );
        }
        $newItem = new CartItem(
            0, $cart->id, $spec['item_type'], $spec['product_id'], $spec['variant_id'], $spec['service_id'],
            $spec['name'], $spec['sku'], $net, $gross, $spec['tax_rate'], $safeQty,
            round($gross * $safeQty, 2), $spec['attrs'], $spec['thumb']
        );
        $this->cartRepo->addItem($cart, $newItem);
    }

    private function recalculateProductCascade(CartItem $item, ?int $catId, ?int $userId): void
    {
        if ($item->itemType !== 'product' || $item->productId === null || $this->pricingCascade === null) {
            return;
        }
        $product = $this->catalogRepo->findProductById($item->productId);
        if ($product === null) {
            return;
        }
        $snap = $this->resolveProductSnapshot($product, $item->variantId);
        $priceSpec = [
            'gross' => $snap['gross'], 'net' => $snap['net'], 'tax_rate' => $product->taxRate,
            'locked_gross' => $item->unitPriceGross, 'locked_net' => $item->unitPriceNet,
        ];
        [$item->unitPriceGross, $item->unitPriceNet] = $this->pricingCascade->resolveProductUnitPrices(
            $product->id, $catId ?? $product->categoryId, $item->quantity,
            $priceSpec, $userId, $item->attributesSnapshot
        );
    }

    /** @param array<string, mixed> $visitorCtx */
    private function isCategoryIdAccessible(?int $categoryId, array $visitorCtx): bool
    {
        if ($categoryId === null || $categoryId <= 0) {
            return true;
        }
        $indexed = $this->indexCategoriesById($this->catalogRepo->findCategories());

        return $indexed === []
            || (isset($indexed[$categoryId])
                && $this->isCategoryAncestryAccessible($indexed[$categoryId], $indexed, $visitorCtx));
    }

    /** @param list<Category> $categories @return array<int, Category> */
    private function indexCategoriesById(array $categories): array
    {
        $indexed = [];
        $stack = $categories;
        while ($stack !== []) {
            /** @var Category $cat */
            $cat = array_pop($stack);
            $indexed[$cat->id] = $cat;
            array_push($stack, ...$cat->children);
        }
        return $indexed;
    }

    /**
     * @param array<int, Category> $indexed
     * @param array<string, mixed> $visitorCtx
     */
    private function isCategoryAncestryAccessible(Category $start, array $indexed, array $visitorCtx): bool
    {
        [$cursor, $visited] = [$start, []];
        while ($cursor !== null && !isset($visited[$cursor->id])) {
            $visited[$cursor->id] = true;
            $allowed = $this->accessPolicy->canAccess(
                $cursor->viewAccess, $visitorCtx, ['owner' => $cursor->owner, 'co_owners' => $cursor->coOwners]
            );
            if (!$cursor->isActive || $cursor->specialAccess !== 1 || !$allowed) {
                return false;
            }
            $cursor = $cursor->parentId !== null ? ($indexed[$cursor->parentId] ?? null) : null;
        }
        return true;
    }

    /** Updates quantity of specific line item, clearing quote price locks when quantity changes or exceeds cap. */
    public function updateQuantity(string $sessionToken, int $cartItemId, int $quantity, ?int $userId = null): Cart
    {
        $cart = $this->getOrCreateCart($sessionToken, $userId);
        $this->assertCartNotLockedByPicklistState($cart);
        $item = $cart->findItem($cartItemId);
        if ($item === null) { return $cart; }
        if ($quantity <= 0) { return $this->removeItem($cart->sessionToken, $cartItemId, $userId); }
        $newQty = min(999, $quantity);
        $lockedQty = isset($item->attributesSnapshot['locked_max_qty'])
            ? (int) $item->attributesSnapshot['locked_max_qty'] : $item->quantity;
        $repriceAnyChange = $this->configService?->b2bQuoteRepriceOnQuantityChange() ?? true;
        $dropLock = $repriceAnyChange ? ($newQty !== $lockedQty) : ($newQty > $lockedQty);
        if (($item->attributesSnapshot['price_locked'] ?? '') === '1' && $dropLock) {
            unset($item->attributesSnapshot['price_locked'], $item->attributesSnapshot['locked_max_qty'],
                $item->attributesSnapshot['locked_currency'], $item->attributesSnapshot['locked_unit_price_net'],
                $item->attributesSnapshot['locked_unit_price_gross'], $item->attributesSnapshot['source_quote_id'],
                $item->attributesSnapshot['shared_cart_selector']);
            $this->restoreCatalogBasePrice($item);
        }
        $item->quantity = $newQty;
        $this->recalculateProductCascade($item, null, $cart->userId ?? $userId);
        $item->recalculate();
        $this->cartRepo->updateItem($item);
        $cart->recalculateTotals();
        $this->cartRepo->save($cart);
        $this->syncCoordinator?->syncCartMutation($cart, $cart->userId ?? $userId);
        return $cart;
    }

    /** Removes line item from cart. */
    public function removeItem(string $sessionToken, int $cartItemId, ?int $userId = null): Cart
    {
        $cart = $this->getOrCreateCart($sessionToken, $userId);
        $this->assertCartNotLockedByPicklistState($cart);
        $this->cartRepo->removeItem($cart->id, $cartItemId);
        $cart->items = array_values(array_filter($cart->items, static fn(CartItem $i): bool => $i->id !== $cartItemId));
        $cart->recalculateTotals();
        $this->cartRepo->save($cart);
        $this->syncCoordinator?->syncCartMutation($cart, $cart->userId ?? $userId);
        return $cart;
    }

    private function assertCartNotLockedByPicklistState(Cart $cart): void
    {
        foreach ($cart->items as $it) {
            if (($it->attributesSnapshot['picklist_state_locked'] ?? '') === '1') {
                throw new CmsCartException(
                    'This record is locked by its dictionary status rule and its line items cannot be modified.'
                );
            }
        }
    }

    private function restoreCatalogBasePrice(CartItem $item): void
    {
        $product = ($item->itemType === 'product' && $item->productId !== null)
            ? $this->catalogRepo->findProductById($item->productId) : null;
        if ($product !== null) {
            $snap = $this->resolveProductSnapshot($product, $item->variantId);
            [$item->unitPriceNet, $item->unitPriceGross] = [$snap['net'], $snap['gross']];
            return;
        }
        $service = ($item->itemType === 'service' && $item->serviceId !== null)
            ? $this->catalogRepo->findServiceById($item->serviceId) : null;
        if ($service !== null) {
            [$item->unitPriceNet, $item->unitPriceGross] = [$service->salesPriceNet, $service->salesPriceGross];
        }
    }

    /** Clears all items in the cart. */
    public function clearCart(string $sessionToken, ?int $userId = null): Cart
    {
        $cart = $this->getOrCreateCart($sessionToken, $userId);
        $this->cartRepo->clear($cart->id);
        [$cart->items, $cart->itemsCount, $cart->totalNet, $cart->totalGross] = [[], 0, 0.00, 0.00];
        $this->syncCoordinator?->syncCartMutation($cart, $cart->userId ?? $userId);
        return $cart;
    }
    /** Marks cart converted on order checkout and clears active line items inside caller transaction. */
    public function completeCheckoutCart(
        Cart $cart, ?int $uid, ?int $cid, ?int $cmpId, string $email, string $first, string $last
    ): void {
        $this->syncCoordinator?->markCartConverted($cart, $uid, $cid, $cmpId, $email, $first, $last);
        $this->cartRepo->clear($cart->id);
        [$cart->items, $cart->itemsCount, $cart->totalNet, $cart->totalGross] = [[], 0, 0.00, 0.00];
    }
    /** Merges guest session cart into customer's cart on login and triggers immediate CRM outbox sync. */
    public function bindCustomerCartOnLogin(string $guestToken, int $customerId): ?Cart {
        return ($this->syncCoordinator ?? new CmsCartSyncCoordinator())
            ->mergeGuestCartOnLogin($this->cartRepo, $guestToken, $customerId);
    }
}
