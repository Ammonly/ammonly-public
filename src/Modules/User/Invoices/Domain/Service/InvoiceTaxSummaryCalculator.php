<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\User\Invoices\Domain\Enum\CalculationBasis;
use App\Modules\User\Invoices\Domain\Enum\MarginProcedure;
use App\Modules\User\Invoices\Domain\ValueObject\InvoiceLineCalculationInput;
use App\Modules\User\Invoices\Domain\ValueObject\InvoiceTaxSummaryResult;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Exact decimal tax, margin (PMarzy), NBP foreign-currency VAT, and advance settlement calculator.
 *
 * Strictly adheres to KSeF FA(3) rounding rules using Brick\Math\BigDecimal (HALF_UP, zero float drift)
 * and resolves all VAT rates dynamically from line inputs without hardcoded multipliers.
 */
final readonly class InvoiceTaxSummaryCalculator
{
    private const string MPP_THRESHOLD_PLN = '15000.00';

    /**
     * Calculates line totals, FA(3) P_13/P_14 rate buckets, PLN VAT equivalents, and MPP obligation.
     *
     * @param list<InvoiceLineCalculationInput> $lines
     */
    public function calculate(
        array $lines,
        string $currency = 'PLN',
        string $exchangeRate = '1.000000',
        MarginProcedure $marginProcedure = MarginProcedure::None,
        string $advanceDeductedGross = '0.00',
    ): InvoiceTaxSummaryResult {
        $rateScale = BigDecimal::of($exchangeRate !== '' ? $exchangeRate : '1.000000');
        if ($rateScale->isLessThanOrEqualTo(BigDecimal::zero())) {
            $rateScale = BigDecimal::one();
        }
        $isForeignCurrency = strtoupper(trim($currency)) !== 'PLN';

        $calculatedLines = [];
        $buckets = [];
        $discountSum = BigDecimal::zero();
        $marginGrossSum = BigDecimal::zero();
        $hasAnnex15Item = false;

        foreach ($lines as $index => $line) {
            if ($line->isMppAnnex15) {
                $hasAnnex15Item = true;
            }
            $computed = $this->computeLine($line, $index + 1, $marginProcedure);
            $calculatedLines[] = $computed;

            $sign = $line->isBeforeCorrection ? -1 : 1;
            $discountSum = $discountSum->plus(BigDecimal::of($computed['discount_amount'])->multipliedBy($sign));

            if ($marginProcedure->isMarginActive()) {
                $marginGrossSum = $marginGrossSum->plus(BigDecimal::of($computed['gross_amount'])->multipliedBy($sign));
                continue;
            }

            $bucketKey = $this->resolveBucketGroup($line->taxCode);
            $rateStr = BigDecimal::of($line->taxPercent)->toScale(2, RoundingMode::HalfUp)->__toString();
            $subKey = $bucketKey . '|' . $rateStr . '|' . $line->basis->value;
            $current = $buckets[$subKey] ?? [
                'bucket_key' => $bucketKey,
                'net' => BigDecimal::zero(),
                'gross' => BigDecimal::zero(),
                'rate' => BigDecimal::of($line->taxPercent),
                'basis' => $line->basis,
            ];
            $current['net'] = $current['net']->plus(BigDecimal::of($computed['net_amount'])->multipliedBy($sign));
            $current['gross'] = $current['gross']->plus(BigDecimal::of($computed['gross_amount'])->multipliedBy($sign));
            $buckets[$subKey] = $current;
        }

        return $this->finalizeSummary(
            $calculatedLines,
            $buckets,
            [
                'discount_sum' => $discountSum,
                'margin_gross_sum' => $marginGrossSum,
                'margin_procedure' => $marginProcedure,
                'is_foreign' => $isForeignCurrency,
                'rate_scale' => $rateScale,
                'advance_deducted' => $advanceDeductedGross,
                'has_annex15' => $hasAnnex15Item,
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function computeLine(
        InvoiceLineCalculationInput $line,
        int $lineNumber,
        MarginProcedure $marginProcedure,
    ): array {
        $qty = BigDecimal::of($line->quantity);
        $price = BigDecimal::of($line->unitPrice);
        $discPct = BigDecimal::of($line->discountPercent);
        $hundred = BigDecimal::of('100');
        $rate = BigDecimal::of($line->taxPercent);

        $rawBase = $qty->multipliedBy($price);
        $discountAmount = $discPct->isZero()
            ? BigDecimal::zero()
            : $rawBase->multipliedBy($discPct)->dividedBy($hundred, 2, RoundingMode::HalfUp);
        $afterDiscount = $rawBase->minus($discountAmount)->toScale(2, RoundingMode::HalfUp);

        if ($marginProcedure->isMarginActive()) {
            return $this->buildMarginLine($line, $lineNumber, $discountAmount, $afterDiscount, $rate, $hundred);
        }

        if ($line->basis === CalculationBasis::Gross) {
            $gross = $afterDiscount;
            $divisor = $hundred->plus($rate);
            $tax = $rate->isZero()
                ? BigDecimal::zero()
                : $gross->multipliedBy($rate)->dividedBy($divisor, 2, RoundingMode::HalfUp);
            $net = $gross->minus($tax)->toScale(2, RoundingMode::HalfUp);
            $unitNet = $divisor->isZero()
                ? $price
                : $price->multipliedBy($hundred)->dividedBy($divisor, 4, RoundingMode::HalfUp);
            $unitGross = $price->toScale(4, RoundingMode::HalfUp);
        } else {
            $net = $afterDiscount;
            $tax = $rate->isZero()
                ? BigDecimal::zero()
                : $net->multipliedBy($rate)->dividedBy($hundred, 2, RoundingMode::HalfUp);
            $gross = $net->plus($tax)->toScale(2, RoundingMode::HalfUp);
            $unitNet = $price->toScale(4, RoundingMode::HalfUp);
            $unitGross = $price->multipliedBy($hundred->plus($rate))->dividedBy($hundred, 4, RoundingMode::HalfUp);
        }

        return [
            'line_number' => $lineNumber,
            'item_name' => $line->itemName,
            'unit' => $line->unit,
            'quantity' => $qty->toScale(4, RoundingMode::HalfUp)->__toString(),
            'calculation_basis' => $line->basis->value,
            'unit_price' => $unitNet->__toString(),
            'unit_price_gross' => $unitGross->__toString(),
            'discount_percent' => $discPct->toScale(2, RoundingMode::HalfUp)->__toString(),
            'discount_amount' => $discountAmount->toScale(2, RoundingMode::HalfUp)->__toString(),
            'net_amount' => $net->__toString(),
            'tax_code' => $line->taxCode,
            'tax_percent' => $rate->toScale(2, RoundingMode::HalfUp)->__toString(),
            'tax_amount' => $tax->__toString(),
            'gross_amount' => $gross->__toString(),
            'purchase_cost' => BigDecimal::of($line->purchaseCost)->toScale(2, RoundingMode::HalfUp)->__toString(),
            'is_before_correction' => $line->isBeforeCorrection,
            'pkwiu' => $line->pkwiu,
            'gtu_code' => $line->gtuCode,
            'sku' => $line->sku,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMarginLine(
        InvoiceLineCalculationInput $line,
        int $lineNumber,
        BigDecimal $discountAmount,
        BigDecimal $grossSaleValue,
        BigDecimal $rate,
        BigDecimal $hundred,
    ): array {
        $cost = BigDecimal::of($line->purchaseCost)->toScale(2, RoundingMode::HalfUp);
        $marginGross = $grossSaleValue->minus($cost);
        $taxableMarginGross = $marginGross->isNegative() ? BigDecimal::zero() : $marginGross;
        $divisor = $hundred->plus($rate);
        $internalTax = $rate->isZero()
            ? BigDecimal::zero()
            : $taxableMarginGross->multipliedBy($rate)->dividedBy($divisor, 2, RoundingMode::HalfUp);
        $netAmount = $grossSaleValue->minus($internalTax)->toScale(2, RoundingMode::HalfUp);

        $discPctScaled = BigDecimal::of($line->discountPercent)->toScale(2, RoundingMode::HalfUp)->__toString();

        return [
            'line_number' => $lineNumber,
            'item_name' => $line->itemName,
            'unit' => $line->unit,
            'quantity' => BigDecimal::of($line->quantity)->toScale(4, RoundingMode::HalfUp)->__toString(),
            'calculation_basis' => CalculationBasis::Gross->value,
            'unit_price' => BigDecimal::of($line->unitPrice)->toScale(4, RoundingMode::HalfUp)->__toString(),
            'unit_price_gross' => BigDecimal::of($line->unitPrice)->toScale(4, RoundingMode::HalfUp)->__toString(),
            'discount_percent' => $discPctScaled,
            'discount_amount' => $discountAmount->toScale(2, RoundingMode::HalfUp)->__toString(),
            'net_amount' => $netAmount->__toString(),
            'tax_code' => $line->taxCode,
            'tax_percent' => $rate->toScale(2, RoundingMode::HalfUp)->__toString(),
            'tax_amount' => $internalTax->__toString(),
            'gross_amount' => $grossSaleValue->__toString(),
            'purchase_cost' => $cost->__toString(),
            'margin_gross' => $marginGross->toScale(2, RoundingMode::HalfUp)->__toString(),
            'is_before_correction' => $line->isBeforeCorrection,
            'pkwiu' => $line->pkwiu,
            'gtu_code' => $line->gtuCode,
            'sku' => $line->sku,
        ];
    }

    /**
     * @param list<array<string, mixed>>   $calculatedLines
     * @param array<string, array<string, mixed>> $buckets
     * @param array<string, mixed>         $meta
     */
    private function finalizeSummary(array $calculatedLines, array $buckets, array $meta): InvoiceTaxSummaryResult
    {
        /** @var BigDecimal $discountSum */
        $discountSum = $meta['discount_sum'];
        /** @var BigDecimal $marginGrossSum */
        $marginGrossSum = $meta['margin_gross_sum'];
        /** @var MarginProcedure $marginProcedure */
        $marginProcedure = $meta['margin_procedure'];
        $isForeignCurrency = (bool) $meta['is_foreign'];
        /** @var BigDecimal $rateScale */
        $rateScale = $meta['rate_scale'];
        $advanceDeductedGross = (string) $meta['advance_deducted'];
        $hasAnnex15Item = (bool) $meta['has_annex15'];
        $subtotalNet = $taxTotal = BigDecimal::zero();
        $rateBucketsOut = [];
        $fa3Nodes = [];
        $hundred = BigDecimal::of('100');

        if ($marginProcedure->isMarginActive()) {
            foreach ($calculatedLines as $row) {
                $sign = !empty($row['is_before_correction']) ? -1 : 1;
                $subtotalNet = $subtotalNet->plus(BigDecimal::of((string) $row['net_amount'])->multipliedBy($sign));
                $taxTotal = $taxTotal->plus(BigDecimal::of((string) $row['tax_amount'])->multipliedBy($sign));
            }
            $grandGross = $marginGrossSum->toScale(2, RoundingMode::HalfUp);
            $taxTotalPln = $taxTotal->multipliedBy($rateScale)->toScale(2, RoundingMode::HalfUp);
            $fa3Nodes['gross_margin_total'] = $grandGross->__toString();
        } else {
            [$subtotalNet, $taxTotal, $taxTotalPln, $grandGross, $rateBucketsOut] = $this->aggregateBuckets(
                $buckets,
                $hundred,
                $rateScale,
                $isForeignCurrency,
                $fa3Nodes
            );
        }

        $deducted = BigDecimal::of($advanceDeductedGross !== '' ? $advanceDeductedGross : '0.00')
            ->toScale(2, RoundingMode::HalfUp);
        $payableGross = $grandGross->minus($deducted)->toScale(2, RoundingMode::HalfUp);
        $grossInPln = $grandGross->multipliedBy($rateScale)->toScale(2, RoundingMode::HalfUp);
        $requiresMpp = $hasAnnex15Item
            && $grossInPln->isGreaterThanOrEqualTo(BigDecimal::of(self::MPP_THRESHOLD_PLN));

        return new InvoiceTaxSummaryResult(
            subtotalNet: $subtotalNet->toScale(2, RoundingMode::HalfUp)->__toString(),
            discountTotal: $discountSum->toScale(2, RoundingMode::HalfUp)->__toString(),
            taxTotal: $taxTotal->toScale(2, RoundingMode::HalfUp)->__toString(),
            taxTotalPln: $taxTotalPln->toScale(2, RoundingMode::HalfUp)->__toString(),
            grandTotalGross: $grandGross->toScale(2, RoundingMode::HalfUp)->__toString(),
            payableAfterAdvancesGross: $payableGross->__toString(),
            requiresSplitPaymentMpp: $requiresMpp,
            calculatedLines: $calculatedLines,
            rateBuckets: $rateBucketsOut,
            fa3SummaryNodes: $fa3Nodes,
        );
    }

    /**
     * @param array<string, array<string, mixed>> $buckets
     * @param array<string, string>               $fa3Nodes
     * @return array{0:BigDecimal,1:BigDecimal,2:BigDecimal,3:BigDecimal,4:array<string,array<string,string>>}
     */
    private function aggregateBuckets(
        array $buckets,
        BigDecimal $hundred,
        BigDecimal $rateScale,
        bool $isForeignCurrency,
        array &$fa3Nodes
    ): array {
        $subtotalNet = $taxTotal = $taxTotalPln = $grandGross = BigDecimal::zero();
        $merged = [];
        foreach ($buckets as $entry) {
            $k = (string) $entry['bucket_key'];
            [$net, $vat, $gross] = $this->computeBucketTotals($entry, $hundred);
            $vatPln = $vat->multipliedBy($rateScale)->toScale(2, RoundingMode::HalfUp);
            $subtotalNet = $subtotalNet->plus($net);
            $taxTotal = $taxTotal->plus($vat);
            $taxTotalPln = $taxTotalPln->plus($vatPln);
            $grandGross = $grandGross->plus($gross);
            $p = $merged[$k] ?? [
                'net' => BigDecimal::zero(), 'vat' => BigDecimal::zero(),
                'vat_pln' => BigDecimal::zero(), 'gross' => BigDecimal::zero(),
            ];
            $merged[$k] = [
                'net' => $p['net']->plus($net), 'vat' => $p['vat']->plus($vat),
                'vat_pln' => $p['vat_pln']->plus($vatPln), 'gross' => $p['gross']->plus($gross),
            ];
        }
        $out = [];
        foreach ($merged as $rawKey => $m) {
            $key = (string) $rawKey;
            $out[$key] = [
                'net' => $m['net']->toScale(2, RoundingMode::HalfUp)->__toString(),
                'vat' => $m['vat']->toScale(2, RoundingMode::HalfUp)->__toString(),
                'vat_pln' => $m['vat_pln']->toScale(2, RoundingMode::HalfUp)->__toString(),
                'gross' => $m['gross']->toScale(2, RoundingMode::HalfUp)->__toString(),
            ];
            $this->populateFa3BucketNodes($fa3Nodes, $key, $m['net'], $m['vat'], $m['vat_pln'], $isForeignCurrency);
        }

        return [$subtotalNet, $taxTotal, $taxTotalPln, $grandGross, $out];
    }

    /**
     * @param array{net: BigDecimal, gross: BigDecimal, rate: BigDecimal, basis: CalculationBasis} $entry
     * @return array{0: BigDecimal, 1: BigDecimal, 2: BigDecimal}
     */
    private function computeBucketTotals(array $entry, BigDecimal $hundred): array
    {
        $rate = $entry['rate'];
        if ($entry['basis'] === CalculationBasis::Gross) {
            $gross = $entry['gross']->toScale(2, RoundingMode::HalfUp);
            $vat = $rate->isZero()
                ? BigDecimal::zero()->toScale(2)
                : $gross->multipliedBy($rate)->dividedBy($hundred->plus($rate), 2, RoundingMode::HalfUp);
            $net = $gross->minus($vat)->toScale(2, RoundingMode::HalfUp);

            return [$net, $vat, $gross];
        }

        $net = $entry['net']->toScale(2, RoundingMode::HalfUp);
        $vat = $rate->isZero()
            ? BigDecimal::zero()->toScale(2)
            : $net->multipliedBy($rate)->dividedBy($hundred, 2, RoundingMode::HalfUp);
        $gross = $net->plus($vat)->toScale(2, RoundingMode::HalfUp);

        return [$net, $vat, $gross];
    }

    /**
     * @param array<string, string> $fa3Nodes
     */
    private function populateFa3BucketNodes(
        array &$fa3Nodes,
        string $bucketKey,
        BigDecimal $net,
        BigDecimal $vat,
        BigDecimal $vatPln,
        bool $isForeignCurrency,
    ): void {
        $map = [
            '23' => ['net_23', 'vat_23', 'vat_23_pln'],
            '8' => ['net_8', 'vat_8', 'vat_8_pln'],
            '5' => ['net_5', 'vat_5', 'vat_5_pln'],
            'taxi' => ['net_taxi', 'vat_taxi', 'vat_taxi_pln'],
            '0_kr' => ['net_0_kr', null, null],
            '0_wdt' => ['net_0_wdt', null, null],
            '0_ex' => ['net_0_ex', null, null],
            'zw' => ['net_exempt', null, null],
            'np_i' => ['net_np_i', null, null],
            'np_ii' => ['net_np_ii', null, null],
            'oo' => ['net_oo', null, null],
        ];
        if (!isset($map[$bucketKey])) {
            return;
        }
        [$netNode, $vatNode, $vatPlnNode] = $map[$bucketKey];
        $fa3Nodes[$netNode] = $net->__toString();
        if ($vatNode !== null) {
            $fa3Nodes[$vatNode] = $vat->__toString();
        }
        if ($isForeignCurrency && $vatPlnNode !== null) {
            $fa3Nodes[$vatPlnNode] = $vatPln->__toString();
        }
    }

    private function resolveBucketGroup(string $taxCode): string
    {
        return match (strtoupper(trim($taxCode))) {
            '23', '22' => '23',
            '8', '7' => '8',
            '5' => '5',
            '4', '3' => 'taxi',
            '0 WDT' => '0_wdt',
            '0 EX' => '0_ex',
            'ZW' => 'zw',
            'NP I' => 'np_i',
            'NP II' => 'np_ii',
            'OO' => 'oo',
            default => '0_kr',
        };
    }
}
