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
 * Computes the 3-section Correction projection (`1. Before Correction`, `2. After Correction`, `3. Change`)
 * and statutory KSeF FA(3) `<FaWiersz>` (`<UU_ID>` + `<StanPrzed>1</StanPrzed>`) difference summary.
 *
 * Physical storage on a Correction (`KOR`, `KOR_ZAL`, `KOR_ROZ`) holds strictly Section 2 (`After Correction`,
 * `is_before_correction = 0`), while Section 1 (`Before Correction`) comes from the preceding accepted document
 * in the correction tree and Section 3 (`Change`) is derived deterministically.
 */
final readonly class CorrectionComparisonCalculator
{
    public function __construct(
        private InvoiceTaxSummaryCalculator $taxCalculator = new InvoiceTaxSummaryCalculator(),
    ) {
    }

    /**
     * @param list<array<string, mixed>> $rawBeforeLines
     * @param list<array<string, mixed>> $rawAfterLines
     * @return array{
     *     before_lines: list<array<string, mixed>>,
     *     after_lines: list<array<string, mixed>>,
     *     change_lines: list<array<string, mixed>>,
     *     fa3_lines: list<array<string, mixed>>,
     *     delta_summary: InvoiceTaxSummaryResult,
     *     after_summary: InvoiceTaxSummaryResult
     * }
     */
    public function compare(
        array $rawBeforeLines,
        array $rawAfterLines,
        CalculationBasis $defaultBasis = CalculationBasis::Net,
        string $currency = '',
        string $exchangeRate = '1.000000',
        MarginProcedure $margin = MarginProcedure::None,
    ): array {
        $cleanBefore = self::extractTargetStateRows($rawBeforeLines);
        $cleanAfter = $rawAfterLines === []
            ? $cleanBefore
            : self::extractTargetStateRows($rawAfterLines);

        [$beforeWithUuid, $afterWithUuid] = $this->pairAndAssignLineUuids($cleanBefore, $cleanAfter);

        $beforeInputs = array_map(
            static fn (array $r): InvoiceLineCalculationInput => InvoiceLineCalculationInput::fromArray(
                array_merge($r, ['is_before_correction' => 0]),
                $defaultBasis
            ),
            $beforeWithUuid
        );
        $afterInputs = array_map(
            static fn (array $r): InvoiceLineCalculationInput => InvoiceLineCalculationInput::fromArray(
                array_merge($r, ['is_before_correction' => 0]),
                $defaultBasis
            ),
            $afterWithUuid
        );

        $beforeSummary = $this->taxCalculator->calculate($beforeInputs, $currency, $exchangeRate, $margin);
        $afterSummary = $this->taxCalculator->calculate($afterInputs, $currency, $exchangeRate, $margin);

        [$changeLines, $fa3DeltaInputs] = $this->buildChangesAndFa3Inputs(
            $beforeSummary->calculatedLines,
            $afterSummary->calculatedLines,
            $defaultBasis
        );

        $deltaSummary = $this->taxCalculator->calculate($fa3DeltaInputs, $currency, $exchangeRate, $margin);

        return [
            'before_lines'  => $beforeSummary->calculatedLines,
            'after_lines'   => $afterSummary->calculatedLines,
            'change_lines'  => $changeLines,
            'fa3_lines'     => $deltaSummary->calculatedLines,
            'delta_summary' => $deltaSummary,
            'after_summary' => $afterSummary,
        ];
    }

    /**
     * Strips any legacy `is_before_correction = 1` rows so only target state ("Po korekcie") lines remain.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function extractTargetStateRows(array $rows): array
    {
        return array_values(array_filter(
            $rows,
            static fn (array $r): bool => ((int) ($r['is_before_correction'] ?? 0)) === 0
        ));
    }

    /**
     * @param list<array<string, mixed>> $before
     * @param list<array<string, mixed>> $after
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function pairAndAssignLineUuids(array $before, array $after): array
    {
        $beforeUuidsByPos = [];
        $knownBeforeUuids = [];
        foreach ($before as $idx => &$bRow) {
            $uuid = trim((string) ($bRow['line_uuid'] ?? $bRow['unique_line_uuid'] ?? ''));
            if ($uuid === '') {
                $uuid = InvoiceLineCalculationInput::generateLineUuid();
            }
            $bRow['line_uuid'] = $uuid;
            $beforeUuidsByPos[$idx] = $uuid;
            $knownBeforeUuids[$uuid] = true;
        }
        unset($bRow);

        $claimedUuids = [];
        foreach ($after as $aRow) {
            $u = trim((string) ($aRow['line_uuid'] ?? $aRow['unique_line_uuid'] ?? ''));
            if ($u !== '' && isset($knownBeforeUuids[$u])) {
                $claimedUuids[$u] = true;
            }
        }

        foreach ($after as $idx => &$aRow) {
            $u = trim((string) ($aRow['line_uuid'] ?? $aRow['unique_line_uuid'] ?? ''));
            if ($u === '') {
                $posCandidate = $beforeUuidsByPos[$idx] ?? null;
                if ($posCandidate !== null && !isset($claimedUuids[$posCandidate])) {
                    $u = $posCandidate;
                    $claimedUuids[$u] = true;
                } else {
                    $u = InvoiceLineCalculationInput::generateLineUuid();
                }
            }
            $aRow['line_uuid'] = $u;
        }
        unset($aRow);

        return [$before, $after];
    }

    /**
     * @param list<array<string, mixed>> $beforeCalc
     * @param list<array<string, mixed>> $afterCalc
     * @return array{0: list<array<string, mixed>>, 1: list<InvoiceLineCalculationInput>}
     */
    private function buildChangesAndFa3Inputs(
        array $beforeCalc,
        array $afterCalc,
        CalculationBasis $defaultBasis,
    ): array {
        $beforeByUuid = [];
        foreach ($beforeCalc as $b) {
            $beforeByUuid[(string) ($b['line_uuid'] ?? '')] = $b;
        }
        $afterByUuid = [];
        foreach ($afterCalc as $a) {
            $afterByUuid[(string) ($a['line_uuid'] ?? '')] = $a;
        }

        $orderedUuids = array_values(array_unique(array_merge(
            array_keys($beforeByUuid),
            array_keys($afterByUuid)
        )));

        $changes = [];
        $fa3Inputs = [];
        foreach ($orderedUuids as $uuid) {
            if ($uuid === '') {
                continue;
            }
            $b = $beforeByUuid[$uuid] ?? null;
            $a = $afterByUuid[$uuid] ?? null;
            if ($b !== null && $a !== null && !$this->hasLineChanged($b, $a)) {
                continue;
            }
            $changes[] = $this->formatChangeRow($uuid, $b, $a);
            if ($b !== null) {
                $fa3Inputs[] = InvoiceLineCalculationInput::fromArray(
                    array_merge($b, ['is_before_correction' => 1, 'line_uuid' => $uuid]),
                    $defaultBasis
                );
            }
            if ($a !== null && !$this->isZeroedAfterLine($b, $a)) {
                $fa3Inputs[] = InvoiceLineCalculationInput::fromArray(
                    array_merge($a, ['is_before_correction' => 0, 'line_uuid' => $uuid]),
                    $defaultBasis
                );
            }
        }

        return [$changes, $fa3Inputs];
    }

    /**
     * @param array<string, mixed>|null $b
     * @param array<string, mixed>      $a
     */
    private function isZeroedAfterLine(?array $b, array $a): bool
    {
        return $b !== null
            && BigDecimal::of((string) ($a['quantity'] ?? '0'))->isZero()
            && BigDecimal::of((string) ($a['gross_amount'] ?? '0'))->isZero()
            && BigDecimal::of((string) ($a['net_amount'] ?? '0'))->isZero();
    }

    /**
     * @param array<string, mixed> $b
     * @param array<string, mixed> $a
     */
    private function hasLineChanged(array $b, array $a): bool
    {
        if (
            trim((string) ($b['item_name'] ?? '')) !== trim((string) ($a['item_name'] ?? ''))
            || trim((string) ($b['unit'] ?? '')) !== trim((string) ($a['unit'] ?? ''))
            || trim((string) ($b['tax_code'] ?? '')) !== trim((string) ($a['tax_code'] ?? ''))
        ) {
            return true;
        }
        foreach (['quantity', 'unit_price', 'discount_amount', 'net_amount', 'tax_amount', 'gross_amount'] as $key) {
            if (!BigDecimal::of((string) ($b[$key] ?? '0'))->isEqualTo(BigDecimal::of((string) ($a[$key] ?? '0')))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed>|null $b
     * @param array<string, mixed>|null $a
     * @return array<string, mixed>
     */
    private function formatChangeRow(string $uuid, ?array $b, ?array $a): array
    {
        $bQty = BigDecimal::of((string) ($b['quantity'] ?? '0'));
        $aQty = BigDecimal::of((string) ($a['quantity'] ?? '0'));
        $bNet = BigDecimal::of((string) ($b['net_amount'] ?? '0'));
        $aNet = BigDecimal::of((string) ($a['net_amount'] ?? '0'));
        $bTax = BigDecimal::of((string) ($b['tax_amount'] ?? '0'));
        $aTax = BigDecimal::of((string) ($a['tax_amount'] ?? '0'));
        $bGross = BigDecimal::of((string) ($b['gross_amount'] ?? '0'));
        $aGross = BigDecimal::of((string) ($a['gross_amount'] ?? '0'));

        $type = 'modified';
        if ($b === null) {
            $type = 'added';
        } elseif ($a === null || ($aQty->isZero() && $aGross->isZero())) {
            $type = 'zeroed';
        }

        $ref = $a ?? $b ?? [];

        return [
            'line_uuid'      => $uuid,
            'item_name'      => (string) ($ref['item_name'] ?? ''),
            'unit'           => (string) ($ref['unit'] ?? 'pcs'),
            'tax_code'       => (string) ($ref['tax_code'] ?? ''),
            'tax_percent'    => (string) ($ref['tax_percent'] ?? '0.00'),
            'change_type'    => $type,
            'before_qty'     => $bQty->toScale(4, RoundingMode::HalfUp)->__toString(),
            'after_qty'      => $aQty->toScale(4, RoundingMode::HalfUp)->__toString(),
            'delta_quantity' => $aQty->minus($bQty)->toScale(4, RoundingMode::HalfUp)->__toString(),
            'before_gross'   => $bGross->toScale(2, RoundingMode::HalfUp)->__toString(),
            'after_gross'    => $aGross->toScale(2, RoundingMode::HalfUp)->__toString(),
            'delta_net'      => $aNet->minus($bNet)->toScale(2, RoundingMode::HalfUp)->__toString(),
            'delta_tax'      => $aTax->minus($bTax)->toScale(2, RoundingMode::HalfUp)->__toString(),
            'delta_gross'    => $aGross->minus($bGross)->toScale(2, RoundingMode::HalfUp)->__toString(),
        ];
    }
}
