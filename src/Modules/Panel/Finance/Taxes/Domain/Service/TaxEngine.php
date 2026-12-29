<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Finance\Taxes\Domain\Model\TaxRate;
use App\Modules\Panel\Finance\Taxes\Domain\Service\Calculator\ExclusiveVatCalculator;
use App\Modules\Panel\Finance\Taxes\Domain\Service\Calculator\InclusiveVatCalculator;
use App\Modules\Panel\Finance\Taxes\Domain\Service\Calculator\MarginVatCalculator;
use App\Modules\Panel\Finance\Taxes\Domain\Service\Calculator\TaxCalculatorInterface;
use App\Modules\Panel\Finance\Taxes\Domain\Service\Calculator\WithholdingTaxCalculator;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\DocumentTaxSummary;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\LineTaxResult;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\RoundingMethod;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\RoundingStrategy;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\TaxStatus;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\TaxCalculationMode;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\TaxSummaryEntry;

/**
 * Domain Service orchestrating tax calculations for line items and full multi-level documents.
 */
final class TaxEngine
{
    private ExclusiveVatCalculator $exclusiveCalc;
    private InclusiveVatCalculator $inclusiveCalc;
    private MarginVatCalculator $marginCalc;
    private WithholdingTaxCalculator $whtCalc;

    /**
     * TaxEngine constructor.
     */
    public function __construct(
        ?ExclusiveVatCalculator $exclusiveCalc = null,
        ?InclusiveVatCalculator $inclusiveCalc = null,
        ?MarginVatCalculator $marginCalc = null,
        ?WithholdingTaxCalculator $whtCalc = null,
    ) {
        $this->exclusiveCalc = $exclusiveCalc ?? new ExclusiveVatCalculator();
        $this->inclusiveCalc = $inclusiveCalc ?? new InclusiveVatCalculator();
        $this->marginCalc = $marginCalc ?? new MarginVatCalculator();
        $this->whtCalc = $whtCalc ?? new WithholdingTaxCalculator();
    }

    /**
     * Calculate tax for a single line item.
     */
    public function calculateLineItem(
        float $unitPrice,
        float $quantity,
        float $discountAmount,
        TaxRate $taxRate,
        RoundingMethod $roundingMethod = RoundingMethod::HALF_UP,
        ?float $costPrice = null,
    ): LineTaxResult {
        $calculator = $this->resolveCalculator($taxRate->calculationMode);

        return $calculator->calculate(
            $unitPrice,
            $quantity,
            $discountAmount,
            $taxRate,
            $roundingMethod,
            $costPrice
        );
    }

    /**
     * Calculate taxes for an entire document with lines, charges, global discount, and deposits.
     *
     * @param array<int, array{
     *     unit_price: float,
     *     quantity: float,
     *     discount: float,
     *     tax_rate: TaxRate,
     *     cost_price?: float|null
     * }> $items
     * @param float $globalDiscount Global document discount to distribute pro-rata
     * @param float $shippingNet Shipping cost net base
     * @param TaxRate|null $shippingTaxRate Optional dedicated tax rate for shipping
     * @param float $returnableDeposits Total returnable deposits (VAT exempt, added to payment due)
     * @param RoundingStrategy $strategy Rounding strategy (LINE_LEVEL vs HEADER_LEVEL)
     * @param RoundingMethod $method Rounding method (HALF_UP vs HALF_EVEN)
     * @return DocumentTaxSummary
     */
    public function calculateDocument(
        array $items,
        float $globalDiscount = 0.0,
        float $shippingNet = 0.0,
        ?TaxRate $shippingTaxRate = null,
        float $returnableDeposits = 0.0,
        RoundingStrategy $strategy = RoundingStrategy::LINE_LEVEL,
        RoundingMethod $method = RoundingMethod::HALF_UP,
    ): DocumentTaxSummary {
        $adjustedItems = $this->applyProRataGlobalDiscount($items, $globalDiscount, $method);
        $lineResults = $this->calculateItemLines($adjustedItems, $method);

        if ($shippingNet > 0.0 && $shippingTaxRate !== null) {
            $lineResults[] = $this->calculateLineItem(
                unitPrice: $shippingNet,
                quantity: 1.0,
                discountAmount: 0.0,
                taxRate: $shippingTaxRate,
                roundingMethod: $method
            );
        }

        $taxBreakdown = $this->buildTaxBreakdown($lineResults, $strategy, $method);

        $totalNet = $method->round(array_sum(array_column($lineResults, 'netAmount')), 2);
        $totalTax = $method->round(array_sum(array_column($taxBreakdown, 'taxAmount')), 2);
        $totalGross = $method->round($totalNet + $totalTax, 2);
        $totalWht = $method->round(array_sum(array_column($lineResults, 'whtAmount')), 2);
        $totalPaymentDue = $method->round($totalGross - $totalWht + $returnableDeposits, 2);

        return new DocumentTaxSummary(
            lineResults: $lineResults,
            taxBreakdown: $taxBreakdown,
            totalNet: $totalNet,
            totalTax: $totalTax,
            totalGross: $totalGross,
            totalWht: $totalWht,
            totalPaymentDue: $totalPaymentDue,
            roundingStrategy: $strategy,
            roundingMethod: $method
        );
    }

    /**
     * Resolve calculator implementation based on calculation mode.
     */
    private function resolveCalculator(TaxCalculationMode $mode): TaxCalculatorInterface
    {
        return match ($mode) {
            TaxCalculationMode::EXCLUSIVE => $this->exclusiveCalc,
            TaxCalculationMode::INCLUSIVE => $this->inclusiveCalc,
            TaxCalculationMode::MARGIN => $this->marginCalc,
            TaxCalculationMode::WHT => $this->whtCalc,
        };
    }

