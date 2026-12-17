<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\PrefixGeneratorService;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Modules\User\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use App\Modules\User\Invoices\Domain\Enum\CalculationBasis;
use App\Modules\User\Invoices\Domain\Enum\InvoiceStatus;
use App\Modules\User\Invoices\Domain\Enum\MarginProcedure;
use App\Modules\User\Invoices\Domain\Event\InvoiceIssuedEvent;
use App\Modules\User\Invoices\Domain\Exception\InvoiceDomainException;
use App\Modules\User\Invoices\Domain\Policy\ImmutableInvoiceGuard;
use App\Modules\User\Invoices\Domain\Repository\InvoicePersistenceRepositoryInterface;
use App\Modules\User\Invoices\Domain\Service\InvoiceTaxSummaryCalculator;
use App\Modules\User\Invoices\Domain\ValueObject\InvoiceLineCalculationInput;
use DateTimeImmutable;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Coordinates the 5-stage Invoice workflow, gapless COMP/PERS series numbering, and FA(3) XML freeze.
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
            $invoiceId,
            $targetStatus,
            $context,
            $moduleFields
        ): array {
            $invoice = $this->repository->findInvoiceById($invoiceId, true);
            if ($invoice === null) {
                throw RecordNotFoundException::forId('invoices', $invoiceId);
            }

            InvoiceRecordAuthorizationGuard::assertRecordAccessible(
                $invoice,
                'invoices',
                $context,
                $this->permissionGuard,
                'write'
            );
            $this->immutableGuard->assertUpdateAllowed($invoice, ['invoice_status' => $targetStatus->value]);

            $lines = $this->repository->findInvoiceLines($invoiceId);
            if ($targetStatus === InvoiceStatus::Verification || $targetStatus === InvoiceStatus::PendingApproval) {
                $this->preFlightValidator->assertValid($invoice, $lines);
                $this->repository->updateInvoiceFields($invoiceId, ['invoice_status' => $targetStatus->value]);

                return array_merge($invoice, ['invoice_status' => $targetStatus->value]);
            }

            if ($targetStatus === InvoiceStatus::Accepted) {
                return $this->approveAndFreezeXml($invoiceId, $invoice, $lines, $context, $moduleFields);
            }

            $this->repository->updateInvoiceFields($invoiceId, ['invoice_status' => $targetStatus->value]);

            return array_merge($invoice, ['invoice_status' => $targetStatus->value]);
        });

        if ($targetStatus === InvoiceStatus::Accepted && $this->eventDispatcher !== null) {
            $this->eventDispatcher->dispatch(new InvoiceIssuedEvent(
                invoiceId: $invoiceId,
                invoiceNumber: (string) ($result['invoice_number'] ?? ''),
                invoiceKind: (string) ($result['invoice_kind'] ?? 'VAT'),
                buyerEntityType: (string) ($result['buyer_entity_type'] ?? 'company'),
                currency: (string) ($result['currency'] ?? ''),
                grandTotal: (string) ($result['grand_total'] ?? '0.00'),
                xmlSha256Hex: (string) ($result['ksef_xml_sha256'] ?? ''),
                actorUserId: max(1, $context->actorUserId),
                orderId: !empty($result['order_id']) ? (int) $result['order_id'] : null,
            ));
        }

        return $result;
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
     * @param array<string, mixed>       $invoice
     * @param list<array<string, mixed>> $lines
     * @param array<int, FieldMetadata>  $moduleFields
     * @return array<string, mixed>
     */
    private function approveAndFreezeXml(
        int $invoiceId,
        array $invoice,
        array $lines,
        PermissionContext $context,
        array $moduleFields,
    ): array {
        $assignedNumber = $this->resolveIssuedSeriesNumber($invoice, $moduleFields);
        $invoice['invoice_number'] = $assignedNumber;

        $this->preFlightValidator->assertValid($invoice, $lines);

        $defaultBasis = CalculationBasis::tryFrom((string) ($invoice['calculation_basis'] ?? 'net'))
            ?? CalculationBasis::Net;
        $margin = MarginProcedure::tryFrom((string) ($invoice['margin_procedure'] ?? 'none'))
            ?? MarginProcedure::None;
        $inputs = array_map(
            static fn(array $row): InvoiceLineCalculationInput => InvoiceLineCalculationInput::fromArray(
                $row,
                $defaultBasis
            ),
            $lines
        );

        $summary = $this->calculator->calculate(
            $inputs,
            (string) ($invoice['currency'] ?? 'PLN'),
            (string) ($invoice['exchange_rate'] ?? '1.000000'),
            $margin,
            (string) ($invoice['advance_deducted_gross'] ?? '0.00'),
        );

        $compiled = $this->xmlSerializer->serialize($invoice, $summary->calculatedLines, $summary);
        $this->xsdValidator->assertValidXml($compiled['xml']);

        $nowStr = (new DateTimeImmutable())->format('Y-m-d H:i:s.u');
        $ksefMode = (string) ($invoice['ksef_issue_mode'] ?? 'outside_ksef');
        $ksefStatus = $ksefMode === 'outside_ksef' ? 'not_applicable' : 'pending';

        $changes = [
            'invoice_number' => $assignedNumber,
            'invoice_status' => InvoiceStatus::Accepted->value,
            'subtotal' => $summary->subtotalNet,
            'discount_total' => $summary->discountTotal,
            'tax_total' => $summary->taxTotal,
            'tax_total_pln' => $summary->taxTotalPln,
            'grand_total' => $summary->payableAfterAdvancesGross,
            'is_split_payment_p18a' => $summary->requiresSplitPaymentMpp
                ? 1
                : (int) ($invoice['is_split_payment_p18a'] ?? 0),
            'ksef_xml_sha256' => $compiled['sha256_hex'],
            'ksef_sync_status' => $ksefStatus,
            'accepted_at' => $nowStr,
            'accepted_by' => max(1, $context->actorUserId),
            'is_immutable' => 1,
        ];

        $this->repository->updateInvoiceFields($invoiceId, $changes);
        $this->repository->saveFrozenKsefDocument(
            $invoiceId,
            $compiled['xml'],
            $compiled['sha256_hex'],
            $compiled['sha256_base64url'],
        );

        return array_merge($invoice, $changes, [
            'fa3_xml' => $compiled['xml'],
            'xml_sha256_base64url' => $compiled['sha256_base64url'],
        ]);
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
            $effectiveFields = $moduleFields !== []
                ? $moduleFields
                : $this->metadataRepository->findFields($moduleId);
            $issueDate = $this->parseInvoiceIssueDate((string) ($invoice['issue_date'] ?? ''));
            $allocated = $this->prefixGenerator->allocateSeriesNumber(
                $moduleId,
                $effectiveFields,
                $invoice,
                $issueDate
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
        } catch (\Exception) {
            throw InvoiceDomainException::validationFailed([
                sprintf('invalid_issue_date: Invoice issue_date "%s" is not a valid calendar date.', $trimmed),
            ]);
        }
    }
}
