<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\ProformaInvoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Application\Transformer\CounterpartyRolesTransformer;
use App\Core\Settings\Application\Service\DefaultCurrencyResolver;
use App\Modules\Panel\Automation\Integrations\Domain\Contract\ExchangeRatesProviderInterface;
use App\Modules\Workspace\Accounting\InvoicePayments\Application\Service\DocumentLineageSettlementCalculator;
use App\Modules\Workspace\Accounting\InvoicePayments\Infrastructure\Repository\SqlInvoicePaymentSettlementRepository;
use App\Modules\Workspace\Accounting\InvoicePayments\Infrastructure\Repository\SqlPaymentLineAllocationRepository;
use App\Modules\Workspace\Accounting\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\DocumentCounterpartySnapshotService;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\FiscalExchangeRateResolver;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\InvoicePartySnapshotResolver;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\CalculationBasis;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\InvoiceKind;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\InvoiceStatus;
use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use App\Modules\Workspace\Accounting\Invoices\Domain\Repository\InvoicePersistenceRepositoryInterface;
use App\Modules\Workspace\Accounting\Invoices\Domain\Service\AdvanceOrderAllocationCalculator;
use App\Modules\Workspace\Accounting\Invoices\Domain\Service\InvoiceTaxSummaryCalculator;
use App\Modules\Workspace\Accounting\Invoices\Domain\ValueObject\InvoiceLineCalculationInput;
use App\Modules\Workspace\Accounting\Invoices\Domain\ValueObject\InvoiceTaxSummaryResult;
use App\Modules\Workspace\Accounting\ProformaInvoices\Infrastructure\Repository\SqlProformaConversionRepository;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use PDO;

/**
 * Converts a CRM Proforma Invoice (`#73`) into a Draft statutory FA(3) Sales or Advance Invoice (`#70`),
 * preserving full relational lineage and transferring M:M payment allocations from `#74`.
 */
