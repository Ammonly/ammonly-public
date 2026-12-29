<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Data Transfer Object for simulating or calculating multi-item document taxes.
 */
final readonly class CalculateDocumentRequest
{
    /**
     * CalculateDocumentRequest constructor.
     *
     * @param array<int, array{
     *     unit_price: float,
     *     quantity: float,
     *     discount?: float,
     *     tax_rate_id?: int,
     *     tax_code?: string,
     *     cost_price?: float|null,
     *     item_type?: string
     * }> $items
     * @param string $customerType
     * @param string $geoZone
     * @param float $globalDiscount
     * @param float $shippingNet
     * @param int|null $shippingTaxRateId
     * @param float $returnableDeposits
     * @param string $roundingStrategy
     * @param string $roundingMethod
     */
    public function __construct(
        public array $items = [],
        public string $customerType = 'all',
        public string $geoZone = 'domestic',
        public float $globalDiscount = 0.0,
        public float $shippingNet = 0.0,
        public ?int $shippingTaxRateId = null,
        public float $returnableDeposits = 0.0,
        public string $roundingStrategy = 'line_level',
        public string $roundingMethod = 'half_up',
    ) {
    }

    /**
     * Create DTO from request payload.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $rawItems = isset($data['items']) && is_array($data['items']) ? $data['items'] : [];
        $items = [];

        foreach ($rawItems as $raw) {
            $items[] = [
                'unit_price' => (float) ($raw['unit_price'] ?? 0.0),
                'quantity' => (float) ($raw['quantity'] ?? 1.0),
                'discount' => (float) ($raw['discount'] ?? 0.0),
                'tax_rate_id' => isset($raw['tax_rate_id']) ? (int) $raw['tax_rate_id'] : null,
                'tax_code' => isset($raw['tax_code']) ? (string) $raw['tax_code'] : null,
                'cost_price' => isset($raw['cost_price']) ? (float) $raw['cost_price'] : null,
                'item_type' => (string) ($raw['item_type'] ?? 'product'),
            ];
        }

        return new self(
            items: $items,
            customerType: (string) ($data['customer_type'] ?? 'all'),
            geoZone: (string) ($data['geo_zone'] ?? 'domestic'),
            globalDiscount: (float) ($data['global_discount'] ?? 0.0),
            shippingNet: (float) ($data['shipping_net'] ?? 0.0),
            shippingTaxRateId: isset($data['shipping_tax_rate_id']) ? (int) $data['shipping_tax_rate_id'] : null,
            returnableDeposits: (float) ($data['returnable_deposits'] ?? 0.0),
            roundingStrategy: (string) ($data['rounding_strategy'] ?? 'line_level'),
            roundingMethod: (string) ($data['rounding_method'] ?? 'half_up'),
        );
    }
}
