<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\ValueObject;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable Value Object representing the calculated tax outcome for a single line item.
 */
final readonly class LineTaxResult
{
    /**
     * LineTaxResult constructor.
     *
     * @param string $taxCode Unique tax code (e.g. VAT_23)
     * @param string $taxName Display tax name
     * @param float $ratePercent Tax rate percentage (e.g. 23.0)
     * @param TaxCalculationMode $calculationMode Mode used for calculation
     * @param TaxStatus $taxStatus Legal tax status
     * @param float $netAmount Net base amount after line discount
     * @param float $taxAmount Calculated tax amount
     * @param float $grossAmount Calculated gross amount
     * @param float $whtAmount Optional withholding tax amount deducted
     * @param string|null $legalClause Optional legal exemption or reverse charge clause
     * @param string|null $fiscalCode Optional reporting code for e-invoicing
     */
    public function __construct(
        public string $taxCode,
        public string $taxName,
        public float $ratePercent,
        public TaxCalculationMode $calculationMode,
        public TaxStatus $taxStatus,
        public float $netAmount,
        public float $taxAmount,
        public float $grossAmount,
        public float $whtAmount = 0.0,
        public ?string $legalClause = null,
        public ?string $fiscalCode = null,
    ) {
    }

    /**
     * Convert LineTaxResult to associative array for JSON serialization or snapshots.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'tax_code' => $this->taxCode,
            'tax_name' => $this->taxName,
            'rate_percent' => $this->ratePercent,
            'calculation_mode' => $this->calculationMode->value,
            'tax_status' => $this->taxStatus->value,
            'net_amount' => $this->netAmount,
            'tax_amount' => $this->taxAmount,
            'gross_amount' => $this->grossAmount,
            'wht_amount' => $this->whtAmount,
            'legal_clause' => $this->legalClause,
            'fiscal_code' => $this->fiscalCode,
        ];
    }
}
