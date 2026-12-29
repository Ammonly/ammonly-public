<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Snapshot line item in a placed order.
 *
 * @package App\Modules\Cms\Ecommerce\Checkout\Domain\Model
 */
final class OrderItem
{
    /**
     * @param int                   $id
     * @param int                   $orderId
     * @param string                $itemType ('product' | 'service')
     * @param ?int                  $productId
     * @param ?int                  $variantId
     * @param ?int                  $serviceId
     * @param ?string               $sku
     * @param string                $name
     * @param float                 $unitPriceNet
     * @param float                 $unitPriceGross
     * @param float                 $taxRate
     * @param int                   $quantity
     * @param float                 $totalGross
     * @param array<string, string> $attributesSnapshot
     */
    public function __construct(
        public int $id,
        public int $orderId,
        public string $itemType,
        public ?int $productId,
        public ?int $variantId,
        public ?int $serviceId,
        public ?string $sku,
        public string $name,
        public float $unitPriceNet,
        public float $unitPriceGross,
        public float $taxRate,
        public int $quantity,
        public float $totalGross,
        public array $attributesSnapshot = []
    ) {
    }
}