final readonly class ProformaToInvoiceConversionService
{
    private SqlProformaConversionRepository $proformaRepo;
    private InvoicePartySnapshotResolver $partyResolver;
    private AdvanceOrderAllocationCalculator $advanceAllocator;

    public function __construct(
        PDO|SqlProformaConversionRepository $proformaRepoOrPdo,
        private InvoicePersistenceRepositoryInterface $invoiceRepository,
        private InvoiceTaxSummaryCalculator $calculator = new InvoiceTaxSummaryCalculator(),
        private ?PermissionGuard $permissionGuard = null,
        ?InvoicePartySnapshotResolver $partyResolver = null,
        ?AdvanceOrderAllocationCalculator $advanceAllocator = null,
        ?string $prefix = null,
        private ?ExchangeRatesProviderInterface $exchangeRatesProvider = null,
    ) {
        $this->proformaRepo = $proformaRepoOrPdo instanceof SqlProformaConversionRepository
            ? $proformaRepoOrPdo
            : new SqlProformaConversionRepository($proformaRepoOrPdo, $prefix);
        $this->partyResolver = $partyResolver ?? new InvoicePartySnapshotResolver(
            $this->invoiceRepository,
            new FiscalExchangeRateResolver($this->proformaRepo->pdo(), $this->proformaRepo->prefix())
        );
        $this->advanceAllocator = $advanceAllocator ?? new AdvanceOrderAllocationCalculator($this->calculator);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function convertToDraftInvoice(int $proformaId, PermissionContext $context, array $options = []): array
    {
        $this->assertPermissions($context);

        return $this->invoiceRepository->runInTransaction(function () use ($proformaId, $context, $options): array {
            $proforma = $this->loadAndValidateConvertibleProforma($proformaId, $context, $options);
            $lines = $this->proformaRepo->findProformaLines($proformaId);
            $kind = ($options['invoice_kind'] ?? 'VAT') === 'ZAL' ? InvoiceKind::Advance : InvoiceKind::Vat;
            [$buyerType, $inferredBasis, $buyerSnap] = $this->partyResolver->resolveBuyerProfile([
                'company_id' => $proforma['company_id'] ?? null,
                'contact_id' => $proforma['contact_id'] ?? null,
                'buyer_entity_type' => $proforma['buyer_entity_type'] ?? null,
                'buyer_snapshot_json' => $proforma['buyer_snapshot_json'] ?? null,
            ]);
            $basis = CalculationBasis::tryFrom((string) ($proforma['calculation_basis'] ?? '')) ?? $inferredBasis;
            $structureId = !empty($proforma['structure_id']) ? (int) $proforma['structure_id'] : null;
            InvoiceRecordAuthorizationGuard::assertStructureAuthorized($structureId, $context, $this->permissionGuard);
            $rawBankId = $options['seller_bank_account_id'] ?? ($proforma['seller_bank_account_id'] ?? null);
            $bankId = !empty($rawBankId) ? (int) $rawBankId : null;
            $rawCurr = strtoupper(trim((string) ($options['currency'] ?? $proforma['currency'] ?? '')));
            $currency = $rawCurr !== ''
                ? $rawCurr
                : DefaultCurrencyResolver::resolve($this->proformaRepo->pdo(), $this->proformaRepo->prefix());
            $sellerSnap = $this->partyResolver->resolveSellerSnapshot($structureId, $bankId, $currency);
            [$exchangeRate, $rateDate, $rateTableNo] = $this->partyResolver->resolveFiscalExchangeRate(
                $proforma,
                $options,
                $currency,
                $sellerSnap,
                $this->exchangeRatesProvider
            );

            [$inputs, $orderSnapLines, $orderGrossTotal] = $this->prepareInvoiceInputs(
                $proforma, $lines, $kind, $basis, $options, $currency, $exchangeRate
            );
            $summary = $this->calculator->calculate($inputs, $currency, $exchangeRate);
            $draftNo = sprintf('DRAFT-PRO%d-%s', $proformaId, strtoupper(bin2hex(random_bytes(3))));

            $invRow = $this->buildInvoiceHeader($proformaId, $proforma, $context, $options, [
                'draft_no' => $draftNo, 'kind' => $kind, 'buyer_type' => $buyerType, 'basis' => $basis,
                'currency' => $currency, 'exchange_rate' => $exchangeRate, 'currency_rate_date' => $rateDate,
                'currency_table_no' => $rateTableNo, 'seller' => $sellerSnap,
                'buyer' => $buyerSnap, 'summary' => $summary, 'order_snapshot_lines' => $orderSnapLines,
                'order_gross_total' => $orderGrossTotal, 'paid_amount' => '0.00',
                'remaining_amount' => $summary->payableAfterAdvancesGross,
                'payment_status' => 'unpaid', 'paid_date' => null,
            ]);
            $invoiceId = $this->invoiceRepository->insertInvoiceWithLines(
                $invRow,
                $this->mapLinesForStorage($summary->calculatedLines, $currency)
            );
            $this->proformaRepo->markProformaConverted($proformaId, $invoiceId);

            [$carriedPaid, $payStatus] = $this->reconcileLineageBalanceForConvertedInvoice($invoiceId);

            return [
                'invoice_id' => $invoiceId, 'invoice_number' => $draftNo, 'invoice_kind' => $kind->value,
                'invoice_status' => InvoiceStatus::Draft->value, 'proforma_id' => $proformaId,
                'grand_total' => $summary->payableAfterAdvancesGross,
                'carried_paid_amount' => $carriedPaid, 'payment_status' => $payStatus,
            ];
        });
    }

    private function assertPermissions(PermissionContext $context): void
    {
        if (!$context->isAuthenticated() || $this->permissionGuard === null) {
            throw PermissionDeniedException::superuserRequired('invoices');
        }
        $canConvert = $this->permissionGuard->canAction($context, 'convert_proforma_to_invoice', 'proforma_invoices');
        if (!$canConvert && !$this->permissionGuard->canAction($context, 'create', 'invoices')) {
            throw PermissionDeniedException::superuserRequired('invoices');
        }
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function loadAndValidateConvertibleProforma(
        int $proformaId,
        PermissionContext $context,
        array $options,
    ): array {
        $proforma = $this->proformaRepo->findProformaForUpdate($proformaId);
        if ($proforma === null) {
            throw RecordNotFoundException::forId('proforma_invoices', $proformaId);
        }
        InvoiceRecordAuthorizationGuard::assertRecordAccessible(
            $proforma, 'proforma_invoices', $context, $this->permissionGuard, 'write'
        );
        if (strtolower(trim((string) ($proforma['proforma_status'] ?? 'draft'))) === 'cancelled') {
            throw InvoiceDomainException::validationFailed([
                'proforma_cancelled: Cancelled proforma documents cannot be converted into fiscal invoices.',
            ]);
        }
        if (!empty($proforma['converted_invoice_id']) && ($options['invoice_kind'] ?? 'VAT') !== 'ZAL') {
            throw new InvoiceDomainException(
                'Proforma has already been converted to a sales invoice.', ['proforma_already_converted'], 409
            );
        }

        return $proforma;
    }

    /**
     * @param array<string, mixed>       $proforma
     * @param list<array<string, mixed>> $lines
     * @param array<string, mixed>       $options
     * @return array{0: list<InvoiceLineCalculationInput>, 1: list<array<string, mixed>>, 2: ?string}
     */
    private function prepareInvoiceInputs(
        array $proforma,
        array $lines,
        InvoiceKind $kind,
        CalculationBasis $basis,
        array $options,
        string $currency,
        string $exchangeRate,
    ): array {
        if ($kind !== InvoiceKind::Advance) {
            return [$this->advanceAllocator->buildNormalizedOrderInputs($lines, $basis), [], null];
        }
        $eff = $options;
        $paid = BigDecimal::of((string) ($proforma['paid_amount'] ?? '0.00'));
        if (empty($eff['advance_gross_amount']) && empty($eff['advance_percentage']) && $paid->isPositive()) {
            $eff['advance_gross_amount'] = (string) $proforma['paid_amount'];
        }
        $orderRef = [
            'id' => (int) ($proforma['order_id'] ?? $proforma['id']),
            'order_number' => (string) ($proforma['proforma_number'] ?? $proforma['id']),
            'grand_total' => (string) ($proforma['grand_total'] ?? '0.00'),
        ];
        $alloc = $this->advanceAllocator->allocateAdvance($orderRef, $lines, $basis, $eff, $currency, $exchangeRate);

        return [$alloc['advance_inputs'], $alloc['order_snapshot_lines'], $alloc['order_gross_total']];
    }

    /**
     * Evaluates and persists non-duplicating lineage payment rollup (`Proforma -> Invoice`, FIFO across `ZAL`s).
     *
     * @return array{0: string, 1: string}
     */
    private function reconcileLineageBalanceForConvertedInvoice(int $invoiceId): array
    {
        $pdo = $this->proformaRepo->pdo();
        $pfx = $this->proformaRepo->prefix();
        $settleRepo = new SqlInvoicePaymentSettlementRepository($pdo, $pfx);
        $lineRepo = new SqlPaymentLineAllocationRepository($pdo, $pfx);
        $calc = new DocumentLineageSettlementCalculator($settleRepo, $lineRepo);
        $calc->syncDocumentAndDownstreamBalances('invoices', $invoiceId);

        $inv = $this->invoiceRepository->findInvoiceById($invoiceId);
        if ($inv === null) {
            return ['0.00', 'unpaid'];
        }
        $eval = $calc->evaluateDocument('invoices', $invoiceId, $inv);

        return [$eval['paid_amount']->__toString(), $eval['payment_status']];
    }

    /**
     * @param array<string, mixed> $proforma
     * @param array<string, mixed> $options
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function buildInvoiceHeader(
        int $proformaId,
        array $proforma,
        PermissionContext $context,
        array $options,
        array $meta,
    ): array {
        $today = (new DateTimeImmutable())->format('Y-m-d');
        $due = (string) ($options['payment_due_date'] ?? (new DateTimeImmutable('+14 days'))->format('Y-m-d'));
        /** @var InvoiceTaxSummaryResult $summary */
        $summary = $meta['summary'];
        $seller = is_array($meta['seller']) ? $meta['seller'] : [];
        $buyer = is_array($meta['buyer']) ? $meta['buyer'] : [];
        $jsonFlags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE;
        $fk = static fn(string $k): ?int => !empty($proforma[$k]) ? (int) $proforma[$k] : null;
        $actor = max(1, $context->actorUserId);

        $row = [
            'invoice_number' => (string) $meta['draft_no'], 'draft_code' => (string) $meta['draft_no'],
            'subject' => (string) ($proforma['subject'] ?? ('Proforma ' . $proforma['proforma_number'])),
            'invoice_kind' => $meta['kind']->value, 'invoice_status' => InvoiceStatus::Draft->value,
            'buyer_entity_type' => $meta['buyer_type']->value, 'calculation_basis' => $meta['basis']->value,
            'structure_id' => $seller['structure_id'] ?? null, 'proforma_id' => $proformaId,
            'company_id' => $fk('company_id'), 'contact_id' => $fk('contact_id'),
            'recipient_company_id' => $fk('recipient_company_id'), 'payer_company_id' => $fk('payer_company_id'),
            'quote_id' => $fk('quote_id'), 'order_id' => $fk('order_id'),
            'contract_id' => $fk('contract_id'), 'project_id' => $fk('project_id'),
            'seller_bank_account_id' => $seller['bank_account_id'] ?? null,
            'issue_date' => (string) ($options['issue_date'] ?? $today),
            'issue_place' => $seller['issue_place'] ?? null,
            'sale_date' => $this->partyResolver->resolveEffectiveSaleDate($proforma, $options, $today),
            'payment_due_date' => $due,
            'payment_method_code' => (string) ($proforma['payment_method_code'] ?? '6'),
            'payment_status' => (string) $meta['payment_status'], 'paid_date' => $meta['paid_date'],
            'paid_amount' => (string) $meta['paid_amount'], 'remaining_amount' => (string) $meta['remaining_amount'],
            'bank_account_iban' => $seller['iban'] ?? null, 'currency' => (string) $meta['currency'],
            'currency_id' => (int) ($proforma['currency_id'] ?? 1), 'exchange_rate' => (string) $meta['exchange_rate'],
            'currency_rate_date' => $meta['currency_rate_date'] ?? null,
            'currency_table_no' => $meta['currency_table_no'] ?? null,
            'subtotal' => $summary->subtotalNet, 'discount_total' => $summary->discountTotal,
            'tax_total' => $summary->taxTotal, 'tax_total_pln' => $summary->taxTotalPln,
            'grand_total' => $summary->payableAfterAdvancesGross,
            'order_gross_total' => $meta['order_gross_total'] ?? null,
            'is_split_payment_p18a' => $summary->requiresSplitPaymentMpp ? 1 : 0,
            'seller_snapshot_json' => json_encode($seller, $jsonFlags),
            'buyer_snapshot_json' => json_encode($buyer, $jsonFlags),
            'recipient_snapshot_json' => $proforma['recipient_snapshot_json'] ?? null,
            'payer_snapshot_json' => $proforma['payer_snapshot_json'] ?? null,
            'third_parties_json' => ($tp = DocumentCounterpartySnapshotService::buildThirdPartiesList(
                CounterpartyRolesTransformer::decodeSnapshot($proforma['recipient_snapshot_json'] ?? null) ?: null,
                CounterpartyRolesTransformer::decodeSnapshot($proforma['payer_snapshot_json'] ?? null) ?: null
            )) !== [] ? json_encode($tp, $jsonFlags) : null,
            'tax_buckets_json' => json_encode($summary->rateBuckets, JSON_THROW_ON_ERROR),
            'ksef_issue_mode' => 'outside_ksef', 'ksef_sync_status' => 'not_applicable',
            'is_immutable' => 0, 'is_shared' => 0, 'created_by' => $actor,
            'owner' => !empty($proforma['owner']) ? (int) $proforma['owner'] : $actor,
        ];
        if (!empty($meta['order_snapshot_lines'])) {
            $row['advance_order_snapshot_json'] = json_encode($meta['order_snapshot_lines'], $jsonFlags);
        }

        return $row;
    }

    /**
     * @param list<array<string, mixed>> $calculatedLines
     * @return list<array<string, mixed>>
     */
    private function mapLinesForStorage(array $calculatedLines, string $currency): array
    {
        $rows = [];
        foreach ($calculatedLines as $idx => $l) {
            $lineUuid = trim((string) ($l['line_uuid'] ?? $l['unique_line_uuid'] ?? ''));
            if ($lineUuid === '') {
                $lineUuid = InvoiceLineCalculationInput::generateLineUuid();
            }
            $rows[] = [
                'item_name' => (string) $l['item_name'], 'sku' => $l['sku'] ?? null, 'line_uuid' => $lineUuid,
                'pkwiu' => $l['pkwiu'] ?? null,
                'cn_code' => $l['cn_code'] ?? null, 'pkob' => $l['pkob'] ?? null, 'gtin_ean' => $l['gtin_ean'] ?? null,
                'gtu_code' => $l['gtu_code'] ?? null, 'procedure_code' => $l['procedure_code'] ?? null,
                'calculation_basis' => (string) $l['calculation_basis'],
                'is_mpp_annex15' => !empty($l['is_mpp_annex15']) ? 1 : 0, 'currency' => $currency,
                'unit' => (string) $l['unit'], 'quantity' => (string) $l['quantity'],
                'unit_price' => (string) $l['unit_price'], 'unit_price_gross' => (string) $l['unit_price_gross'],
                'discount_percent' => (string) $l['discount_percent'],
                'discount_amount' => (string) $l['discount_amount'],
                'purchase_cost' => (string) $l['purchase_cost'], 'net_amount' => (string) $l['net_amount'],
                'tax_percent' => (string) $l['tax_percent'], 'tax_code' => (string) $l['tax_code'],
                'tax_amount' => (string) $l['tax_amount'], 'gross_amount' => (string) $l['gross_amount'],
                'sort_order' => ($idx + 1) * 10,
            ];
        }

        return $rows;
    }
}
