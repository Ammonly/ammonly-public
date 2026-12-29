<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\CalculationBasis;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\MarginProcedure;
use App\Modules\Workspace\Accounting\Invoices\Domain\ValueObject\InvoiceLineCalculationInput;
use App\Modules\Workspace\Accounting\Invoices\Domain\ValueObject\InvoiceTaxSummaryResult;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Exact decimal tax, mixed/pure margin (PMarzy), OSS, foreign-currency VAT, and ROZ settlement calculator.
 *
 * Uses Brick\Math\BigDecimal (HALF_UP, zero float drift) across all statutory FA(3) P_13/P_14 buckets.
 */
final readonly class InvoiceTaxSummaryCalculator
{
    private const string MPP_THRESHOLD_PLN = '15000.00';
    private const string STATUTORY_KSEF_TAX_CURRENCY = 'PLN';
    private const string ZERO_AMOUNT = '0.00';

    /**
     * @param list<InvoiceLineCalculationInput>   $lines
     * @param array<string, array<string, mixed>> $deductedAdvanceBuckets
     */
    public function calculate(
        array $lines,
        string $currency = self::STATUTORY_KSEF_TAX_CURRENCY,
        string $exchangeRate = '1.000000',
        MarginProcedure $marginProcedure = MarginProcedure::None,
        string $advanceDeductedGross = self::ZERO_AMOUNT,
        array $deductedAdvanceBuckets = [],
    ): InvoiceTaxSummaryResult {
        $rateScale = BigDecimal::of($exchangeRate !== '' ? $exchangeRate : '1.000000');
        if ($rateScale->isLessThanOrEqualTo(BigDecimal::zero())) {
            $rateScale = BigDecimal::one();
        }
        $isForeignCurrency = strtoupper(trim($currency)) !== self::STATUTORY_KSEF_TAX_CURRENCY;

        [$calculatedLines, $buckets] = [[], []];
        $discountSum = $marginGrossSum = $marginNetSum = $marginTaxSum = BigDecimal::zero();
        $hasAnnex15Item = $hasAnyMarginLine = false;

        foreach ($lines as $index => $line) {
            $hasAnnex15Item = $hasAnnex15Item || $line->isMppAnnex15;
            $treatAsMargin = $line->isMarginLine
                || ($marginProcedure->isMarginActive() && !$this->hasExplicitNonMarginOverride($line));
            $computed = $this->computeLine($line, $index + 1, $treatAsMargin);
            $calculatedLines[] = $computed;

            $sign = $line->isBeforeCorrection ? -1 : 1;
            $discountSum = $discountSum->plus(BigDecimal::of($computed['discount_amount'])->multipliedBy($sign));
            if ($treatAsMargin) {
                $hasAnyMarginLine = true;
                $marginGrossSum = $marginGrossSum->plus(BigDecimal::of($computed['gross_amount'])->multipliedBy($sign));
                $marginNetSum = $marginNetSum->plus(BigDecimal::of($computed['net_amount'])->multipliedBy($sign));
                $marginTaxSum = $marginTaxSum->plus(BigDecimal::of($computed['tax_amount'])->multipliedBy($sign));
                continue;
            }

            $bucketKey = $line->ossVatRate !== null ? 'oss' : Fa3TaxCodeNormalizer::toBucketGroup($line->taxCode);
            $rateStr = BigDecimal::of($line->taxPercent)->toScale(2, RoundingMode::HalfUp)->__toString();
            $subKey = $bucketKey . '|' . $rateStr . '|' . $line->basis->value;
            $cur = $buckets[$subKey] ?? [
                'bucket_key' => $bucketKey, 'net' => BigDecimal::zero(), 'gross' => BigDecimal::zero(),
                'rate' => BigDecimal::of($line->taxPercent), 'basis' => $line->basis,
            ];
            $cur['net'] = $cur['net']->plus(BigDecimal::of($computed['net_amount'])->multipliedBy($sign));
            $cur['gross'] = $cur['gross']->plus(BigDecimal::of($computed['gross_amount'])->multipliedBy($sign));
            $buckets[$subKey] = $cur;
        }

        return $this->finalizeSummary($calculatedLines, $buckets, [
            'discount_sum' => $discountSum, 'margin_gross_sum' => $marginGrossSum,
            'margin_net_sum' => $marginNetSum, 'margin_tax_sum' => $marginTaxSum,
            'has_margin_line' => $hasAnyMarginLine, 'is_foreign' => $isForeignCurrency,
            'rate_scale' => $rateScale, 'advance_deducted' => $advanceDeductedGross,
            'advance_buckets' => $deductedAdvanceBuckets, 'has_annex15' => $hasAnnex15Item,
        ]);
    }

    private function hasExplicitNonMarginOverride(InvoiceLineCalculationInput $line): bool
    {
        return !$line->isMarginLine
            && BigDecimal::of($line->purchaseCost)->isZero()
            && $line->ossVatRate !== null;
    }

    /** @return array<string, mixed> */
    private function computeLine(InvoiceLineCalculationInput $line, int $lineNumber, bool $treatAsMargin): array
    {
        [$qty, $price] = [BigDecimal::of($line->quantity), BigDecimal::of($line->unitPrice)];
        [$discPct, $hundred, $rate] = [
            BigDecimal::of($line->discountPercent), BigDecimal::of('100'), BigDecimal::of($line->taxPercent),
        ];
        $rawBase = $qty->multipliedBy($price);
        $discountAmount = $discPct->isZero()
            ? BigDecimal::zero()
            : $rawBase->multipliedBy($discPct)->dividedBy($hundred, 2, RoundingMode::HalfUp);
        $afterDiscount = $rawBase->minus($discountAmount)->toScale(2, RoundingMode::HalfUp);

        if ($treatAsMargin) {
            return $this->buildMarginLine($line, $lineNumber, $qty, $discountAmount, $afterDiscount, $rate, $hundred);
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

        $taxCodeOut = $line->ossVatRate !== null
            ? $line->taxCode
            : Fa3TaxCodeNormalizer::toFa3RateCode($line->taxCode);

        return $this->formatLineOutput($line, $lineNumber, [
            'basis' => $line->basis->value, 'qty' => $qty, 'unit_net' => $unitNet, 'unit_gross' => $unitGross,
            'disc_pct' => $discPct, 'disc_amt' => $discountAmount, 'net' => $net, 'tax_code' => $taxCodeOut,
            'rate' => $rate, 'tax' => $tax, 'gross' => $gross, 'is_margin' => false, 'margin_gross' => null,
        ]);
    }

    /** @return array<string, mixed> */
    private function buildMarginLine(
        InvoiceLineCalculationInput $line,
        int $lineNumber,
        BigDecimal $qty,
        BigDecimal $discountAmount,
        BigDecimal $grossSaleValue,
        BigDecimal $rate,
        BigDecimal $hundred,
    ): array {
        $totalPurchaseCost = $qty->abs()->multipliedBy(BigDecimal::of($line->purchaseCost))
            ->toScale(2, RoundingMode::HalfUp);
        $marginGross = $grossSaleValue->minus($totalPurchaseCost);
        $taxableMarginGross = $marginGross->isNegative() ? BigDecimal::zero() : $marginGross;
        $internalTax = $rate->isZero()
            ? BigDecimal::zero()
            : $taxableMarginGross->multipliedBy($rate)->dividedBy($hundred->plus($rate), 2, RoundingMode::HalfUp);
        $netAmount = $grossSaleValue->minus($internalTax)->toScale(2, RoundingMode::HalfUp);
        $unitPriceScaled = BigDecimal::of($line->unitPrice)->toScale(4, RoundingMode::HalfUp);

        return $this->formatLineOutput($line, $lineNumber, [
            'basis' => CalculationBasis::Gross->value, 'qty' => $qty, 'unit_net' => $unitPriceScaled,
            'unit_gross' => $unitPriceScaled, 'disc_pct' => BigDecimal::of($line->discountPercent),
            'disc_amt' => $discountAmount, 'net' => $netAmount, 'tax_code' => $line->taxCode, 'rate' => $rate,
            'tax' => $internalTax, 'gross' => $grossSaleValue, 'is_margin' => true,
            'margin_gross' => $marginGross->toScale(2, RoundingMode::HalfUp)->__toString(),
        ]);
    }

    /**
     * @param array<string, mixed> $vals
     * @return array<string, mixed>
     */
    private function formatLineOutput(InvoiceLineCalculationInput $line, int $lineNumber, array $vals): array
    {
        $out = [
            'line_number' => $lineNumber,
            'item_name' => $line->itemName,
            'unit' => $line->unit,
            'quantity' => $vals['qty']->toScale(4, RoundingMode::HalfUp)->__toString(),
            'calculation_basis' => (string) $vals['basis'],
            'unit_price' => $vals['unit_net']->__toString(),
            'unit_price_gross' => $vals['unit_gross']->__toString(),
            'discount_percent' => $vals['disc_pct']->toScale(2, RoundingMode::HalfUp)->__toString(),
            'discount_amount' => $vals['disc_amt']->toScale(2, RoundingMode::HalfUp)->__toString(),
            'net_amount' => $vals['net']->toScale(2, RoundingMode::HalfUp)->__toString(),
            'tax_code' => (string) $vals['tax_code'],
            'tax_percent' => $vals['rate']->toScale(2, RoundingMode::HalfUp)->__toString(),
            'tax_amount' => $vals['tax']->toScale(2, RoundingMode::HalfUp)->__toString(),
            'gross_amount' => $vals['gross']->toScale(2, RoundingMode::HalfUp)->__toString(),
            'purchase_cost' => BigDecimal::of($line->purchaseCost)->toScale(2, RoundingMode::HalfUp)->__toString(),
            'is_before_correction' => $line->isBeforeCorrection,
            'is_mpp_annex15' => $line->isMppAnnex15,
            'is_margin_line' => (bool) $vals['is_margin'],
            'pkwiu' => $line->pkwiu, 'gtu_code' => $line->gtuCode, 'sku' => $line->sku,
            'cn_code' => $line->cnCode, 'pkob' => $line->pkob, 'gtin_ean' => $line->gtinEan,
            'procedure_code' => $line->procedureCode, 'oss_vat_rate' => $line->ossVatRate,
            'supply_date_p6a' => $line->supplyDateP6a, 'excise_amount' => $line->exciseAmount,
            'line_uuid' => $line->lineUuid, 'unique_line_uuid' => $line->lineUuid,
        ];
        if ($vals['margin_gross'] !== null) {
            $out['margin_gross'] = $vals['margin_gross'];
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>>          $calculatedLines
     * @param array<string, array<string, mixed>> $buckets
     * @param array<string, mixed>                $meta
     */
    private function finalizeSummary(array $calculatedLines, array $buckets, array $meta): InvoiceTaxSummaryResult
    {
        /** @var BigDecimal $discountSum */
        $discountSum = $meta['discount_sum'];
        /** @var BigDecimal $rateScale */
        $rateScale = $meta['rate_scale'];
        $fa3Nodes = [];

        [$subtotalNet, $taxTotal, $taxTotalPln, $grandGross, $rateBucketsOut] = $this->aggregateBuckets(
            $buckets,
            BigDecimal::of('100'),
            $rateScale,
            (bool) $meta['is_foreign'],
            is_array($meta['advance_buckets'] ?? null) ? $meta['advance_buckets'] : [],
            $fa3Nodes
        );

        if ((bool) $meta['has_margin_line']) {
            /** @var BigDecimal $mGross */
            $mGross = $meta['margin_gross_sum'];
            /** @var BigDecimal $mNet */
            $mNet = $meta['margin_net_sum'];
            /** @var BigDecimal $mTax */
            $mTax = $meta['margin_tax_sum'];
            $subtotalNet = $subtotalNet->plus($mNet);
            $taxTotal = $taxTotal->plus($mTax);
            $taxTotalPln = $taxTotalPln->plus($mTax->multipliedBy($rateScale)->toScale(2, RoundingMode::HalfUp));
            $grandGross = $grandGross->plus($mGross->toScale(2, RoundingMode::HalfUp));
            $fa3Nodes['gross_margin_total'] = $mGross->toScale(2, RoundingMode::HalfUp)->__toString();
        }

        $hasBucketDeductions = is_array($meta['advance_buckets'] ?? null) && $meta['advance_buckets'] !== [];
        $rawDeducted = trim((string) $meta['advance_deducted']);
        $safeDeducted = $rawDeducted !== '' ? $rawDeducted : self::ZERO_AMOUNT;
        $deducted = $hasBucketDeductions
            ? BigDecimal::zero()->toScale(2)
            : BigDecimal::of($safeDeducted)->toScale(2, RoundingMode::HalfUp);
        $payableGross = $grandGross->minus($deducted)->toScale(2, RoundingMode::HalfUp);
        $grossInPln = $grandGross->multipliedBy($rateScale)->toScale(2, RoundingMode::HalfUp);
        $requiresMpp = ((bool) $meta['has_annex15'])
            && $grossInPln->isGreaterThan(BigDecimal::of(self::MPP_THRESHOLD_PLN));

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
     * @param array<string, array<string, mixed>> $deductedAdvanceBuckets
     * @param array<string, string>               $fa3Nodes
     * @return array{0:BigDecimal,1:BigDecimal,2:BigDecimal,3:BigDecimal,4:array<string,array<string,string>>}
     */
    private function aggregateBuckets(
        array $buckets,
        BigDecimal $hundred,
        BigDecimal $rateScale,
        bool $isForeignCurrency,
        array $deductedAdvanceBuckets,
        array &$fa3Nodes,
    ): array {
        $subtotalNet = $taxTotal = $taxTotalPln = $grandGross = BigDecimal::zero();
        $merged = [];
        foreach ($buckets as $entry) {
            $k = (string) $entry['bucket_key'];
            [$net, $vat, $gross] = $this->computeBucketTotals($entry, $hundred);
            $vatPln = $vat->multipliedBy($rateScale)->toScale(2, RoundingMode::HalfUp);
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
            $adv = is_array($deductedAdvanceBuckets[$key] ?? null) ? $deductedAdvanceBuckets[$key] : null;
            $net = $adv !== null ? $m['net']->minus(BigDecimal::of((string) ($adv['net'] ?? '0'))) : $m['net'];
            $vat = $adv !== null ? $m['vat']->minus(BigDecimal::of((string) ($adv['vat'] ?? '0'))) : $m['vat'];
            $vatPln = $adv !== null && isset($adv['vat_pln'])
                ? $m['vat_pln']->minus(BigDecimal::of((string) $adv['vat_pln']))
                : $vat->multipliedBy($rateScale)->toScale(2, RoundingMode::HalfUp);
            $gross = $adv !== null ? $m['gross']->minus(BigDecimal::of((string) ($adv['gross'] ?? '0'))) : $m['gross'];

            $subtotalNet = $subtotalNet->plus($net);
            $taxTotal = $taxTotal->plus($vat);
            $taxTotalPln = $taxTotalPln->plus($vatPln);
            $grandGross = $grandGross->plus($gross);
            $out[$key] = [
                'net' => $net->toScale(2, RoundingMode::HalfUp)->__toString(),
                'vat' => $vat->toScale(2, RoundingMode::HalfUp)->__toString(),
                'vat_pln' => $vatPln->toScale(2, RoundingMode::HalfUp)->__toString(),
                'gross' => $gross->toScale(2, RoundingMode::HalfUp)->__toString(),
            ];
            $this->populateFa3BucketNodes($fa3Nodes, $key, $net, $vat, $vatPln, $isForeignCurrency);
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

            return [$gross->minus($vat)->toScale(2, RoundingMode::HalfUp), $vat, $gross];
        }
        $net = $entry['net']->toScale(2, RoundingMode::HalfUp);
        $vat = $rate->isZero()
            ? BigDecimal::zero()->toScale(2)
            : $net->multipliedBy($rate)->dividedBy($hundred, 2, RoundingMode::HalfUp);

        return [$net, $vat, $net->plus($vat)->toScale(2, RoundingMode::HalfUp)];
    }

    /** @param array<string, string> $fa3Nodes */
    private function populateFa3BucketNodes(
        array &$fa3Nodes,
        string $bucketKey,
        BigDecimal $net,
        BigDecimal $vat,
        BigDecimal $vatPln,
        bool $isForeignCurrency,
    ): void {
        $map = [
            '23' => ['net_23', 'vat_23', 'vat_23_pln'], '8' => ['net_8', 'vat_8', 'vat_8_pln'],
            '5' => ['net_5', 'vat_5', 'vat_5_pln'], 'taxi' => ['net_taxi', 'vat_taxi', 'vat_taxi_pln'],
            'oss' => ['net_foreign', 'vat_foreign', null], '0_kr' => ['net_0_kr', null, null],
            '0_wdt' => ['net_0_wdt', null, null], '0_ex' => ['net_0_ex', null, null],
            'zw' => ['net_exempt', null, null], 'np_i' => ['net_np_i', null, null],
            'np_ii' => ['net_np_ii', null, null], 'oo' => ['net_oo', null, null],
        ];
        if (!isset($map[$bucketKey])) {
            return;
        }
        [$netNode, $vatNode, $vatPlnNode] = $map[$bucketKey];
        $fa3Nodes[$netNode] = $net->toScale(2, RoundingMode::HalfUp)->__toString();
        if ($vatNode !== null) {
            $fa3Nodes[$vatNode] = $vat->toScale(2, RoundingMode::HalfUp)->__toString();
        }
        if ($isForeignCurrency && $vatPlnNode !== null) {
            $fa3Nodes[$vatPlnNode] = $vatPln->toScale(2, RoundingMode::HalfUp)->__toString();
        }
    }
}
