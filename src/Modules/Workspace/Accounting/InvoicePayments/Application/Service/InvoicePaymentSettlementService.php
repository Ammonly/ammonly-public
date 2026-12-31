<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\InvoicePayments\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\{PermissionDeniedException, RecordNotFoundException};
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Accounting\InvoicePayments\Infrastructure\Repository\{
    SqlInvoicePaymentSettlementRepository, SqlPaymentLineAllocationRepository
};
use App\Modules\Workspace\Accounting\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\InvoiceKind;
use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use Brick\Math\{BigDecimal, RoundingMode};
use PDO;

/** Atomically settles and allocates Workspace Payments (`#74`) per document line item across lineages. */
final readonly class InvoicePaymentSettlementService
{
    private PDO $pdo;
    private SqlInvoicePaymentSettlementRepository $repository;
    private SqlPaymentLineAllocationRepository $lineRepository;
    private DocumentLineageSettlementCalculator $lineageCalculator;

    public function __construct(
        PDO|SqlInvoicePaymentSettlementRepository $repositoryOrPdo,
        private ?PermissionGuard $permissionGuard = null,
        ?string $prefix = null,
    ) {
        $this->repository = $repositoryOrPdo instanceof SqlInvoicePaymentSettlementRepository
            ? $repositoryOrPdo
            : new SqlInvoicePaymentSettlementRepository($repositoryOrPdo, $prefix);
        $this->pdo = $this->repository->pdo();
        $this->lineRepository = new SqlPaymentLineAllocationRepository($this->pdo, $this->repository->prefix());
        $this->lineageCalculator = new DocumentLineageSettlementCalculator($this->repository, $this->lineRepository);
    }

    /** @return array<string, mixed> */
    public function listSettleableDocuments(int $paymentId, PermissionContext $context): array
    {
        $this->assertAllocationPermissions($context);

        return (new SettleableDocumentsQueryService(
            $this->pdo, $this->repository, $this->lineRepository, $this->lineageCalculator, $this->permissionGuard
        ))->listForPayment($paymentId, $context);
    }

    /** @return array<string, mixed> */
    public function allocatePayment(int $paymentId, array $allocations, PermissionContext $context): array
    {
        $this->assertAllocationPermissions($context);
        if ($allocations === []) {
            throw InvoiceDomainException::validationFailed(['empty_allocations: At least one allocation is required.']);
        }

        return $this->repository->runInTransaction(function () use ($paymentId, $allocations, $context): array {
            $pfx = $this->repository->prefix();
            $payment = $this->repository->findRowForUpdate($pfx . 'mod_invoice_payments_records', $paymentId);
            if ($payment === null) {
                throw RecordNotFoundException::forId('invoice_payments', $paymentId);
            }
            InvoiceRecordAuthorizationGuard::assertRecordAccessible(
                $payment, 'invoice_payments', $context, $this->permissionGuard, 'write'
            );

            $payDate = (string) ($payment['payment_date'] ?? date('Y-m-d'));
            $touchedTargets = [];
            foreach ($allocations as $idx => $item) {
                $this->applySingleAllocationItem(
                    $paymentId, $payment, $payDate, $item, $idx + 1, $context, $touchedTargets
                );
            }

            $this->assertNoCrossLineageOverAllocation($touchedTargets);
            $paymentSummary = $this->recalculatePaymentTotals($paymentId, $payment);
            foreach ($touchedTargets as [$mod, $targetId]) {
                $this->lineageCalculator->syncDocumentAndDownstreamBalances($mod, $targetId);
            }

            return $paymentSummary;
        });
    }

    /**
     * @param array<string, mixed>                                       $payment
     * @param array<string, array{0: string, 1: int, 2: array<string, mixed>}> $touchedTargets
     */
    private function applySingleAllocationItem(
        int $paymentId, array $payment, string $payDate, mixed $item,
        int $pos, PermissionContext $context, array &$touchedTargets,
    ): void {
        [$mod, $targetId, $docAmt, $requestedLines] = $this->parseAllocationItem($item, $pos);
        $targetKey = $mod . ':' . $targetId;
        if (isset($touchedTargets[$targetKey])) {
            throw InvoiceDomainException::validationFailed([
                "duplicate_allocation_target_{$pos}: Duplicate allocation target {$targetKey}.",
            ]);
        }
        $pfx = $this->repository->prefix();
        $spec = DocumentLineageSettlementCalculator::TARGET_SPECS[$mod];
        $doc = $this->repository->findRowForUpdate($pfx . $spec['table'], $targetId)
            ?? throw RecordNotFoundException::forId($mod, $targetId);
        InvoiceRecordAuthorizationGuard::assertRecordAccessible($doc, $mod, $context, $this->permissionGuard, 'write');
        if (self::currenciesDiffer($payment, $doc)) {
            throw InvoiceDomainException::validationFailed([
                "allocation_currency_mismatch_{$pos}: Payment currency differs from the document currency.",
            ]);
        }
        [$resolvedDocAmt, $lineRows] = $this->resolveAndValidateLineBreakdown(
            $mod, $targetId, $doc, $paymentId, $docAmt, $requestedLines, $pos
        );
        $this->lineRepository->replaceDocumentLineAllocations($paymentId, $mod, $targetId, $lineRows, $payDate);
        $this->repository->upsertPivotAllocation(
            $pfx . $spec['pivot'], $spec['fk'], $targetId, $paymentId, $resolvedDocAmt->__toString(), $payDate
        );
        $touchedTargets[$targetKey] = [$mod, $targetId, $doc];
    }

    /** @param array<string, array{0: string, 1: int, 2: array<string, mixed>}> $touchedTargets */
    private function assertNoCrossLineageOverAllocation(array $touchedTargets): void
    {
        if (count($touchedTargets) < 2) {
            return;
        }
        foreach ($touchedTargets as [$mod, $targetId, $doc]) {
            if ($this->isCorrectionTarget($mod, $doc)) {
                continue;
            }
            $rem = $this->lineageCalculator->evaluateDocument($mod, $targetId, $doc, null)['remaining_amount'];
            if ($rem->isNegative()) {
                throw InvoiceDomainException::validationFailed([
                    'lineage_overallocated: Combined allocations across linked document lineage exceed balance.',
                ]);
            }
        }
    }

    private function isCorrectionTarget(string $mod, array $doc): bool
    {
        $kind = (string) ($doc['invoice_kind'] ?? '');
        $kor = [
            InvoiceKind::Correction->value, InvoiceKind::AdvanceCorrection->value,
            InvoiceKind::SettlementCorrection->value,
        ];
        return ($mod === 'invoices' && in_array($kind, $kor, true))
            || ($mod === 'cost_invoices' && in_array($kind, ['KOR', 'KOR_ZAL', 'KOR_ROZ'], true));
    }

    public function syncAutoAllocationOnMmLink(string $targetModule, int $targetId, int $paymentId): void
    {
        if (!isset(DocumentLineageSettlementCalculator::TARGET_SPECS[$targetModule])) {
            return;
        }
        $this->repository->runInTransaction(function () use ($targetModule, $targetId, $paymentId): void {
            $spec = DocumentLineageSettlementCalculator::TARGET_SPECS[$targetModule];
            $pfx = $this->repository->prefix();
            $payTable = $pfx . 'mod_invoice_payments_records';
            $pivotTable = $pfx . $spec['pivot'];
            if (!$this->repository->hasTable($payTable) || !$this->repository->hasTable($pivotTable)) {
                return;
            }
            $payment = $this->repository->findRowForUpdate($payTable, $paymentId);
            $doc = $this->repository->findRowForUpdate($pfx . $spec['table'], $targetId);
            if ($payment === null || $doc === null) {
                return;
            }
            $this->maybeAutoAllocateLinkedDocument($targetModule, $targetId, $paymentId, $payment, $doc, $spec);
            $this->recalculatePaymentTotals($paymentId, $payment);
            $this->lineageCalculator->syncDocumentAndDownstreamBalances($targetModule, $targetId);
        });
    }

    private function maybeAutoAllocateLinkedDocument(
        string $targetModule, int $targetId, int $paymentId, array $payment, array $doc, array $spec,
    ): void {
        $pivotTable = $this->repository->prefix() . $spec['pivot'];
        $existingAmt = $this->repository->findExistingPivotAmount($pivotTable, $spec['fk'], $targetId, $paymentId);
        if (!$existingAmt->isZero() || self::currenciesDiffer($payment, $doc)) {
            return;
        }
        $unalloc = BigDecimal::of((string) ($payment['unallocated_amount'] ?? $payment['amount'] ?? '0.00'));
        $eval = $this->lineageCalculator->evaluateDocument($targetModule, $targetId, $doc, $paymentId);
        $autoAmt = ($eval['open_ceiling']->isLessThan($unalloc) ? $eval['open_ceiling'] : $unalloc)
            ->toScale(2, RoundingMode::HalfUp);
        if ($autoAmt->isPositive()) {
            $payDate = (string) ($payment['payment_date'] ?? date('Y-m-d'));
            $lines = $this->autoDistributeAcrossOpenLines($eval['lines'], $autoAmt);
            $this->lineRepository->replaceDocumentLineAllocations(
                $paymentId, $targetModule, $targetId, $lines, $payDate
            );
            $this->repository->upsertPivotAllocation(
                $pivotTable, $spec['fk'], $targetId, $paymentId, $autoAmt->__toString(), $payDate
            );
        }
    }

    /** @return array{partial_payments: list<array<string, string>>, ksef_payment_id: ?string} */
    public function buildFa3PaymentContextForInvoice(int $invoiceId): array
    {
        $docTable = $this->repository->prefix() . 'mod_invoices_records';
        $doc = $this->repository->hasTable($docTable)
            ? $this->repository->findRowForUpdate($docTable, $invoiceId)
            : null;
        if ($doc === null) {
            return ['partial_payments' => [], 'ksef_payment_id' => null];
        }
        $eval = $this->lineageCalculator->evaluateDocument('invoices', $invoiceId, $doc);

        return ['partial_payments' => $eval['fa3_partials'], 'ksef_payment_id' => $eval['ksef_payment_id']];
    }

    /** @param array<string, mixed> $payment */
    public static function currenciesDiffer(array $payment, array $doc): bool
    {
        $pCur = strtoupper(trim((string) ($payment['currency'] ?? '')));
        $dCur = strtoupper(trim((string) ($doc['currency'] ?? '')));

        return $pCur !== '' && $dCur !== '' && $pCur !== $dCur;
    }

    private function assertAllocationPermissions(PermissionContext $context): void
    {
        if (!$context->isAuthenticated() || $this->permissionGuard === null) {
            throw PermissionDeniedException::superuserRequired('invoice_payments');
        }
        $canAlloc = $this->permissionGuard->canAction($context, 'allocate_payment', 'invoice_payments');
        if (!$canAlloc && !$this->permissionGuard->canAction($context, 'edit', 'invoice_payments')) {
            throw PermissionDeniedException::superuserRequired('invoice_payments');
        }
    }

    /** @return array{0: string, 1: int, 2: ?BigDecimal, 3: list<array{line_id: int, amount: BigDecimal}>} */
    private function parseAllocationItem(mixed $item, int $pos): array
    {
        if (!is_array($item)) {
            throw InvoiceDomainException::validationFailed(["invalid_allocation_{$pos}: Object expected."]);
        }
        $mod = trim((string) ($item['target_module'] ?? ''));
        $targetId = (int) ($item['target_id'] ?? 0);
        if (!isset(DocumentLineageSettlementCalculator::TARGET_SPECS[$mod]) || $targetId <= 0) {
            throw InvoiceDomainException::validationFailed([
                "invalid_allocation_{$pos}: Valid target_module and target_id required.",
            ]);
        }
        $rawLines = is_array($item['lines'] ?? null) ? $item['lines'] : [];
        if ($rawLines === [] && !empty($item['line_id'])) {
            $rawLines = [['line_id' => $item['line_id'], 'amount' => $item['amount'] ?? '']];
        }
        if ($rawLines === []) {
            return [$mod, $targetId, $this->parsePositiveAmount((string) ($item['amount'] ?? ''), $pos), []];
        }
        $parsedLines = [];
        foreach ($rawLines as $rawLine) {
            if (!is_array($rawLine) || ($lid = (int) ($rawLine['line_id'] ?? 0)) <= 0) {
                $err = !is_array($rawLine)
                    ? "invalid_line_allocation_{$pos}: Object expected."
                    : "invalid_line_id_{$pos}: Positive line_id required.";
                throw InvoiceDomainException::validationFailed([$err]);
            }
            $lineAmt = $this->parsePositiveAmount((string) ($rawLine['amount'] ?? ''), $pos);
            $parsedLines[] = ['line_id' => $lid, 'amount' => $lineAmt];
        }

        return [$mod, $targetId, null, $parsedLines];
    }

    private function parsePositiveAmount(string $rawAmount, int $pos): BigDecimal
    {
        $trimmed = trim($rawAmount);
        if (preg_match('/^\d+(?:\.\d{1,2})?$/', $trimmed) !== 1) {
            throw InvoiceDomainException::validationFailed([
                "invalid_allocation_{$pos}: Positive decimal amount required.",
            ]);
        }
        $amt = BigDecimal::of($trimmed)->toScale(2, RoundingMode::HalfUp);
        if (!$amt->isPositive()) {
            throw InvoiceDomainException::validationFailed(["invalid_allocation_{$pos}: Amount must exceed 0.00."]);
        }
        return $amt;
    }

    private function resolveAndValidateLineBreakdown(
        string $mod, int $targetId, array $doc, int $paymentId, ?BigDecimal $docAmt, array $requestedLines, int $pos,
    ): array {
        $this->lineRepository->fetchDocumentLines($mod, $targetId, true);
        $eval = $this->lineageCalculator->evaluateDocument($mod, $targetId, $doc, $paymentId);
        $openDoc = $eval['open_ceiling'];
        if ($requestedLines === []) {
            $amt = $docAmt ?? BigDecimal::zero()->toScale(2);
            $this->assertWithinCeiling($amt, $openDoc, $pos);
            return [$amt, $this->autoDistributeAcrossOpenLines($eval['lines'], $amt)];
        }
        $linesById = [];
        foreach ($eval['lines'] as $l) {
            $linesById[(int) ($l['id'] ?? 0)] = $l;
        }
        $sum = BigDecimal::zero();
        $out = [];
        foreach ($requestedLines as $reqLine) {
            $lid = $reqLine['line_id'];
            $amt = $reqLine['amount'];
            $line = $linesById[$lid] ?? throw InvoiceDomainException::validationFailed([
                "line_not_found_{$pos}: Line #{$lid} does not belong to {$mod} #{$targetId}.",
            ]);
            $lineOpen = BigDecimal::of((string) $line['open_ceiling'])->toScale(2, RoundingMode::HalfUp);
            if ($amt->isGreaterThan($lineOpen)) {
                throw InvoiceDomainException::validationFailed([sprintf(
                    'allocation_exceeds_line_%d: Line #%d amount (%s) exceeds open line balance (%s).',
                    $pos, $lid, $amt->__toString(), $lineOpen->__toString()
                )]);
            }
            $sum = $sum->plus($amt);
            $uid = (string) ($line['line_uuid'] ?? '');
            $out[] = ['line_id' => $lid, 'line_uuid' => $uid, 'amount' => $amt->__toString()];
        }
        $sumScaled = $sum->toScale(2, RoundingMode::HalfUp);
        $this->assertWithinCeiling($sumScaled, $openDoc, $pos);
        return [$sumScaled, $out];
    }

    private function assertWithinCeiling(BigDecimal $amt, BigDecimal $openDoc, int $pos): void
    {
        if ($amt->isGreaterThan($openDoc)) {
            throw InvoiceDomainException::validationFailed([sprintf(
                'allocation_exceeds_document_%d: Amount (%s) exceeds the outstanding document balance (%s).',
                $pos, $amt->__toString(), $openDoc->__toString()
            )]);
        }
    }

    /** @return list<array{line_id: int, line_uuid: string, amount: string}> */
    private function autoDistributeAcrossOpenLines(array $evaluatedLines, BigDecimal $amount): array
    {
        if ($evaluatedLines === [] || !$this->lineRepository->hasLineAllocationTable()) {
            return [];
        }
        $rem = $amount;
        $out = [];
        foreach ($evaluatedLines as $l) {
            if ($rem->isLessThanOrEqualTo(BigDecimal::zero())) {
                break;
            }
            $lid = (int) ($l['id'] ?? 0);
            $open = BigDecimal::of((string) ($l['open_ceiling'] ?? '0.00'))->toScale(2, RoundingMode::HalfUp);
            if ($lid <= 0 || !$open->isPositive()) {
                continue;
            }
            $chunk = ($open->isLessThan($rem) ? $open : $rem)->toScale(2, RoundingMode::HalfUp);
            if ($chunk->isPositive()) {
                $uid = (string) ($l['line_uuid'] ?? '');
                $out[] = ['line_id' => $lid, 'line_uuid' => $uid, 'amount' => $chunk->__toString()];
                $rem = $rem->minus($chunk);
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $payment @return array<string, mixed> */
    private function recalculatePaymentTotals(int $paymentId, array $payment): array
    {
        $pfx = $this->repository->prefix();
        $totalAllocated = BigDecimal::zero();
        foreach (DocumentLineageSettlementCalculator::TARGET_SPECS as $spec) {
            $totalAllocated = $totalAllocated->plus(
                $this->repository->sumPivotAllocationsForPayment($pfx . $spec['pivot'], $paymentId)
            );
        }
        $totalAmt = BigDecimal::of((string) ($payment['amount'] ?? '0.00'))->toScale(2, RoundingMode::HalfUp);
        $allocScaled = $totalAllocated->toScale(2, RoundingMode::HalfUp);
        if ($allocScaled->isGreaterThan($totalAmt)) {
            throw InvoiceDomainException::validationFailed([sprintf(
                'payment_overallocated: Allocated sum (%s) exceeds payment amount (%s).',
                $allocScaled->__toString(), $totalAmt->__toString()
            )]);
        }
        $unalloc = $totalAmt->minus($allocScaled)->toScale(2, RoundingMode::HalfUp);
        $state = match (true) {
            $allocScaled->isZero() => 'recorded',
            $unalloc->isZero() => 'allocated',
            default => 'partially_allocated',
        };
        $this->repository->updatePaymentSummary($paymentId, $allocScaled->__toString(), $unalloc->__toString(), $state);

        return [
            'payment_id' => $paymentId, 'amount' => $totalAmt->__toString(),
            'allocated_amount' => $allocScaled->__toString(), 'unallocated_amount' => $unalloc->__toString(),
            'settlement_state' => $state,
        ];
    }
}
