<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\BusinessRecordStateLockGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\PrefixGeneratorService;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Modules\Workspace\Accounting\InvoicePayments\Application\Service\InvoicePaymentSettlementService;
use App\Modules\Workspace\Accounting\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\CalculationBasis;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\InvoiceKind;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\InvoiceStatus;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\MarginProcedure;
use App\Modules\Workspace\Accounting\Invoices\Domain\Event\InvoiceIssuedEvent;
use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use App\Modules\Workspace\Accounting\Invoices\Domain\Policy\ImmutableInvoiceGuard;
use App\Modules\Workspace\Accounting\Invoices\Domain\Repository\InvoicePersistenceRepositoryInterface;
use App\Modules\Workspace\Accounting\Invoices\Domain\Service\AdvanceOrderAllocationCalculator;
use App\Modules\Workspace\Accounting\Invoices\Domain\Service\CorrectionComparisonCalculator;
use App\Modules\Workspace\Accounting\Invoices\Domain\Service\InvoiceTaxSummaryCalculator;
use App\Modules\Workspace\Accounting\Invoices\Domain\ValueObject\InvoiceLineCalculationInput;
use App\Modules\Workspace\Accounting\Invoices\Domain\ValueObject\InvoiceTaxSummaryResult;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Repository\SqlInvoicePersistenceRepository;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use Exception;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Coordinates the 5-stage Invoice workflow, gapless series numbering on `accepted`,
 * ROZ advance bucket hydration, and immutable FA(3) v1-0E XML freeze.
 */
