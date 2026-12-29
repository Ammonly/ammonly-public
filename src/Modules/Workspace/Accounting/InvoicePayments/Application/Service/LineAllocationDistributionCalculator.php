<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\InvoicePayments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Pure line-level payment distribution engine matching lineage payment entries to document lines
 * by `line_uuid` or `target_line_id` (falling back to FIFO open-line fill) and compiling FA(3) partial payments.
 */
final readonly class LineAllocationDistributionCalculator
{
    /**
     * @param list<array<string, mixed>> $lines
     * @param list<array<string, mixed>> $entries
     * @return array{
     *     0: BigDecimal,
     *     1: ?string,
     *     2: array<int, BigDecimal>,
     *     3: array<int, list<array<string, mixed>>>,
     *     4: list<array{amount: string, date: string, method_code: string}>,
     *     5: ?string
     * }
     */
    public function distribute(string $targetModule, array $lines, array $entries): array
    {
        [$linePaid, $lineDetails, $idxMap] = $this->indexDocumentLines($lines);
        $paidTotal = BigDecimal::zero();
        $lastDate = null;
        $byPayment = [];
        $ksefPid = null;

        foreach ($entries as $e) {
            $signed = UpstreamLineageAllocationCollector::signedAmount($targetModule, $e);
            if ($signed->isZero()) {
                continue;
            }
            $paidTotal = $paidTotal->plus($signed);
            $dt = (string) ($e['payment_date'] ?? $e['allocation_date'] ?? date('Y-m-d'));
            if ($lastDate === null || $dt > $lastDate) {
                $lastDate = $dt;
            }
            if (!empty($e['ksef_payment_id'])) {
                $ksefPid = (string) $e['ksef_payment_id'];
            }
            $this->accumulatePaymentPartial($byPayment, $e, $signed, $dt);
            $this->assignEntryToLine($lines, $idxMap, $e, $signed, $dt, $linePaid, $lineDetails);
        }

        return [
            $paidTotal->toScale(2, RoundingMode::HalfUp),
            $lastDate,
            $linePaid,
            $lineDetails,
            $this->finalizeFa3Partials($byPayment),
            $ksefPid,
        ];
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @return array{
     *     0: array<int, BigDecimal>,
     *     1: array<int, list<array<string, mixed>>>,
     *     2: array{by_id: array<int, int>, by_uuid: array<string, int>}
     * }
     */
    private function indexDocumentLines(array $lines): array
    {
        $linePaid = [];
        $lineDetails = [];
        $byId = [];
        $byUuid = [];
        foreach ($lines as $i => $l) {
            $linePaid[$i] = BigDecimal::zero();
            $lineDetails[$i] = [];
            if (!empty($l['id'])) {
                $byId[(int) $l['id']] = $i;
            }
            $u = trim((string) ($l['line_uuid'] ?? ''));
            if ($u !== '') {
                $byUuid[$u] = $i;
            }
        }

        return [$linePaid, $lineDetails, ['by_id' => $byId, 'by_uuid' => $byUuid]];
    }

    /**
     * @param array<int, array{amount: BigDecimal, date: string, method_code: string}> $byPayment
     * @param array<string, mixed>                                                      $entry
     */
    private function accumulatePaymentPartial(array &$byPayment, array $entry, BigDecimal $signed, string $dt): void
    {
        $pid = (int) ($entry['payment_id'] ?? 0);
        $cur = $byPayment[$pid] ?? [
            'amount' => BigDecimal::zero(),
            'date' => $dt,
            'method_code' => (string) ($entry['payment_method_code'] ?? '6'),
        ];
        $cur['amount'] = $cur['amount']->plus($signed);
        $byPayment[$pid] = $cur;
    }

    /**
     * @param array<int, array{amount: BigDecimal, date: string, method_code: string}> $byPayment
     * @return list<array{amount: string, date: string, method_code: string}>
     */
    private function finalizeFa3Partials(array $byPayment): array
    {
        $partials = [];
        foreach ($byPayment as $p) {
            if ($p['amount']->isPositive()) {
                $partials[] = [
                    'amount' => $p['amount']->toScale(2, RoundingMode::HalfUp)->__toString(),
                    'date' => $p['date'],
                    'method_code' => $p['method_code'],
                ];
            }
        }

        return $partials;
    }

    /**
     * @param list<array<string, mixed>>                                 $lines
     * @param array{by_id: array<int, int>, by_uuid: array<string, int>} $idxMap
     * @param array<string, mixed>                                       $entry
     * @param array<int, BigDecimal>                                     $linePaid
     * @param array<int, list<array<string, mixed>>>                     $lineDetails
     */
    private function assignEntryToLine(
        array $lines,
        array $idxMap,
        array $entry,
        BigDecimal $signed,
        string $dt,
        array &$linePaid,
        array &$lineDetails,
    ): void {
        if ($lines === []) {
            return;
        }
        $matchedIdx = $this->findMatchedLineIndex($idxMap, $entry);
        if ($matchedIdx !== null) {
            $linePaid[$matchedIdx] = $linePaid[$matchedIdx]->plus($signed);
            $lineDetails[$matchedIdx][] = $this->buildLineDetail($entry, $signed, $dt);

            return;
        }
        $this->spreadUnmatchedAcrossLines($lines, $entry, $signed, $dt, $linePaid, $lineDetails);
    }

    /**
     * @param array{by_id: array<int, int>, by_uuid: array<string, int>} $idxMap
     * @param array<string, mixed>                                       $entry
     */
    private function findMatchedLineIndex(array $idxMap, array $entry): ?int
    {
        $uuid = trim((string) ($entry['line_uuid'] ?? ''));
        if ($uuid !== '' && isset($idxMap['by_uuid'][$uuid])) {
            return $idxMap['by_uuid'][$uuid];
        }
        $lid = (int) ($entry['target_line_id'] ?? 0);
        $srcMod = (string) ($entry['source_module'] ?? '');
        if (($srcMod === '' || $srcMod === 'invoices') && $lid > 0 && isset($idxMap['by_id'][$lid])) {
            return $idxMap['by_id'][$lid];
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>>             $lines
     * @param array<string, mixed>                   $entry
     * @param array<int, BigDecimal>                 $linePaid
     * @param array<int, list<array<string, mixed>>> $lineDetails
     */
    private function spreadUnmatchedAcrossLines(
        array $lines,
        array $entry,
        BigDecimal $signed,
        string $dt,
        array &$linePaid,
        array &$lineDetails,
    ): void {
        $rem = $signed;
        $lastIdx = count($lines) - 1;
        foreach ($lines as $i => $l) {
            if ($rem->isZero()) {
                break;
            }
            $lGross = BigDecimal::of((string) ($l['gross_amount'] ?? '0.00'))->toScale(2, RoundingMode::HalfUp);
            $open = $lGross->minus($linePaid[$i]);
            $canCap = $i < $lastIdx && $rem->isPositive() && $open->isPositive() && $open->isLessThan($rem);
            $chunk = $canCap ? $open : $rem;
            if (!$chunk->isZero()) {
                $linePaid[$i] = $linePaid[$i]->plus($chunk);
                $lineDetails[$i][] = $this->buildLineDetail($entry, $chunk, $dt);
                $rem = $rem->minus($chunk);
            }
        }
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function buildLineDetail(array $entry, BigDecimal $amount, string $date): array
    {
        return [
            'payment_id'     => (int) ($entry['payment_id'] ?? 0),
            'payment_number' => (string) ($entry['payment_number'] ?? ''),
            'amount'         => $amount->toScale(2, RoundingMode::HalfUp)->__toString(),
            'date'           => $date,
            'source_module'  => (string) ($entry['source_module'] ?? ''),
        ];
    }
}
