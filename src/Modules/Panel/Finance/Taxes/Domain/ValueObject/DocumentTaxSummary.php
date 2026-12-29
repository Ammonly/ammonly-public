<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\ValueObject;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Value Object representing the complete calculation result for an entire document.
 */
final readonly class DocumentTaxSummary
{
    /**
     * DocumentTaxSummary constructor.
     *
     * @param LineTaxResult[] $lineResults Array of calculated lines
     * @param TaxSummaryEntry[] $taxBreakdown Aggregated summary table per tax rate
     * @param float $totalNet Total net base of document
     * @param float $totalTax Total tax amount of document
     * @param float $totalGross Total gross value of document
     * @param float $totalWht Total withholding tax deducted
     * @param float $totalPaymentDue Final amount to pay (Gross - WHT + Returnable deposits)
     * @param RoundingStrategy $roundingStrategy Strategy used for rounding
     * @param RoundingMethod $roundingMethod Rounding algorithm used
     */
    public function __construct(
        public array $lineResults,
        public array $taxBreakdown,
        public float $totalNet,
        public float $totalTax,
        public float $totalGross,
        public float $totalWht,
        public float $totalPaymentDue,
        public RoundingStrategy $roundingStrategy,
        public RoundingMethod $roundingMethod,
    ) {
    }

    /**
     * Convert full document summary to associative array for API responses and JSON snapshots.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'lines' => array_map(static fn(LineTaxResult $line): array => $line->toArray(), $this->lineResults),
            'tax_breakdown' => array_map(
                static fn(TaxSummaryEntry $entry): array => $entry->toArray(),
                $this->taxBreakdown
            ),
            'total_net' => $this->totalNet,
            'total_tax' => $this->totalTax,
            'total_gross' => $this->totalGross,
            'total_wht' => $this->totalWht,
            'total_payment_due' => $this->totalPaymentDue,
            'rounding_strategy' => $this->roundingStrategy->value,
            'rounding_method' => $this->roundingMethod->value,
        ];
    }

    /**
     * Serializes the document tax summary as formatted human-readable JSON for simulator previews.
     */
    public function toPrettyJson(): string
    {
        $encoded = json_encode($this->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);

        return is_string($encoded) ? $encoded : '{}';
    }
}
