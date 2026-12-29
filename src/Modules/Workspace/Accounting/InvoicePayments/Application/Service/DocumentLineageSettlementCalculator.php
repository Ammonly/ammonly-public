<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\InvoicePayments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\InvoicePayments\Infrastructure\Repository\SqlInvoicePaymentSettlementRepository;
use App\Modules\Workspace\Accounting\InvoicePayments\Infrastructure\Repository\SqlPaymentLineAllocationRepository;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\InvoiceKind;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Computes non-duplicating per-line and document-header `paid_amount`, `remaining_amount`,
 * `payment_status`, and FA(3) `<ZaplataCzesciowa>` contexts across the commercial-to-fiscal lineage.
 */
final readonly class DocumentLineageSettlementCalculator
{
    /** @var array<string, array{table: string, pivot: string, fk: string}> */
    public const array TARGET_SPECS = [
        'invoices' => [
            'table' => 'mod_invoices_records', 'pivot' => 'rel_invoices_payments_records', 'fk' => 'invoice_id',
        ],
        'cost_invoices' => [
            'table' => 'mod_cost_invoices_records', 'pivot' => 'rel_cost_invoices_payments_records',
            'fk' => 'cost_invoice_id',
        ],
        'proforma_invoices' => [
            'table' => 'mod_proforma_invoices_records', 'pivot' => 'rel_proformas_payments_records',
            'fk' => 'proforma_id',
        ],
        'orders' => [
            'table' => 'mod_orders_records', 'pivot' => 'rel_orders_payments_records', 'fk' => 'order_id',
        ],
    ];

    private UpstreamLineageAllocationCollector $lineageCollector;
    private LineAllocationDistributionCalculator $distributor;

    public function __construct(
        private SqlInvoicePaymentSettlementRepository $settlementRepo,
        private SqlPaymentLineAllocationRepository $lineRepo,
    ) {
        $this->lineageCollector = new UpstreamLineageAllocationCollector($this->settlementRepo, $this->lineRepo);
        $this->distributor = new LineAllocationDistributionCalculator();
    }

    /**
     * @param array<string, mixed> $doc
     * @return array{
     *     target_gross: BigDecimal,
     *     paid_amount: BigDecimal,
     *     remaining_amount: BigDecimal,
     *     open_ceiling: BigDecimal,
     *     payment_status: string,
     *     paid_date: ?string,
     *     lines: list<array<string, mixed>>,
     *     fa3_partials: list<array{amount: string, date: string, method_code: string}>,
     *     ksef_payment_id: ?string
     * }
     */
    public function evaluateDocument(
        string $targetModule,
        int $targetId,
        array $doc,
        ?int $excludedPaymentId = null,
    ): array {
        $lines = $this->lineRepo->fetchDocumentLines($targetModule, $targetId);
        $isCorrection = $this->isCorrectionDoc($targetModule, $doc);
        $targetGross = $this->resolveDocumentTargetGross($isCorrection, $doc, $lines);
        $allocEntries = $this->lineageCollector->collect(
            $targetModule, $targetId, $doc, $targetGross, $isCorrection, $excludedPaymentId
        );

        [$paidTotal, $lastDate, $linePaidMap, $lineDetailsMap, $partials, $ksefPid] =
            $this->distributor->distribute($targetModule, $lines, $allocEntries);

        $netRemaining = $targetGross->minus($paidTotal)->toScale(2, RoundingMode::HalfUp);
        $openCeiling = $this->computeOpenCeiling($isCorrection, $netRemaining);
        $status = $this->resolvePaymentStatus($targetGross, $paidTotal, $netRemaining);

        $enrichedLines = [];
        foreach ($lines as $idx => $line) {
            $lGross = BigDecimal::of((string) ($line['gross_amount'] ?? '0.00'))->toScale(2, RoundingMode::HalfUp);
            $lPaid = ($linePaidMap[$idx] ?? BigDecimal::zero())->toScale(2, RoundingMode::HalfUp);
            $lRem = $lGross->minus($lPaid)->toScale(2, RoundingMode::HalfUp);
            $lCeil = $this->computeOpenCeiling($isCorrection, $lRem);
            $enrichedLines[] = array_merge($line, [
                'target_gross'    => $lGross->__toString(),
                'settled_gross'   => $lPaid->__toString(),
                'remaining_gross' => $lRem->__toString(),
                'open_ceiling'    => $lCeil->__toString(),
                'payment_details' => $lineDetailsMap[$idx] ?? [],
            ]);
        }

        return [
            'target_gross'     => $targetGross,
            'paid_amount'      => $paidTotal,
            'remaining_amount' => $netRemaining,
            'open_ceiling'     => $openCeiling,
            'payment_status'   => $status,
            'paid_date'        => $paidTotal->isZero() ? null : $lastDate,
            'lines'            => $enrichedLines,
            'fa3_partials'     => $partials,
            'ksef_payment_id'  => $ksefPid,
        ];
    }

    public function syncDocumentAndDownstreamBalances(string $targetModule, int $targetId): void
    {
        $this->persistSingleDocumentBalance($targetModule, $targetId);
        $pfx = $this->settlementRepo->prefix();
        $doc = $this->settlementRepo->findRowForUpdate($pfx . self::TARGET_SPECS[$targetModule]['table'], $targetId);
        if ($doc === null) {
            return;
        }

        $orderId = $this->resolveLineageAnchorId($targetModule, 'orders', $targetId, $doc, 'order_id');
        $proformaId = $this->resolveLineageAnchorId($targetModule, 'proforma_invoices', $targetId, $doc, 'proforma_id');
        $rootInvId = null;
        if ($targetModule === 'invoices') {
            $rootInvId = !empty($doc['root_invoice_id']) ? (int) $doc['root_invoice_id'] : $targetId;
        }

        foreach ($this->lineRepo->findDownstreamInvoiceIds($orderId, $proformaId, $rootInvId) as $invId) {
            if ($targetModule !== 'invoices' || $invId !== $targetId) {
                $this->persistSingleDocumentBalance('invoices', $invId);
            }
        }
    }

    /** @param array<string, mixed> $doc */
    private function resolveLineageAnchorId(
        string $targetModule,
        string $expectedModule,
        int $targetId,
        array $doc,
        string $fkKey,
    ): ?int {
        if ($targetModule === $expectedModule) {
            return $targetId;
        }

        return !empty($doc[$fkKey]) ? (int) $doc[$fkKey] : null;
    }

    private function computeOpenCeiling(bool $isCorrection, BigDecimal $remaining): BigDecimal
    {
        if (!$remaining->isNegative()) {
            return $remaining;
        }

        return $isCorrection ? $remaining->abs() : BigDecimal::zero()->toScale(2);
    }

    private function persistSingleDocumentBalance(string $targetModule, int $targetId): void
    {
        $spec = self::TARGET_SPECS[$targetModule] ?? null;
        if ($spec === null) {
            return;
        }
        $docTable = $this->settlementRepo->prefix() . $spec['table'];
        $docCols = $this->settlementRepo->getTableColumns($docTable);
        $doc = $docCols !== [] ? $this->settlementRepo->findRowForUpdate($docTable, $targetId) : null;
        if ($doc === null) {
            return;
        }

        $eval = $this->evaluateDocument($targetModule, $targetId, $doc);
        $this->persistEvaluatedLines($targetModule, $eval['lines']);
        [$sets, $params] = $this->buildHeaderBalanceUpdate($targetModule, $targetId, $doc, $docCols, $eval);
        if ($sets !== []) {
            $this->settlementRepo->updateDocumentBalanceColumns($docTable, $sets, $params);
        }
    }

    /** @param list<array<string, mixed>> $lines */
    private function persistEvaluatedLines(string $targetModule, array $lines): void
    {
        foreach ($lines as $line) {
            $lid = (int) ($line['id'] ?? 0);
            if ($lid > 0) {
                $details = is_array($line['payment_details']) ? $line['payment_details'] : [];
                $this->lineRepo->updateInventoryLinePaymentState(
                    $targetModule, $lid, (string) $line['settled_gross'], $details
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $doc
     * @param array<string, mixed> $docCols
     * @param array<string, mixed> $eval
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    private function buildHeaderBalanceUpdate(
        string $targetModule,
        int $targetId,
        array $doc,
        array $docCols,
        array $eval,
    ): array {
        $sets = [];
        $params = [':id' => $targetId];
        if (isset($docCols['payment_status'])) {
            $sets[] = '`payment_status` = :st';
            $params[':st'] = $eval['payment_status'];
        }
        if (isset($docCols['paid_amount'])) {
            $sets[] = '`paid_amount` = :paid';
            $params[':paid'] = $eval['paid_amount']->__toString();
        }
        if (isset($docCols['remaining_amount'])) {
            /** @var BigDecimal $rem */
            $rem = $eval['remaining_amount'];
            $clamped = ($rem->isNegative() && !$this->isCorrectionDoc($targetModule, $doc))
                ? BigDecimal::zero()->toScale(2)
                : $rem;
            $sets[] = '`remaining_amount` = :rem';
            $params[':rem'] = $clamped->__toString();
        }
        if (isset($docCols['paid_date'])) {
            $sets[] = '`paid_date` = :dt';
            $params[':dt'] = $eval['paid_date'];
        }

        return [$sets, $params];
    }

    /**
     * @param array<string, mixed>       $doc
     * @param list<array<string, mixed>> $lines
     */
    private function resolveDocumentTargetGross(bool $isCorrection, array $doc, array $lines): BigDecimal
    {
        if ($isCorrection && $lines !== []) {
            $sum = BigDecimal::zero();
            foreach ($lines as $l) {
                $sum = $sum->plus(BigDecimal::of((string) ($l['gross_amount'] ?? '0.00')));
            }

            return $sum->toScale(2, RoundingMode::HalfUp);
        }

        return BigDecimal::of((string) ($doc['grand_total'] ?? '0.00'))->abs()->toScale(2, RoundingMode::HalfUp);
    }

    /** @param array<string, mixed> $doc */
    private function isCorrectionDoc(string $targetModule, array $doc): bool
    {
        if ($targetModule === 'invoices') {
            $kind = InvoiceKind::tryFrom((string) ($doc['invoice_kind'] ?? 'VAT')) ?? InvoiceKind::Vat;

            return $kind->isCorrection();
        }

        return $targetModule === 'cost_invoices' && !empty($doc['corrected_cost_invoice_id']);
    }

    private function resolvePaymentStatus(BigDecimal $targetGross, BigDecimal $paid, BigDecimal $remaining): string
    {
        return match (true) {
            ($targetGross->isZero() && $paid->isZero()) || $remaining->isZero() => 'paid',
            $remaining->isNegative() => 'overpaid',
            $paid->isPositive() => 'partial',
            default => 'unpaid',
        };
    }
}
