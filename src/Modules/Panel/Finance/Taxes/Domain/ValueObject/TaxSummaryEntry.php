<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\ValueObject;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Value Object representing a single aggregated row in the document tax summary table.
 */
final readonly class TaxSummaryEntry
{
    /**
     * TaxSummaryEntry constructor.
     *
     * @param string $taxCode Unique tax rate identifier code
     * @param string $taxName Display name of tax rate
     * @param float $ratePercent Percentage rate
     * @param TaxStatus $taxStatus Legal tax status
     * @param float $netBase Total net tax base for this tax rate
     * @param float $taxAmount Total tax amount for this tax rate
     * @param float $grossAmount Total gross amount for this tax rate
     * @param string|null $legalClause Legal note or reference to legal act
     */
    public function __construct(
        public string $taxCode,
        public string $taxName,
        public float $ratePercent,
        public TaxStatus $taxStatus,
        public float $netBase,
        public float $taxAmount,
        public float $grossAmount,
        public ?string $legalClause = null,
    ) {
    }

    /**
     * Convert TaxSummaryEntry to associative array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'tax_code' => $this->taxCode,
            'tax_name' => $this->taxName,
            'rate_percent' => $this->ratePercent,
            'tax_status' => $this->taxStatus->value,
            'net_base' => $this->netBase,
            'tax_amount' => $this->taxAmount,
            'gross_amount' => $this->grossAmount,
            'legal_clause' => $this->legalClause,
        ];
    }
}
