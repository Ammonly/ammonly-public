<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\CalculationBasis;
use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use App\Modules\Workspace\Accounting\Invoices\Domain\ValueObject\InvoiceLineCalculationInput;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Proportionally allocates advance invoice (`ZAL`) payments across multi-rate order VAT buckets
 * (Art. 106f ust. 1 pkt 3) and aggregates prior advance buckets for `ROZ` settlements (Art. 106f ust. 3 & 4).
 */
final readonly class AdvanceOrderAllocationCalculator
{
    public function __construct(
        private InvoiceTaxSummaryCalculator $calculator = new InvoiceTaxSummaryCalculator(),
    ) {
    }

    /**
     * Normalizes raw order/proforma lines into calculation inputs without double-discounting gross amounts.
     *
     * @param list<array<string, mixed>> $sourceLines
     * @return list<InvoiceLineCalculationInput>
     */
    public function buildNormalizedOrderInputs(array $sourceLines, CalculationBasis $basis): array
    {
        $inputs = [];
        foreach ($sourceLines as $row) {
            if ($basis === CalculationBasis::Gross && empty($row['unit_price_gross'])) {
                $qty = BigDecimal::of((string) ($row['quantity'] ?? '1'));
                if ($qty->isLessThanOrEqualTo(BigDecimal::zero())) {
                    $qty = BigDecimal::one();
                }
                $grossAfterDisc = BigDecimal::of((string) ($row['gross_amount'] ?? '0.00'));
                $row['unit_price_gross'] = $grossAfterDisc
                    ->dividedBy($qty, 4, RoundingMode::HalfUp)
                    ->__toString();
                $row['discount_percent'] = '0.00';
            }
            $inputs[] = InvoiceLineCalculationInput::fromArray($row, $basis);
        }

        return $inputs;
    }

    /**
     * Allocates a gross advance payment proportionally across all VAT rate buckets of the source order,
     * returning proportional advance line inputs plus the frozen `advance_order` snapshot lines.
     *
     * @param array<string, mixed>       $order
     * @param list<array<string, mixed>> $orderLines
     * @param array<string, mixed>       $options
     * @return array{
     *     advance_inputs: list<InvoiceLineCalculationInput>,
     *     order_snapshot_lines: list<array<string, mixed>>,
     *     order_gross_total: string,
     *     covers_full_remaining_balance: bool
     * }
     */
    public function allocateAdvance(
        array $order,
        array $orderLines,
        CalculationBasis $basis,
        array $options,
        string $currency,
        string $exchangeRate = '1.000000',
    ): array {
        $normalizedOrderInputs = $this->buildNormalizedOrderInputs($orderLines, $basis);
        $orderSummary = $this->calculator->calculate($normalizedOrderInputs, $currency, $exchangeRate);
        $orderGross = BigDecimal::of($orderSummary->grandTotalGross);
        if ($orderGross->isLessThanOrEqualTo(BigDecimal::zero())) {
            $orderGross = BigDecimal::of((string) ($order['grand_total'] ?? '0.00'));
        }

        $alreadyAdvanced = BigDecimal::of((string) ($order['invoiced_advance_gross'] ?? '0.00'));
        $remainingBalance = $orderGross->minus($alreadyAdvanced)->toScale(2, RoundingMode::HalfUp);
        $advanceGross = $this->resolveRequestedAdvanceGross($orderGross, $remainingBalance, $options);

        if (
            $advanceGross->isLessThanOrEqualTo(BigDecimal::zero())
            || $advanceGross->isGreaterThan($remainingBalance)
        ) {
            throw InvoiceDomainException::validationFailed([
                'invalid_advance_amount: Advance must be positive and cannot exceed remaining order balance.',
            ]);
        }

        $advanceInputs = $this->allocateAcrossOrderGroups(
            $order,
            $orderSummary->calculatedLines,
            $orderGross,
            $advanceGross
        );

        return [
            'advance_inputs' => $advanceInputs,
            'order_snapshot_lines' => $orderSummary->calculatedLines,
            'order_gross_total' => $orderGross->toScale(2, RoundingMode::HalfUp)->__toString(),
            'covers_full_remaining_balance' => $advanceGross->isEqualTo($remainingBalance),
        ];
    }

    /**
     * Aggregates previously accepted `ZAL` invoices into per-bucket net/VAT/gross deductions and allocation rows.
     *
     * @param list<array<string, mixed>> $priorAdvances
     * @return array{
     *     deducted_gross: string,
     *     deducted_buckets: array<int|string, array<string, string>>,
     *     allocations: list<array<string, mixed>>
     * }
     */
    public function aggregatePriorAdvances(array $priorAdvances): array
    {
        $deductedGross = BigDecimal::zero();
        $buckets = [];
        $allocations = [];

        foreach ($priorAdvances as $adv) {
            $gross = BigDecimal::of((string) ($adv['grand_total'] ?? '0.00'))->toScale(2, RoundingMode::HalfUp);
            $deductedGross = $deductedGross->plus($gross);
            $allocations[] = [
                'advance_invoice_id' => (int) ($adv['id'] ?? 0),
                'advance_invoice_number' => (string) ($adv['invoice_number'] ?? ''),
                'advance_ksef_number' => $adv['ksef_number'] ?? null,
                'allocated_net' => (string) ($adv['subtotal'] ?? '0.00'),
                'allocated_tax' => (string) ($adv['tax_total'] ?? '0.00'),
                'allocated_gross' => $gross->__toString(),
            ];

            $advBuckets = $this->decodeAdvanceBuckets($adv);
            foreach ($advBuckets as $key => $b) {
                $cur = $buckets[$key] ?? [
                    'net' => BigDecimal::zero(),
                    'vat' => BigDecimal::zero(),
                    'vat_pln' => BigDecimal::zero(),
                    'gross' => BigDecimal::zero(),
                ];
                $buckets[$key] = [
                    'net' => $cur['net']->plus(BigDecimal::of((string) ($b['net'] ?? '0.00'))),
                    'vat' => $cur['vat']->plus(BigDecimal::of((string) ($b['vat'] ?? '0.00'))),
                    'vat_pln' => $cur['vat_pln']->plus(BigDecimal::of((string) ($b['vat_pln'] ?? $b['vat'] ?? '0.00'))),
                    'gross' => $cur['gross']->plus(BigDecimal::of((string) ($b['gross'] ?? '0.00'))),
                ];
            }
        }

        $outBuckets = [];
        foreach ($buckets as $rawKey => $vals) {
            $outBuckets[(string) $rawKey] = [
                'net' => $vals['net']->toScale(2, RoundingMode::HalfUp)->__toString(),
                'vat' => $vals['vat']->toScale(2, RoundingMode::HalfUp)->__toString(),
                'vat_pln' => $vals['vat_pln']->toScale(2, RoundingMode::HalfUp)->__toString(),
                'gross' => $vals['gross']->toScale(2, RoundingMode::HalfUp)->__toString(),
            ];
        }

        return [
            'deducted_gross' => $deductedGross->toScale(2, RoundingMode::HalfUp)->__toString(),
            'deducted_buckets' => $outBuckets,
            'allocations' => $allocations,
        ];
    }

    /** @param array<string, mixed> $options */
    private function resolveRequestedAdvanceGross(
        BigDecimal $orderGross,
        BigDecimal $remainingBalance,
        array $options,
    ): BigDecimal {
        if (!empty($options['advance_percentage'])) {
            $pct = BigDecimal::of((string) $options['advance_percentage']);
            if ($pct->isGreaterThan(BigDecimal::zero()) && $pct->isLessThanOrEqualTo(BigDecimal::of('100'))) {
                return $pct->isEqualTo(BigDecimal::of('100'))
                    ? $remainingBalance
                    : $orderGross->multipliedBy($pct)->dividedBy(BigDecimal::of('100'), 2, RoundingMode::HalfUp);
            }
        }

        $raw = (string) ($options['advance_gross_amount'] ?? '');

        return $raw !== ''
            ? BigDecimal::of($raw)->toScale(2, RoundingMode::HalfUp)
            : $remainingBalance;
    }

    /**
     * @param array<string, mixed>       $order
     * @param list<array<string, mixed>> $calculatedOrderLines
     * @return list<InvoiceLineCalculationInput>
     */
    private function allocateAcrossOrderGroups(
        array $order,
        array $calculatedOrderLines,
        BigDecimal $orderGross,
        BigDecimal $advanceGross,
    ): array {
        $labelPrefix = 'Advance payment for order ' . ($order['order_number'] ?? ('#' . ($order['id'] ?? '0')));
        if ($calculatedOrderLines === [] || $orderGross->isZero()) {
            return [new InvoiceLineCalculationInput(
                itemName: $labelPrefix,
                quantity: '1',
                unitPrice: $advanceGross->__toString(),
                taxCode: '',
                taxPercent: '0.00',
                basis: CalculationBasis::Gross,
            )];
        }

        $groups = [];
        foreach ($calculatedOrderLines as $line) {
            $code = (string) ($line['tax_code'] ?? '');
            $pct = (string) ($line['tax_percent'] ?? '0.00');
            $gKey = $code . '|' . $pct;
            $cur = $groups[$gKey] ?? [
                'code' => $code,
                'pct' => $pct,
                'gross' => BigDecimal::zero(),
                'annex15' => false,
            ];
            $cur['gross'] = $cur['gross']->plus(BigDecimal::of((string) ($line['gross_amount'] ?? '0.00')));
            $cur['annex15'] = $cur['annex15'] || !empty($line['is_mpp_annex15']);
            $groups[$gKey] = $cur;
        }

        $groupList = array_values($groups);
        $allocatedSoFar = BigDecimal::zero();
        $out = [];
        $lastIdx = count($groupList) - 1;

        foreach ($groupList as $idx => $g) {
            $share = $idx === $lastIdx
                ? $advanceGross->minus($allocatedSoFar)->toScale(2, RoundingMode::HalfUp)
                : $advanceGross->multipliedBy($g['gross'])->dividedBy($orderGross, 2, RoundingMode::HalfUp);
            $allocatedSoFar = $allocatedSoFar->plus($share);
            if ($share->isZero()) {
                continue;
            }
            $out[] = new InvoiceLineCalculationInput(
                itemName: sprintf('%s (%s)', $labelPrefix, $g['code']),
                quantity: '1',
                unitPrice: $share->__toString(),
                taxCode: $g['code'],
                taxPercent: $g['pct'],
                basis: CalculationBasis::Gross,
                isMppAnnex15: (bool) $g['annex15'],
            );
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $adv
     * @return array<string, array<string, mixed>>
     */
    private function decodeAdvanceBuckets(array $adv): array
    {
        $raw = $adv['tax_buckets_json'] ?? null;
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && $decoded !== []) {
                return $decoded;
            }
        }

        return [];
    }
}
