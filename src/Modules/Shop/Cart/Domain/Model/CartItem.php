<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Cart\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Line item inside a customer cart.
 *
 * @package App\Modules\Shop\Cart\Domain\Model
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
        public ?string $thumbnailUrl = null
    ) {
    }

    /**
     * Recalculates total gross based on quantity and unit gross price.
     */
    public function recalculate(): void
    {
        $this->totalGross = round($this->unitPriceGross * $this->quantity, 2);
    }
}
