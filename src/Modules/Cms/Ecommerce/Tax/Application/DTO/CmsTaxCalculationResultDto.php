<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Tax\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Data Transfer Object presenting calculated tax summaries, VAT rates, and legal notes.
 *
 * @package App\Modules\Cms\Ecommerce\Tax\Application\DTO
 */
final readonly class CmsTaxCalculationResultDto
{
    /**
     * @param float $subtotalNet Total net amount of goods.
     * @param float $totalTax Total calculated tax amount.
     * @param float $totalGross Total gross amount payable.
     * @param float $shippingNet Calculated net shipping fee.
     * @param float $shippingTax Calculated shipping tax fee.
     * @param float $shippingGross Total gross shipping fee.
     * @param bool $isReverseCharge True if intra-EU reverse charge applies.
     * @param bool $isExport True if export zero-rating applies.
     * @param ?string $legalExemptionNote Statutory notice printed on invoice.
     * @param list<array<string, mixed>> $taxBreakdown Tax baskets grouped by percentage.
     * @param ?float $shippingRatePercent VAT rate applied to the shipping fee, or null when unspecified.
     */
    public function __construct(
        public float $subtotalNet,
        public float $totalTax,
        public float $totalGross,
        public float $shippingNet,
        public float $shippingTax,
        public float $shippingGross,
        public bool $isReverseCharge = false,
        public bool $isExport = false,
        public ?string $legalExemptionNote = null,
        public array $taxBreakdown = [],
        public ?float $shippingRatePercent = null
    ) {
    }

    /**
     * Serializes result to array for JSON API representation.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'subtotal_net'         => round($this->subtotalNet, 2),
            'total_tax'            => round($this->totalTax, 2),
            'total_gross'          => round($this->totalGross, 2),
            'shipping_net'         => round($this->shippingNet, 2),
            'shipping_tax'         => round($this->shippingTax, 2),
            'shipping_gross'       => round($this->shippingGross, 2),
            'is_reverse_charge'    => $this->isReverseCharge,
            'is_export'            => $this->isExport,
            'legal_exemption_note' => $this->legalExemptionNote,
            'tax_breakdown'        => $this->taxBreakdown,
        ];
    }
}
