<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Integrations\Domain\Contract\ExchangeRatesProviderInterface;
use App\Modules\User\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use App\Modules\User\Invoices\Domain\Enum\CalculationBasis;
use App\Modules\User\Invoices\Domain\Enum\InvoiceKind;
use App\Modules\User\Invoices\Domain\Enum\InvoiceStatus;
use App\Modules\User\Invoices\Domain\Enum\MarginProcedure;
use App\Modules\User\Invoices\Domain\Exception\InvoiceDomainException;
use App\Modules\User\Invoices\Domain\Repository\InvoicePersistenceRepositoryInterface;
use App\Modules\User\Invoices\Domain\Service\InvoiceTaxSummaryCalculator;
use App\Modules\User\Invoices\Domain\ValueObject\InvoiceLineCalculationInput;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;

/**
 * Converts CRM Sales Orders into Draft Sales Invoices exclusively on the CRM tier.
 *
 * Automatically resolves B2B (COMP) vs B2C named consumer (PERS BrakID=1) buyer categories,
 * supports multi-advance chains (ZAL -> ROZ), sets is_shared = 0 (CRM default), and links
 * polymorphic sales_document_ref = 'invoices:{id}' alongside 1:M order_id.
 */
final readonly class OrderToInvoiceConversionService
{
    private InvoicePartySnapshotResolver $partyResolver;

    public function __construct(
        private InvoicePersistenceRepositoryInterface $repository,
        private InvoiceTaxSummaryCalculator $calculator = new InvoiceTaxSummaryCalculator(),
        private ?PermissionGuard $permissionGuard = null,
        ?InvoicePartySnapshotResolver $partyResolver = null,
        private ?ExchangeRatesProviderInterface $exchangeRatesProvider = null,
    ) {
        $this->partyResolver = $partyResolver ?? new InvoicePartySnapshotResolver($repository);
    }

    /**
     * Generates a draft invoice in CRM from an existing CRM order atomically.
     *
     * @param array<string, mixed> $options Optional overrides: invoice_kind, advance_gross_amount, margin_procedure
     * @return array<string, mixed> Created invoice summary including invoice_id and sales_document_ref
     */
    public function generateFromCrmOrder(
        int $orderId,
        PermissionContext $context,
        array $options = [],
        ?AppTier $executionTier = null,
    ): array {
        $effectiveTier = $executionTier ?? AppTier::from('crm');
        if ($effectiveTier !== AppTier::from('crm')) {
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
            $sellerSnapshot = $this->partyResolver->resolveSellerSnapshot($structureId);
            [$lineInputs, $advanceDeducted, $advanceAllocations] = $this->prepareLinesAndAdvances(
                $order,
                $orderLines,
                $kind,
                $basis,
                $options
            );

            $currency = $this->partyResolver->resolveOrderCurrency($order, $options, $sellerSnapshot);
            [$exchangeRate, $rateDate, $rateTableNo] = $this->partyResolver->resolveFiscalExchangeRate(
                $order,
                $options,
                $currency,
                $sellerSnapshot,
                $this->exchangeRatesProvider
            );
            $summary = $this->calculator->calculate($lineInputs, $currency, $exchangeRate, $margin, $advanceDeducted);

            $draftNumber = sprintf('DRAFT-%d-%s', $orderId, strtoupper(bin2hex(random_bytes(3))));
            $invoiceData = $this->buildInvoiceRowData(
                $orderId,
                $order,
                $context,
                $options,
                [
                    'draft_number' => $draftNumber,
                    'kind' => $kind,
                    'buyer_type' => $buyerType,
                    'basis' => $basis,
                    'margin' => $margin,
                    'currency' => $currency,
                    'exchange_rate' => $exchangeRate,
                    'currency_rate_date' => $rateDate,
                    'currency_table_no' => $rateTableNo,
                    'advance_deducted' => $advanceDeducted,
                    'seller' => $sellerSnapshot,
                    'buyer' => $buyerSnapshot,
                    'summary' => $summary,
                ]
            );

            $dbLines = $this->mapComputedLinesForStorage($summary->calculatedLines, $currency);
            $invoiceId = $this->repository->insertInvoiceWithLines($invoiceData, $dbLines);
            if ($advanceAllocations !== []) {
                $this->repository->saveAdvanceAllocations($invoiceId, $advanceAllocations);
            }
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
            ];
        });
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed> $options
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function buildInvoiceRowData(
        int $orderId,
        array $order,
        PermissionContext $context,
        array $options,
        array $meta
    ): array {
        $today = (new DateTimeImmutable())->format('Y-m-d');
        $dueDate = (string) ($options['payment_due_date'] ?? (new DateTimeImmutable('+14 days'))->format('Y-m-d'));
        $seller = is_array($meta['seller']) ? $meta['seller'] : [];
        $buyer = is_array($meta['buyer']) ? $meta['buyer'] : [];
        /** @var \App\Modules\User\Invoices\Domain\ValueObject\InvoiceTaxSummaryResult $summary */
        $summary = $meta['summary'];
        /** @var InvoiceKind $kind */
        $kind = $meta['kind'];
        /** @var \App\Modules\User\Invoices\Domain\Enum\BuyerEntityType $buyerType */
        $buyerType = $meta['buyer_type'];
        /** @var CalculationBasis $basis */
        $basis = $meta['basis'];
        /** @var MarginProcedure $margin */
        $margin = $meta['margin'];

        return [
            'invoice_number' => (string) $meta['draft_number'],
            'subject' => (string) ($order['subject'] ?? ('Order ' . ($order['order_number'] ?? $orderId))),
            'invoice_kind' => $kind->value,
            'invoice_status' => InvoiceStatus::Draft->value,
            'buyer_entity_type' => $buyerType->value,
            'calculation_basis' => $basis->value,
            'structure_id' => $seller['structure_id'] ?? null,
            'company_id' => !empty($order['company_id']) ? (int) $order['company_id'] : null,
            'contact_id' => !empty($order['account_id']) ? (int) $order['account_id'] : null,
            'order_id' => $orderId,
            'issue_date' => (string) ($options['issue_date'] ?? $today),
            'issue_place' => $seller['issue_place'] ?? null,
            'sale_date' => (string) ($options['sale_date'] ?? $today),
            'payment_due_date' => $dueDate,
            'payment_method_code' => (string) ($options['payment_method_code'] ?? '6'),
            'payment_status' => 'unpaid',
            'bank_account_iban' => $seller['iban'] ?? null,
            'currency' => (string) $meta['currency'],
            'currency_id' => (int) ($order['currency_id'] ?? 1),
            'exchange_rate' => (string) $meta['exchange_rate'],
            'currency_rate_date' => $meta['currency_rate_date'] ?? null,
            'currency_table_no' => $meta['currency_table_no'] ?? null,
            'subtotal' => $summary->subtotalNet,
            'discount_total' => $summary->discountTotal,
            'tax_total' => $summary->taxTotal,
            'tax_total_pln' => $summary->taxTotalPln,
            'grand_total' => $summary->payableAfterAdvancesGross,
            'remaining_amount' => $summary->payableAfterAdvancesGross,
            'advance_deducted_gross' => (string) $meta['advance_deducted'],
            'is_split_payment_p18a' => $summary->requiresSplitPaymentMpp ? 1 : 0,
            'margin_procedure' => $margin->value,
            'seller_snapshot_json' => json_encode($seller, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'buyer_snapshot_json' => json_encode($buyer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'tax_buckets_json' => json_encode($summary->rateBuckets, JSON_THROW_ON_ERROR),
            'ksef_issue_mode' => 'outside_ksef',
            'ksef_sync_status' => 'not_applicable',
            'is_immutable' => 0,
            'is_shared' => 0,
            'created_by' => $context->actorUserId > 0 ? $context->actorUserId : (int) ($order['created_by'] ?? 1),
            'owner' => !empty($order['owner']) ? (int) $order['owner'] : max(1, $context->actorUserId),
        ];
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
     * @param array<string, mixed>       $order
     * @param list<array<string, mixed>> $orderLines
     * @param array<string, mixed>       $options
     * @return array{0: list<InvoiceLineCalculationInput>, 1: string, 2: list<array<string, mixed>>}
     */
    private function prepareLinesAndAdvances(
        array $order,
        array $orderLines,
        InvoiceKind $kind,
        CalculationBasis $basis,
        array $options,
    ): array {
        if ($kind === InvoiceKind::Advance) {
            $advanceGross = BigDecimal::of((string) ($options['advance_gross_amount'] ?? $order['grand_total'] ?? '0'));
            $orderGross = BigDecimal::of((string) ($order['grand_total'] ?? '0'));
            $alreadyAdvanced = BigDecimal::of((string) ($order['invoiced_advance_gross'] ?? '0'));

            if (
                $advanceGross->isLessThanOrEqualTo(BigDecimal::zero())
                || $alreadyAdvanced->plus($advanceGross)->isGreaterThan($orderGross)
            ) {
                throw InvoiceDomainException::validationFailed([
                    'invalid_advance_amount: Advance exceeds remaining order balance.',
                ]);
            }

            $defaultTaxPct = isset($orderLines[0]['tax_percent']) ? (string) $orderLines[0]['tax_percent'] : '0.00';
            $defaultTaxCode = isset($orderLines[0]['tax_code']) && $orderLines[0]['tax_code'] !== ''
                ? (string) $orderLines[0]['tax_code']
                : rtrim(rtrim($defaultTaxPct, '0'), '.');

            return [[
                new InvoiceLineCalculationInput(
                    itemName: 'Advance payment for order ' . ($order['order_number'] ?? '#' . $order['id']),
                    quantity: '1',
                    unitPrice: $advanceGross->toScale(2, RoundingMode::HalfUp)->__toString(),
                    taxCode: $defaultTaxCode,
                    taxPercent: $defaultTaxPct,
                    basis: CalculationBasis::Gross,
                ),
            ], '0.00', []];
        }

        $inputs = [];
        foreach ($orderLines as $row) {
            if ($basis === CalculationBasis::Gross && empty($row['unit_price_gross'])) {
                $qty = max(1.0, (float) ($row['quantity'] ?? 1.0));
                $row['unit_price_gross'] = number_format(((float) ($row['gross_amount'] ?? 0.0)) / $qty, 4, '.', '');
            }
            $inputs[] = InvoiceLineCalculationInput::fromArray($row, $basis);
        }

        if ($kind !== InvoiceKind::Settlement) {
            return [$inputs, '0.00', []];
        }

        $priorAdvances = $this->repository->findAcceptedAdvancesForOrder((int) $order['id']);
        $deducted = BigDecimal::zero();
        $allocations = [];
        foreach ($priorAdvances as $adv) {
            $gross = BigDecimal::of((string) ($adv['grand_total'] ?? '0.00'))->toScale(2, RoundingMode::HalfUp);
            $deducted = $deducted->plus($gross);
            $allocations[] = [
                'advance_invoice_id' => (int) $adv['id'],
                'advance_invoice_number' => (string) $adv['invoice_number'],
                'advance_ksef_number' => $adv['ksef_number'] ?? null,
                'allocated_net' => (string) ($adv['subtotal'] ?? '0.00'),
                'allocated_tax' => (string) ($adv['tax_total'] ?? '0.00'),
                'allocated_gross' => $gross->__toString(),
            ];
        }

        return [$inputs, $deducted->toScale(2, RoundingMode::HalfUp)->__toString(), $allocations];
    }

    /**
     * @param list<array<string, mixed>> $calculatedLines
     * @return list<array<string, mixed>>
     */
    private function mapComputedLinesForStorage(array $calculatedLines, string $currency): array
    {
        $rows = [];
        foreach ($calculatedLines as $idx => $line) {
            $rows[] = [
                'item_name' => (string) $line['item_name'],
                'pkwiu' => $line['pkwiu'] ?? null,
                'gtu_code' => $line['gtu_code'] ?? null,
                'calculation_basis' => (string) $line['calculation_basis'],
                'is_before_correction' => !empty($line['is_before_correction']) ? 1 : 0,
                'currency' => $currency,
                'unit' => (string) $line['unit'],
                'quantity' => (string) $line['quantity'],
                'unit_price' => (string) $line['unit_price'],
                'unit_price_gross' => (string) $line['unit_price_gross'],
                'discount_percent' => (string) $line['discount_percent'],
                'discount_amount' => (string) $line['discount_amount'],
                'purchase_cost' => (string) $line['purchase_cost'],
                'net_amount' => (string) $line['net_amount'],
                'tax_percent' => (string) $line['tax_percent'],
                'tax_code' => (string) $line['tax_code'],
                'tax_amount' => (string) $line['tax_amount'],
                'gross_amount' => (string) $line['gross_amount'],
                'sort_order' => ($idx + 1) * 10,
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
        $prevAdvance = BigDecimal::of((string) ($order['invoiced_advance_gross'] ?? '0.00'));
        $added = BigDecimal::of($invoicePayableGross);

        if ($kind === InvoiceKind::Advance) {
            return [
                'sales_document_ref' => $salesDocRef,
                'invoicing_status' => 'partially_invoiced',
                'invoiced_advance_gross' => $prevAdvance->plus($added)->toScale(2, RoundingMode::HalfUp)->__toString(),
            ];
        }

        return [
            'sales_document_ref' => $salesDocRef,
            'invoicing_status' => 'invoiced',
            'invoiced_gross_total' => $prevInvoiced->plus($added)->toScale(2, RoundingMode::HalfUp)->__toString(),
        ];
    }
}
