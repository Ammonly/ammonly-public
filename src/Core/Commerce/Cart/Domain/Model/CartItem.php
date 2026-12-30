<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Cart\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Line item inside a customer cart.
 *
 * @package App\Core\Commerce\Cart\Domain\Model
 */
final class CartItem
{
    /**
     * @param int                   $id
     * @param int                   $cartId
     * @param string                $itemType ('product' | 'service')
     * @param ?int                  $productId
     * @param ?int                  $variantId
     * @param ?int                  $serviceId
     * @param string                $itemName
     * @param ?string               $sku
     * @param float                 $unitPriceNet
     * @param float                 $unitPriceGross
     * @param float                 $taxRate
     * @param int                   $quantity
     * @param float                 $totalGross
     * @param array<string, mixed>  $attributesSnapshot
     * @param ?string               $thumbnailUrl
     * @param bool                  $isDigitalOrCustom
     */
    public function __construct(
        public int $id,
        public int $cartId,
        public string $itemType,
        public ?int $productId,
        public ?int $variantId,
        public ?int $serviceId,
        public string $itemName,
        public ?string $sku,
        public float $unitPriceNet,
        public float $unitPriceGross,
        public float $taxRate,
        public int $quantity,
        public float $totalGross,
        public array $attributesSnapshot = [],
        public ?string $thumbnailUrl = null,
        public bool $isDigitalOrCustom = false
    ) {
    }

    /**
     * Checks whether this line item represents a physical product requiring carrier shipment.
     */
    public function isPhysicalProduct(): bool
    {
        return $this->itemType === 'product' && !$this->isDigitalOrCustom;
    }

    /**
     * Recalculates line gross total using exclusive net+VAT math when configured, or unit gross fallback.
     */
    public function recalculate(): void
    {
        $calcMode = strtolower(trim((string) ($this->attributesSnapshot['tax_calc_mode'] ?? '')));
        if ($calcMode === 'exclusive' && $this->unitPriceNet > 0.0) {
            $net = $this->totalNet();
            $tax = $this->taxRate > 0.0 ? round($net * ($this->taxRate / 100.0), 2) : 0.0;
            $this->totalGross = round($net + $tax, 2);
            return;
        }
        $this->totalGross = round($this->unitPriceGross * $this->quantity, 2);
    }

    public function totalNet(): float
    {
        return round($this->unitPriceNet * $this->quantity, 2);
    }

    public function totalTax(): float
    {
        return round($this->totalGross - $this->totalNet(), 2);
    }
}