final readonly class InvoiceApprovalAndIssuanceService
{
    public function __construct(
        private InvoicePersistenceRepositoryInterface $repository,
        private ?PrefixGeneratorService $prefixGenerator = null,
        private ImmutableInvoiceGuard $immutableGuard = new ImmutableInvoiceGuard(),
        private Fa3SemanticPreFlightValidator $preFlightValidator = new Fa3SemanticPreFlightValidator(),
        private InvoiceTaxSummaryCalculator $calculator = new InvoiceTaxSummaryCalculator(),
        private Fa3XmlSerializerService $xmlSerializer = new Fa3XmlSerializerService(),
        private Fa3XsdValidatorService $xsdValidator = new Fa3XsdValidatorService(),
        private ?PermissionGuard $permissionGuard = null,
        private ?MetadataRepositoryInterface $metadataRepository = null,
        private ?EventDispatcherInterface $eventDispatcher = null,
        private AdvanceOrderAllocationCalculator $advanceAllocator = new AdvanceOrderAllocationCalculator(),
        private ?InvoicePaymentSettlementService $paymentSettlementService = null,
        private BusinessRecordStateLockGuard $stateLockGuard = new BusinessRecordStateLockGuard(),
    ) {
    }

    /**
     * Transitions an invoice to a target workflow status (`verification`, `pending_approval`, `accepted`, `cancelled`).
     *
     * @param array<int, FieldMetadata> $moduleFields
     * @return array<string, mixed>
     */
    public function transitionStatus(
        int $invoiceId,
        InvoiceStatus $targetStatus,
        PermissionContext $context,
        array $moduleFields = [],
    ): array {
        $this->assertWorkflowPermissions($targetStatus, $context);

        $result = $this->repository->runInTransaction(function () use (
            $invoiceId, $targetStatus, $context, $moduleFields
        ): array {
            $invoice = $this->repository->findInvoiceById($invoiceId, true)
                ?? throw RecordNotFoundException::forId('invoices', $invoiceId);
            InvoiceRecordAuthorizationGuard::assertRecordAccessible(
                $invoice, 'invoices', $context, $this->permissionGuard, 'write'
            );
            $currentStatus = (string) ($invoice['invoice_status'] ?? '');
            if ($currentStatus === InvoiceStatus::Accepted->value && $targetStatus === InvoiceStatus::Accepted) {
                throw InvoiceDomainException::immutableRecord((string) ($invoice['invoice_number'] ?? "#{$invoiceId}"));
            }
            $this->immutableGuard->assertUpdateAllowed($invoice, ['invoice_status' => $targetStatus->value]);
            $this->assertDeclarativePicklistTransitionAllowed($invoice, $targetStatus, $context, $moduleFields);
            $invoice['previous_status'] = $currentStatus;

            $lines = $this->repository->findInvoiceLines($invoiceId);
            if ($targetStatus === InvoiceStatus::Verification || $targetStatus === InvoiceStatus::PendingApproval) {
                $this->preFlightValidator->assertValid($invoice, $lines);
            } elseif ($targetStatus === InvoiceStatus::Accepted) {
                return $this->approveAndFreezeXml($invoiceId, $invoice, $lines, $context, $moduleFields);
            }
            $this->repository->updateInvoiceFields($invoiceId, ['invoice_status' => $targetStatus->value]);

            return array_merge($invoice, ['invoice_status' => $targetStatus->value]);
        });

        $this->dispatchTransitionEvents($invoiceId, $targetStatus, $result, $context);

        return $result;
    }

    /** @param array<string, mixed> $result */
    private function dispatchTransitionEvents(
        int $invoiceId, InvoiceStatus $targetStatus, array $result, PermissionContext $context,
    ): void {
        if ($this->eventDispatcher === null) {
            return;
        }
        if ($targetStatus === InvoiceStatus::Accepted) {
            $payableTotal = (string) ($result['grand_total'] ?? '0.00');
            $this->eventDispatcher->dispatch(new InvoiceIssuedEvent(
                $invoiceId, (string) ($result['invoice_number'] ?? ''),
                (string) ($result['invoice_kind'] ?? 'VAT'), (string) ($result['buyer_entity_type'] ?? 'company'),
                (string) ($result['currency'] ?? ''), $payableTotal,
                (string) ($result['ksef_xml_sha256'] ?? ''), max(1, $context->actorUserId),
                !empty($result['order_id']) ? (int) $result['order_id'] : null,
                (string) ($result['invoice_gross_total'] ?? $payableTotal),
            ));
        }
        $this->eventDispatcher->dispatch(new \App\Core\Engine\Domain\Event\RecordUpdatedEvent(
            'invoices', $invoiceId,
            ['invoice_status' => ['old' => $result['previous_status'] ?? null, 'new' => $targetStatus->value]],
            $context,
        ));
    }

    private function assertWorkflowPermissions(InvoiceStatus $targetStatus, PermissionContext $context): void
    {
        if (!$context->isAuthenticated() || $this->permissionGuard === null) {
            throw PermissionDeniedException::superuserRequired('invoices');
        }
        $requiredAction = $targetStatus === InvoiceStatus::Accepted ? 'approve_invoice' : 'edit';
        if (!$this->permissionGuard->canAction($context, $requiredAction, 'invoices')) {
            throw PermissionDeniedException::superuserRequired('invoices');
        }
    }

    /**
     * @param array<string, mixed>      $invoice
     * @param array<int, FieldMetadata> $moduleFields
     */
    private function assertDeclarativePicklistTransitionAllowed(
        array $invoice, InvoiceStatus $targetStatus, PermissionContext $context, array $moduleFields,
    ): void {
        $reason = $this->stateLockGuard->detectMutationBlockReason(
            'invoices', $invoice, 'edit', ['invoice_status' => $targetStatus->value],
            $moduleFields, $context, $this->permissionGuard
        );
        if ($reason === null) {
            return;
        }
        if (str_starts_with($reason, 'STATUS_TRANSITION_PERMISSION_DENIED:')
            || str_starts_with($reason, 'STATUS_UNLOCK_PERMISSION_DENIED:')
        ) {
            throw PermissionDeniedException::superuserRequired('invoices');
        }
        $currentStatus = (string) ($invoice['invoice_status'] ?? InvoiceStatus::Draft->value);
        throw InvoiceDomainException::invalidStatusTransition($currentStatus, $targetStatus->value);
    }

    /**
     * @param array<string, mixed>       $invoice
     * @param list<array<string, mixed>> $lines
     * @param array<int, FieldMetadata>  $moduleFields
     * @return array<string, mixed>
     */
    private function approveAndFreezeXml(
        int $invoiceId, array $invoice, array $lines, PermissionContext $context, array $moduleFields,
    ): array {
        $kind = InvoiceKind::tryFrom((string) ($invoice['invoice_kind'] ?? 'VAT')) ?? InvoiceKind::Vat;
        [$advanceRefs, $advanceBuckets] = $this->resolveSettlementAdvances($invoiceId, $invoice, $kind);
        if ($advanceRefs !== []) {
            $invoice['advance_references'] = $advanceRefs;
        }
        [$summary, $xmlLines, $invoiceGrossTotal] = $this->calculateApprovalSummaryAndXmlLines(
            $invoiceId, $invoice, $lines, $kind, $advanceBuckets
        );
        $payable = BigDecimal::of($summary->payableAfterAdvancesGross);
        if ($kind === InvoiceKind::Advance || $kind === InvoiceKind::AdvanceCorrection) {
            (new AcceptedAdvanceOrderBalanceService($this->repository))->register($invoiceId, $invoice, $payable);
        }

        $assignedNumber = $this->resolveIssuedSeriesNumber($invoice, $moduleFields);
        $invoice['invoice_number'] = $assignedNumber;
        $invoice['grand_total'] = $summary->payableAfterAdvancesGross;
        if ($this->paymentSettlementService !== null) {
            $payCtx = $this->paymentSettlementService->buildFa3PaymentContextForInvoice($invoiceId);
            if (empty($invoice['partial_payments']) && $payCtx['partial_payments'] !== []) {
                $invoice['partial_payments'] = $payCtx['partial_payments'];
            }
            if (empty($invoice['ksef_payment_id']) && $payCtx['ksef_payment_id'] !== null) {
                $invoice['ksef_payment_id'] = $payCtx['ksef_payment_id'];
            }
        }

        $this->preFlightValidator->assertValid($invoice, $xmlLines);

        $compiled = $this->xmlSerializer->serialize($invoice, $xmlLines, $summary);
        $this->xsdValidator->assertValidXml($compiled['xml']);

        $nowStr = (new DateTimeImmutable())->format('Y-m-d H:i:s.u');
        $ksefMode = (string) ($invoice['ksef_issue_mode'] ?? 'outside_ksef');
        $ksefStatus = match (true) {
            $ksefMode === 'outside_ksef' => 'not_applicable',
            in_array($ksefMode, ['offline24', 'offline_unavailable', 'emergency'], true) => 'offline_pending',
            default => 'pending',
        };

        $paidAmount = BigDecimal::of((string) ($invoice['paid_amount'] ?? '0.00'));
        $remaining = $payable->minus($paidAmount);
        if ($remaining->isNegative() && !$payable->isNegative()) {
            $remaining = BigDecimal::zero();
        }

        $changes = [
            'invoice_number' => $assignedNumber, 'invoice_status' => InvoiceStatus::Accepted->value,
            'subtotal' => $summary->subtotalNet, 'discount_total' => $summary->discountTotal,
            'tax_total' => $summary->taxTotal, 'tax_total_pln' => $summary->taxTotalPln,
            'grand_total' => $summary->payableAfterAdvancesGross,
            'remaining_amount' => $remaining->toScale(2, RoundingMode::HalfUp)->__toString(),
            'tax_buckets_json' => json_encode($summary->rateBuckets, JSON_THROW_ON_ERROR),
            'is_split_payment_p18a' => $summary->requiresSplitPaymentMpp
                ? 1 : (int) ($invoice['is_split_payment_p18a'] ?? 0),
            'ksef_xml_sha256' => $compiled['sha256_hex'], 'ksef_sync_status' => $ksefStatus,
            'accepted_at' => $nowStr, 'accepted_by' => max(1, $context->actorUserId), 'is_immutable' => 1,
        ];

        $this->repository->updateInvoiceFields($invoiceId, $changes);
        $this->repository->saveFrozenKsefDocument(
            $invoiceId, $compiled['xml'], $compiled['sha256_hex'], $compiled['sha256_base64url']
        );

        return array_merge($invoice, $changes, [
            'fa3_xml' => $compiled['xml'],
            'xml_sha256_base64url' => $compiled['sha256_base64url'],
            'invoice_gross_total' => $invoiceGrossTotal,
        ]);
    }

    /**
     * @param array<string, mixed>                $invoice
     * @param list<array<string, mixed>>          $lines
     * @param array<string, array<string, mixed>> $advanceBuckets
     * @return array{0: InvoiceTaxSummaryResult, 1: list<array<string, mixed>>, 2: string}
     */
    private function calculateApprovalSummaryAndXmlLines(
        int $invoiceId,
        array $invoice,
        array $lines,
        InvoiceKind $kind,
        array $advanceBuckets,
    ): array {
        $defaultBasis = CalculationBasis::tryFrom((string) ($invoice['calculation_basis'] ?? 'net'))
            ?? CalculationBasis::Net;
        $margin = MarginProcedure::tryFrom((string) ($invoice['margin_procedure'] ?? 'none'))
            ?? MarginProcedure::None;
        $currency = (string) ($invoice['currency'] ?? '');
        $exchangeRate = (string) ($invoice['exchange_rate'] ?? '1.000000');

        $hasBefore = array_any($lines, static fn (array $r): bool => ((int) ($r['is_before_correction'] ?? 0)) === 1);
        if ($kind->isCorrection() && !$hasBefore) {
            $prevId = $this->resolvePrecedingInvoiceId($invoiceId, $invoice);
            $beforeLines = $prevId !== null && $prevId > 0 ? $this->repository->findInvoiceLines($prevId) : [];
            if ($beforeLines !== []) {
                $comp = (new CorrectionComparisonCalculator($this->calculator))
                    ->compare($beforeLines, $lines, $defaultBasis, $currency, $exchangeRate, $margin);

                return [$comp['delta_summary'], $comp['fa3_lines'], $comp['delta_summary']->grandTotalGross];
            }
        }

        $inputs = array_map(
            static fn (array $r): InvoiceLineCalculationInput => InvoiceLineCalculationInput::fromArray(
                $r,
                $defaultBasis
            ),
            $lines
        );
        $advDeducted = (string) ($invoice['advance_deducted_gross'] ?? '0.00');
        $summary = $this->calculator->calculate(
            $inputs, $currency, $exchangeRate, $margin, $advDeducted, $advanceBuckets
        );
        $invoiceGrossTotal = $advanceBuckets === []
            ? $summary->grandTotalGross
            : $this->calculator->calculate($inputs, $currency, $exchangeRate, $margin)->grandTotalGross;

        return [$summary, $summary->calculatedLines, $invoiceGrossTotal];
    }

    /** @param array<string, mixed> $invoice */
    private function resolvePrecedingInvoiceId(int $invoiceId, array $invoice): ?int
    {
        if ($this->repository instanceof SqlInvoicePersistenceRepository) {
            return $this->repository->findPrecedingAcceptedStateInvoiceId($invoiceId, $invoice);
        }

        return !empty($invoice['corrected_invoice_id']) ? (int) $invoice['corrected_invoice_id'] : null;
    }

    /**
     * @param array<string, mixed> $invoice
     * @return array{0: list<array<string, mixed>>, 1: array<string, array<string, string>>}
     */
    private function resolveSettlementAdvances(int $invoiceId, array $invoice, InvoiceKind $kind): array
    {
        if (!$kind->isSettlement()) {
            return [[], []];
        }
        $existingRefs = isset($invoice['advance_references']) && is_array($invoice['advance_references'])
            ? $invoice['advance_references']
            : [];
        $allocRows = $this->repository->findAdvanceAllocationsForSettlement($invoiceId);
        if ($allocRows === []) {
            return [$existingRefs, []];
        }

        $refs = [];
        $pseudoAdvances = [];
        foreach ($allocRows as $row) {
            $rawKsef = !empty($row['live_ksef_no']) ? $row['live_ksef_no'] : ($row['advance_ksef_number'] ?? '');
            $ksefNo = trim((string) $rawKsef) !== '' ? (string) $rawKsef : null;
            $advNo = (string) ($row['advance_invoice_number'] ?? '');
            $refs[] = ['invoice_number' => $advNo, 'ksef_number' => $ksefNo];
            $pseudoAdvances[] = [
                'id' => (int) ($row['advance_invoice_id'] ?? 0), 'invoice_number' => $advNo,
                'ksef_number' => $ksefNo, 'subtotal' => (string) ($row['allocated_net'] ?? '0.00'),
                'tax_total' => (string) ($row['allocated_tax'] ?? '0.00'),
                'grand_total' => (string) ($row['allocated_gross'] ?? '0.00'),
                'tax_buckets_json' => $row['tax_buckets_json'] ?? null,
            ];
        }

        $agg = $kind === InvoiceKind::Settlement
            ? $this->advanceAllocator->aggregatePriorAdvances($pseudoAdvances)
            : ['deducted_buckets' => []];

        return [$refs, $agg['deducted_buckets']];
    }

    /**
     * @param array<string, mixed>      $invoice
     * @param array<int, FieldMetadata> $moduleFields
     */
    private function resolveIssuedSeriesNumber(array $invoice, array $moduleFields): string
    {
        $existing = trim((string) ($invoice['invoice_number'] ?? ''));
        if ($existing !== '' && !str_starts_with(strtoupper($existing), 'DRAFT')) {
            return $existing;
        }

        if ($this->prefixGenerator !== null && $this->metadataRepository !== null) {
            $moduleId = $this->metadataRepository->findModule('invoices')->id;
            $effectiveFields = $moduleFields !== [] ? $moduleFields : $this->metadataRepository->findFields($moduleId);
            $issueDate = $this->parseInvoiceIssueDate((string) ($invoice['issue_date'] ?? ''));
            $allocated = $this->prefixGenerator->allocateSeriesNumber(
                $moduleId, $effectiveFields, $invoice, $issueDate
            );
            if ($allocated !== null && $allocated !== '') {
                return $allocated;
            }
        }

        throw new InvoiceDomainException(
            'Unable to allocate a gapless invoice series number: active prefix rule is missing for module "invoices".',
            ['missing_invoice_series_prefix'],
            422
        );
    }

    private function parseInvoiceIssueDate(string $rawIssueDate): DateTimeImmutable
    {
        $trimmed = trim($rawIssueDate);
        if ($trimmed === '') {
            return new DateTimeImmutable();
        }
        try {
            return new DateTimeImmutable($trimmed);
        } catch (Exception) {
            throw InvoiceDomainException::validationFailed([
                sprintf('invalid_issue_date: Invoice issue_date "%s" is not a valid calendar date.', $trimmed),
            ]);
        }
    }
}