    /**
     * Apply pro-rata global document discount across all line items.
     *
     * @param array<int, array{
     *     unit_price: float,
     *     quantity: float,
     *     discount: float,
     *     tax_rate: TaxRate,
     *     cost_price?: float|null
     * }> $items
     * @return array<int, array{
     *     unit_price: float,
     *     quantity: float,
     *     discount: float,
     *     tax_rate: TaxRate,
     *     cost_price?: float|null
     * }>
     */
    private function applyProRataGlobalDiscount(
        array $items,
        float $globalDiscount,
        RoundingMethod $method,
    ): array {
        if ($globalDiscount <= 0.0 || empty($items)) {
            return $items;
        }

        $rawTotalBase = 0.0;
        foreach ($items as $item) {
            $rawTotalBase += max(0.0, ($item['unit_price'] * $item['quantity']) - ($item['discount'] ?? 0.0));
        }

        if ($rawTotalBase <= 0.0) {
            return $items;
        }

        $result = [];
        foreach ($items as $item) {
            $itemBase = max(0.0, ($item['unit_price'] * $item['quantity']) - ($item['discount'] ?? 0.0));
            $share = $itemBase / $rawTotalBase;
            $allocatedGlobalDiscount = $method->round($globalDiscount * $share, 2);
            $newDiscount = ($item['discount'] ?? 0.0) + $allocatedGlobalDiscount;

            $result[] = [
                'unit_price' => $item['unit_price'],
                'quantity' => $item['quantity'],
                'discount' => $newDiscount,
                'tax_rate' => $item['tax_rate'],
                'cost_price' => $item['cost_price'] ?? null,
            ];
        }

        return $result;
    }

    /**
     * Calculate line results for all adjusted items.
     *
     * @param array<int, array{
     *     unit_price: float,
     *     quantity: float,
     *     discount: float,
     *     tax_rate: TaxRate,
     *     cost_price?: float|null
     * }> $items
     * @return LineTaxResult[]
     */
    private function calculateItemLines(array $items, RoundingMethod $method): array
    {
        $lines = [];
        foreach ($items as $item) {
            $lines[] = $this->calculateLineItem(
                unitPrice: $item['unit_price'],
                quantity: $item['quantity'],
                discountAmount: $item['discount'] ?? 0.0,
                taxRate: $item['tax_rate'],
                roundingMethod: $method,
                costPrice: $item['cost_price'] ?? null
            );
        }

        return $lines;
    }

    /**
     * Build aggregated tax breakdown summary per tax code.
     *
     * @param LineTaxResult[] $lines
     * @return TaxSummaryEntry[]
     */
    private function buildTaxBreakdown(
        array $lines,
        RoundingStrategy $strategy,
        RoundingMethod $method,
    ): array {
        /** @var array<string, array{
         *     tax_code: string,
         *     tax_name: string,
         *     rate_percent: float,
         *     tax_status: \App\Modules\Panel\Finance\Taxes\Domain\ValueObject\TaxStatus,
         *     net_base: float,
         *     tax_amount: float,
         *     gross_amount: float,
         *     legal_clause: ?string
         * }> $groups */
        $groups = [];

        foreach ($lines as $line) {
            $code = $line->taxCode;
            $expectedStandardTax = $method->round($line->netAmount * ($line->ratePercent / 100.0), 2);
            $isStandardLine = $line->taxStatus === TaxStatus::STANDARD
                && $line->taxAmount >= 0.0
                && abs($line->taxAmount - $expectedStandardTax) <= 0.02;

            if (!isset($groups[$code])) {
                $groups[$code] = [
                    'tax_code' => $line->taxCode,
                    'tax_name' => $line->taxName,
                    'rate_percent' => $line->ratePercent,
                    'tax_status' => $line->taxStatus,
                    'net_base' => 0.0,
                    'tax_amount' => 0.0,
                    'gross_amount' => 0.0,
                    'legal_clause' => $line->legalClause,
                    'is_standard_vat' => $isStandardLine,
                ];
            } else {
                $groups[$code]['is_standard_vat'] = $groups[$code]['is_standard_vat'] && $isStandardLine;
            }

            $groups[$code]['net_base'] += $line->netAmount;
            $groups[$code]['tax_amount'] += $line->taxAmount;
            $groups[$code]['gross_amount'] += $line->grossAmount;
        }

        $breakdown = [];
        foreach ($groups as $group) {
            $net = $method->round($group['net_base'], 2);
            $canHeaderRecompute = $strategy === RoundingStrategy::HEADER_LEVEL
                && $group['tax_status'] === TaxStatus::STANDARD
                && $group['is_standard_vat']
                && $group['rate_percent'] > 0.0;
            $tax = $canHeaderRecompute
                ? $method->round($net * ($group['rate_percent'] / 100.0), 2)
                : $method->round($group['tax_amount'], 2);
            $gross = $method->round($net + $tax, 2);

            $breakdown[] = new TaxSummaryEntry(
                taxCode: $group['tax_code'],
                taxName: $group['tax_name'],
                ratePercent: $group['rate_percent'],
                taxStatus: $group['tax_status'],
                netBase: $net,
                taxAmount: $tax,
                grossAmount: $gross,
                legalClause: $group['legal_clause']
            );
        }

        return $breakdown;
    }
}
