<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Integrations\Domain\Contract\ExchangeRatesProviderInterface;
use App\Core\Engine\Application\Transformer\CounterpartyRolesTransformer;
use App\Modules\Workspace\Accounting\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\CalculationBasis;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\InvoiceKind;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\InvoiceStatus;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\MarginProcedure;
use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use App\Modules\Workspace\Accounting\Invoices\Domain\Repository\InvoicePersistenceRepositoryInterface;
use App\Modules\Workspace\Accounting\Invoices\Domain\Service\AdvanceOrderAllocationCalculator;
use App\Modules\Workspace\Accounting\Invoices\Domain\Service\InvoiceTaxSummaryCalculator;
use App\Modules\Workspace\Accounting\Invoices\Domain\ValueObject\InvoiceLineCalculationInput;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;

/**
 * Converts CRM Sales Orders (`#69`) into Draft Sales Invoices (`#70`) exclusively on the CRM tier,
 * preserving full relational lineage (`quote_id`, `order_id`, `proforma_id`, `contract_id`, `project_id`,
 * `seller_bank_account_id`) and proportional multi-rate `ZAL -> ROZ` VAT allocations.
 */
final readonly class OrderToInvoiceConversionService
{
    private InvoicePartySnapshotResolver $partyResolver;
    private AdvanceOrderAllocationCalculator $advanceAllocator;

    public function __construct(
        private InvoicePersistenceRepositoryInterface $repository,
        private InvoiceTaxSummaryCalculator $calculator = new InvoiceTaxSummaryCalculator(),
        private ?PermissionGuard $permissionGuard = null,
        ?InvoicePartySnapshotResolver $partyResolver = null,
        private ?ExchangeRatesProviderInterface $exchangeRatesProvider = null,
        ?AdvanceOrderAllocationCalculator $advanceAllocator = null,
    ) {
        $this->partyResolver = $partyResolver ?? new InvoicePartySnapshotResolver($repository);
        $this->advanceAllocator = $advanceAllocator ?? new AdvanceOrderAllocationCalculator($this->calculator);
    }

    /**
     * Generates a draft invoice in CRM from an existing CRM order atomically.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function generateFromCrmOrder(
        int $orderId,
        PermissionContext $context,
        array $options = [],
        ?AppTier $executionTier = null,
    ): array {
        $effectiveTier = $executionTier ?? AppTier::from('workspace');
        if ($effectiveTier !== AppTier::from('workspace')) {
            throw new InvoiceDomainException(
                'Order-to-invoice generation is strictly restricted to the CRM tier.',
                ['crm_tier_required'],
                403
            );
        }
        $this->assertConversionPermission($context);

        return $this->repository->runInTransaction(function () use ($orderId, $context, $options): array {
            $order = $this->repository->findOrderById($orderId, true);
            if ($order === null) {
                throw RecordNotFoundException::forId('orders', $orderId);
            }
            InvoiceRecordAuthorizationGuard::assertRecordAccessible(
                $order,
                'orders',
                $context,
                $this->permissionGuard
            );

            $orderLines = $this->repository->findOrderLines($orderId);
            $kind = InvoiceKind::tryFrom((string) ($options['invoice_kind'] ?? 'VAT')) ?? InvoiceKind::Vat;
            $margin = MarginProcedure::tryFrom((string) ($options['margin_procedure'] ?? 'none'))
                ?? MarginProcedure::None;

            [$buyerType, $basis, $buyerSnapshot] = $this->partyResolver->resolveBuyerProfile($order);
            $structureId = isset($options['structure_id']) ? (int) $options['structure_id'] : null;
            InvoiceRecordAuthorizationGuard::assertStructureAuthorized($structureId, $context, $this->permissionGuard);
            $explicitBankId = isset($options['seller_bank_account_id'])
                ? (int) $options['seller_bank_account_id']
                : null;
            $rawCurrency = (string) ($options['currency'] ?? $order['currency'] ?? '');
            $sellerSnapshot = $this->partyResolver->resolveSellerSnapshot($structureId, $explicitBankId, $rawCurrency);

            $currency = $this->partyResolver->resolveOrderCurrency($order, $options, $sellerSnapshot);
            [$exchangeRate, $rateDate, $rateTableNo] = $this->partyResolver->resolveFiscalExchangeRate(
                $order,
                $options,
                $currency,
                $sellerSnapshot,
                $this->exchangeRatesProvider
            );

            $prepared = $this->prepareLinesAndAdvances(
                $order,
                $orderLines,
                $kind,
                $basis,
                $options,
                $currency,
                $exchangeRate
            );
            $summary = $this->calculator->calculate(
                $prepared['inputs'],
                $currency,
                $exchangeRate,
                $margin,
                $prepared['deducted_gross'],
                $prepared['deducted_buckets']
            );

            $draftNumber = sprintf('DRAFT-%d-%s', $orderId, strtoupper(bin2hex(random_bytes(3))));
            $invoiceData = $this->buildInvoiceRowData($orderId, $order, $context, $options, [
                'draft_number' => $draftNumber,
                'kind' => $kind,
                'buyer_type' => $buyerType,
                'basis' => $basis,
                'margin' => $margin,
                'currency' => $currency,
                'exchange_rate' => $exchangeRate,
                'currency_rate_date' => $rateDate,
                'currency_table_no' => $rateTableNo,
                'advance_deducted' => $prepared['deducted_gross'],
                'order_snapshot_lines' => $prepared['order_snapshot_lines'],
                'order_gross_total' => $prepared['order_gross_total'],
                'seller' => $sellerSnapshot,
                'buyer' => $buyerSnapshot,
                'summary' => $summary,
            ]);

            $dbLines = $this->mapComputedLinesForStorage($summary->calculatedLines, $currency);
            $invoiceId = $this->repository->insertInvoiceWithLines($invoiceData, $dbLines);
            if ($prepared['allocations'] !== []) {
                $this->repository->saveAdvanceAllocations($invoiceId, $prepared['allocations']);
            }
            $priorInvoiced = BigDecimal::of((string) ($order['invoiced_gross_total'] ?? '0.00'));
            $hasExistingInvoice = $priorInvoiced->isPositive() || !empty($order['sales_document_ref']);
            $salesDocRef = 'invoices:' . $invoiceId;
            $orderChanges = $this->buildOrderStateUpdate(
                $order,
                $kind,
                $summary->payableAfterAdvancesGross,
                $salesDocRef
            );
            $this->repository->updateOrderInvoicingState($orderId, $orderChanges);

            return [
                'invoice_id' => $invoiceId,
                'invoice_number' => $draftNumber,
                'invoice_kind' => $kind->value,
                'invoice_status' => InvoiceStatus::Draft->value,
                'buyer_entity_type' => $buyerType->value,
                'is_shared' => 0,
                'sales_document_ref' => $salesDocRef,
                'grand_total' => $summary->payableAfterAdvancesGross,
                'has_existing_invoice' => $hasExistingInvoice,
                'prior_invoiced_gross_total' => $priorInvoiced->toScale(2, RoundingMode::HalfUp)->__toString(),
            ];
        });
    }

    /**
     * @param array<string, mixed>       $order
     * @param list<array<string, mixed>> $orderLines
     * @param array<string, mixed>       $options
     * @return array{
     *     inputs: list<\App\Modules\Workspace\Accounting\Invoices\Domain\ValueObject\InvoiceLineCalculationInput>,
     *     deducted_gross: string,
     *     deducted_buckets: array<string, array<string, string>>,
     *     allocations: list<array<string, mixed>>,
     *     order_snapshot_lines: list<array<string, mixed>>,
     *     order_gross_total: ?string
     * }
     */
    private function prepareLinesAndAdvances(
        array $order,
        array $orderLines,
        InvoiceKind $kind,
        CalculationBasis $basis,
        array $options,
        string $currency,
        string $exchangeRate,
    ): array {
        if ($kind === InvoiceKind::Advance) {
            $allocated = $this->advanceAllocator->allocateAdvance(
                $order,
                $orderLines,
                $basis,
                $options,
                $currency,
                $exchangeRate
            );

            return [
                'inputs' => $allocated['advance_inputs'],
                'deducted_gross' => '0.00',
                'deducted_buckets' => [],
                'allocations' => [],
                'order_snapshot_lines' => $allocated['order_snapshot_lines'],
                'order_gross_total' => $allocated['order_gross_total'],
            ];
        }

        $inputs = $this->advanceAllocator->buildNormalizedOrderInputs($orderLines, $basis);
        if ($kind !== InvoiceKind::Settlement) {
            return [
                'inputs' => $inputs,
                'deducted_gross' => '0.00',
                'deducted_buckets' => [],
                'allocations' => [],
                'order_snapshot_lines' => [],
                'order_gross_total' => null,
            ];
        }

        $priorAdvances = $this->repository->findAcceptedAdvancesForOrder((int) $order['id']);
        $aggregated = $this->advanceAllocator->aggregatePriorAdvances($priorAdvances);

        return [
            'inputs' => $inputs,
            'deducted_gross' => $aggregated['deducted_gross'],
            'deducted_buckets' => $aggregated['deducted_buckets'],
            'allocations' => $aggregated['allocations'],
            'order_snapshot_lines' => [],
            'order_gross_total' => null,
        ];
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed> $options
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function buildInvoiceRowData(
        int $orderId, array $order, PermissionContext $context, array $options, array $meta,
    ): array {
        $today = (new DateTimeImmutable())->format('Y-m-d');
        $dueDate = (string) ($options['payment_due_date'] ?? (new DateTimeImmutable('+14 days'))->format('Y-m-d'));
        $seller = is_array($meta['seller']) ? $meta['seller'] : [];
        $buyer = is_array($meta['buyer']) ? $meta['buyer'] : [];
        /** @var \App\Modules\Workspace\Accounting\Invoices\Domain\ValueObject\InvoiceTaxSummaryResult $summary */
        $summary = $meta['summary'];
        $jsonFlags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE;
        $fk = static fn(string $k): ?int => !empty($order[$k]) ? (int) $order[$k] : null;
        $tp = DocumentCounterpartySnapshotService::buildThirdPartiesList(
            CounterpartyRolesTransformer::decodeSnapshot($order['recipient_snapshot_json'] ?? null) ?: null,
            CounterpartyRolesTransformer::decodeSnapshot($order['payer_snapshot_json'] ?? null) ?: null
        );

        $row = [
            'invoice_number' => (string) $meta['draft_number'], 'draft_code' => (string) $meta['draft_number'],
            'subject' => (string) ($order['subject'] ?? ('Order ' . ($order['order_number'] ?? $orderId))),
            'invoice_kind' => $meta['kind']->value, 'invoice_status' => InvoiceStatus::Draft->value,
            'buyer_entity_type' => $meta['buyer_type']->value, 'calculation_basis' => $meta['basis']->value,
            'structure_id' => $seller['structure_id'] ?? null,
            'company_id' => $fk('company_id'),
            'contact_id' => $fk('contact_id') ?? $fk('account_id'),
            'recipient_company_id' => $fk('recipient_company_id'), 'payer_company_id' => $fk('payer_company_id'),
            'order_id' => $orderId, 'quote_id' => $fk('quote_id'),
            'proforma_id' => !empty($options['proforma_id']) ? (int) $options['proforma_id'] : null,
            'contract_id' => $fk('contract_id'), 'project_id' => $fk('project_id'),
            'seller_bank_account_id' => $seller['bank_account_id'] ?? null,
            'issue_date' => (string) ($options['issue_date'] ?? $today),
            'issue_place' => $seller['issue_place'] ?? null,
            'sale_date' => $this->partyResolver->resolveEffectiveSaleDate($order, $options, $today),
            'payment_due_date' => $dueDate,
            'payment_method_code' => (string) ($options['payment_method_code'] ?? '6'), 'payment_status' => 'unpaid',
            'bank_account_iban' => $seller['iban'] ?? null, 'currency' => (string) $meta['currency'],
            'currency_id' => (int) ($order['currency_id'] ?? 1), 'exchange_rate' => (string) $meta['exchange_rate'],
            'currency_rate_date' => $meta['currency_rate_date'] ?? null,
            'currency_table_no' => $meta['currency_table_no'] ?? null,
            'subtotal' => $summary->subtotalNet, 'discount_total' => $summary->discountTotal,
            'tax_total' => $summary->taxTotal, 'tax_total_pln' => $summary->taxTotalPln,
            'grand_total' => $summary->payableAfterAdvancesGross,
            'remaining_amount' => $summary->payableAfterAdvancesGross,
            'advance_deducted_gross' => (string) $meta['advance_deducted'],
            'order_gross_total' => $meta['order_gross_total'] ?? null,
            'is_split_payment_p18a' => $summary->requiresSplitPaymentMpp ? 1 : 0,
            'is_related_party_tp' => !empty($buyer['is_related_party_tp']) ? 1 : 0,
            'margin_procedure' => $meta['margin']->value,
            'seller_snapshot_json' => json_encode($seller, $jsonFlags),
            'buyer_snapshot_json' => json_encode($buyer, $jsonFlags),
            'recipient_snapshot_json' => $order['recipient_snapshot_json'] ?? null,
            'payer_snapshot_json' => $order['payer_snapshot_json'] ?? null,
            'third_parties_json' => $tp !== [] ? json_encode($tp, $jsonFlags) : null,
            'tax_buckets_json' => json_encode($summary->rateBuckets, JSON_THROW_ON_ERROR),
            'ksef_issue_mode' => 'outside_ksef', 'ksef_sync_status' => 'not_applicable',
            'is_immutable' => 0, 'is_shared' => 0,
            'created_by' => $context->actorUserId > 0 ? $context->actorUserId : (int) ($order['created_by'] ?? 1),
            'owner' => !empty($order['owner']) ? (int) $order['owner'] : max(1, $context->actorUserId),
        ];
        if (!empty($meta['order_snapshot_lines'])) {
            $row['advance_order_snapshot_json'] = json_encode($meta['order_snapshot_lines'], $jsonFlags);
        }

        return $row;
    }

    private function assertConversionPermission(PermissionContext $context): void
    {
        if (!$context->isAuthenticated() || $this->permissionGuard === null) {
            throw PermissionDeniedException::superuserRequired('invoices');
        }
        $canExplicit = $this->permissionGuard->canAction($context, 'generate_invoice_from_order', 'orders');
        $canCreate = $this->permissionGuard->canAction($context, 'create', 'invoices');
        if (!$canExplicit && !$canCreate) {
            throw PermissionDeniedException::superuserRequired('invoices');
        }
    }

    /**
     * @param list<array<string, mixed>> $calculatedLines
     * @return list<array<string, mixed>>
     */
    private function mapComputedLinesForStorage(array $calculatedLines, string $currency): array
    {
        $rows = [];
        foreach ($calculatedLines as $idx => $line) {
            $rawUuid = trim((string) ($line['line_uuid'] ?? $line['unique_line_uuid'] ?? ''));
            $lineUuid = $rawUuid !== '' ? $rawUuid : InvoiceLineCalculationInput::generateLineUuid();
            $rows[] = [
                'item_name' => (string) $line['item_name'], 'sku' => $line['sku'] ?? null, 'line_uuid' => $lineUuid,
                'pkwiu' => $line['pkwiu'] ?? null, 'cn_code' => $line['cn_code'] ?? null,
                'pkob' => $line['pkob'] ?? null, 'gtin_ean' => $line['gtin_ean'] ?? null,
                'gtu_code' => $line['gtu_code'] ?? null, 'procedure_code' => $line['procedure_code'] ?? null,
                'calculation_basis' => (string) $line['calculation_basis'],
                'is_before_correction' => !empty($line['is_before_correction']) ? 1 : 0,
                'is_mpp_annex15' => !empty($line['is_mpp_annex15']) ? 1 : 0,
                'is_margin_line' => !empty($line['is_margin_line']) ? 1 : 0,
                'currency' => $currency, 'unit' => (string) $line['unit'], 'quantity' => (string) $line['quantity'],
                'unit_price' => (string) $line['unit_price'], 'unit_price_gross' => (string) $line['unit_price_gross'],
                'discount_percent' => (string) $line['discount_percent'],
                'discount_amount' => (string) $line['discount_amount'],
                'purchase_cost' => (string) $line['purchase_cost'], 'net_amount' => (string) $line['net_amount'],
                'tax_percent' => (string) $line['tax_percent'], 'tax_code' => (string) $line['tax_code'],
                'oss_vat_rate' => $line['oss_vat_rate'] ?? null, 'tax_amount' => (string) $line['tax_amount'],
                'gross_amount' => (string) $line['gross_amount'], 'sort_order' => ($idx + 1) * 10,
            ];
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    private function buildOrderStateUpdate(
        array $order,
        InvoiceKind $kind,
        string $invoicePayableGross,
        string $salesDocRef,
    ): array {
        $prevInvoiced = BigDecimal::of((string) ($order['invoiced_gross_total'] ?? '0.00'));
        $added = BigDecimal::of($invoicePayableGross);

        if ($kind === InvoiceKind::Advance) {
            return [
                'sales_document_ref' => $salesDocRef,
                'invoicing_status' => 'partially_invoiced',
            ];
        }

        return [
            'sales_document_ref' => $salesDocRef,
            'invoicing_status' => 'invoiced',
            'invoiced_gross_total' => $prevInvoiced->plus($added)->toScale(2, RoundingMode::HalfUp)->__toString(),
        ];
    }
}
