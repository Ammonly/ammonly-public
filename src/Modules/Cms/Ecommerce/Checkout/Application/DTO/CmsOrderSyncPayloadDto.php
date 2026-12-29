<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Data Transfer Object for synchronizing storefront orders with CRM orders and inventory tables.
 *
 * @package App\Modules\Cms\Ecommerce\Checkout\Application\DTO
 */
final readonly class CmsOrderSyncPayloadDto
{
    /**
     * @param list<array<string, mixed>> $fallbackItems
     */
    public function __construct(
        public string $orderNumber,
        public float $subtotal,
        public float $taxTotal,
        public float $grandTotal,
        public string $currency,
        public ?string $customerNote = null,
        public ?int $cmsOrderId = null,
        public float $discountTotal = 0.0,
        public string $shippingMethod = 'courier',
        public float $shippingCostGross = 0.0,
        public string $paymentMethod = 'transfer',
        public array $fallbackItems = [],
        public ?float $shippingTaxRate = null
    ) {
    }
}
