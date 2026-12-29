<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Cart\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;

/**
 * Cart aggregate root representing an active customer shopping cart.
 *
 * @package App\Modules\Cms\Ecommerce\Cart\Domain\Model
 */
final class Cart
{
    /**
     * @param int                 $id
     * @param string              $sessionToken
     * @param ?int                $userId
     * @param string              $currency
     * @param int                 $itemsCount
     * @param float               $totalNet
     * @param float               $totalGross
     * @param DateTimeImmutable   $expiresAt
     * @param list<CartItem>      $items
     */
    public function __construct(
        public int $id,
        public string $sessionToken,
        public ?int $userId = null,
        public string $currency = '',
        public int $itemsCount = 0,
        public float $totalNet = 0.00,
        public float $totalGross = 0.00,
        public ?DateTimeImmutable $expiresAt = null,
        public array $items = []
    ) {
        $this->expiresAt ??= (new DateTimeImmutable())->modify('+30 days');
    }

    /**
     * Recalculates total summary values across all cart line items.
     */
    public function recalculateTotals(): void
    {
        $count = 0;
        $net = 0.0;
        $gross = 0.0;

        foreach ($this->items as $item) {
            $item->recalculate();
            $count += $item->quantity;
            $net += ($item->unitPriceNet * $item->quantity);
            $gross += $item->totalGross;
        }

        $this->itemsCount = $count;
        $this->totalNet = round($net, 2);
        $this->totalGross = round($gross, 2);
    }

    /**
     * Checks if cart currently contains zero line items.
     */
    public function isEmpty(): bool
    {
        return empty($this->items) || $this->itemsCount === 0;
    }

    /**
     * Finds line item by item primary ID.
     */
    public function findItem(int $itemId): ?CartItem
    {
        return array_find(
            $this->items,
            static fn(CartItem $item): bool => $item->id === $itemId
        );
    }

    /**
     * Finds existing item matching product/variant/service + CPQ customization identity to combine quantities.
     *
     * @param array<string, mixed> $attributesSnapshot
     */
    public function findMatchingItem(
        string $itemType,
        ?int $productId,
        ?int $variantId,
        ?int $serviceId,
        array $attributesSnapshot = []
    ): ?CartItem {
        $targetSig = self::buildCustomizationSignature($attributesSnapshot);
        foreach ($this->items as $item) {
            if ($item->itemType !== $itemType) {
                continue;
            }
            $sameTarget = $itemType === 'product'
                ? ($item->productId === $productId && $item->variantId === $variantId)
                : ($itemType === 'service' && $item->serviceId === $serviceId);
            if ($sameTarget && self::buildCustomizationSignature($item->attributesSnapshot) === $targetSig) {
                return $item;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $snapshot */
    private static function buildCustomizationSignature(array $snapshot): string
    {
        $locked = !empty($snapshot['price_locked']) ? '1' : '0';
        $quoteId = (string) ($snapshot['source_quote_id'] ?? '');
        $sharedSel = (string) ($snapshot['shared_cart_selector'] ?? '');
        $cpq = is_array($snapshot['cpq'] ?? null) ? $snapshot['cpq'] : [];
        if ($cpq !== []) {
            ksort($cpq);
        }

        return $locked . '|' . $quoteId . '|' . $sharedSel . '|' . json_encode($cpq);
    }

    public function totalQuantity(): int
    {
        return $this->itemsCount;
    }

    /**
     * Checks whether the cart contains at least one physical product requiring carrier shipping.
     */
    public function hasPhysicalItems(): bool
    {
        return array_any(
            $this->items,
            static fn(CartItem $item): bool => $item->itemType === 'product'
        );
    }
}
