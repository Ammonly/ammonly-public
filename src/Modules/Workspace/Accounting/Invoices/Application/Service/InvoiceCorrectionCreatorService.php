<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Accounting\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\CalculationBasis;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\InvoiceKind;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\InvoiceStatus;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\MarginProcedure;
use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use App\Modules\Workspace\Accounting\Invoices\Domain\Repository\InvoicePersistenceRepositoryInterface;
use App\Modules\Workspace\Accounting\Invoices\Domain\Service\CorrectionComparisonCalculator;
use App\Modules\Workspace\Accounting\Invoices\Domain\Service\InvoiceTaxSummaryCalculator;
use DateTimeImmutable;

/**
 * Generates draft correction invoices (`KOR`, `KOR_ZAL`, `KOR_ROZ`) with paired `StanPrzed=1` and post-correction
 * lines, full correction-chain resolution (`root_invoice_id` + latest accepted correction), parallel draft protection,
 * and automatic `P_15ZK` hydration for advance and settlement corrections.
 */
final readonly class InvoiceCorrectionCreatorService
{
    public function __construct(
        private InvoicePersistenceRepositoryInterface $repository,
        private InvoiceTaxSummaryCalculator $calculator = new InvoiceTaxSummaryCalculator(),
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    /**
     * Creates a draft correction invoice referencing an accepted source invoice.
     *
     * @param list<array<string, mixed>> $correctedTargetLines Desired post-correction lines (StanPrzed = 0)
     * @param array<string, mixed>       $extraOptions         Optional party/period overrides
     * @return array<string, mixed>
     */
    public function createCorrectionDraft(
        int $sourceInvoiceId,
        string $correctionReason,
        array $correctedTargetLines,
        PermissionContext $context,
        int $correctionType = 2,
        array $extraOptions = [],
    ): array {
        $this->assertCorrectionPermissions($context);
        if (trim($correctionReason) === '') {
            throw InvoiceDomainException::validationFailed([
                'missing_correction_reason: Correction reason is required.',
            ]);
        }

        return $this->repository->runInTransaction(function () use (
            $sourceInvoiceId,
            $correctionReason,
            $correctedTargetLines,
            $context,
            $correctionType,
            $extraOptions
        ): array {
            $source = $this->repository->findInvoiceById($sourceInvoiceId, true);
            if ($source === null) {
                throw RecordNotFoundException::forId('invoices', $sourceInvoiceId);
            }
            InvoiceRecordAuthorizationGuard::assertRecordAccessible(
                $source,
                'invoices',
                $context,
                $this->permissionGuard,
                'read'
            );
            if (($source['invoice_status'] ?? '') !== InvoiceStatus::Accepted->value) {
                throw InvoiceDomainException::validationFailed([
                    'source_not_accepted: Only accepted invoices can be corrected.',
                ]);
            }

            $rootInvoiceId = !empty($source['root_invoice_id']) ? (int) $source['root_invoice_id'] : $sourceInvoiceId;
            if ($this->repository->findOpenCorrectionDraftId($rootInvoiceId) !== null) {
                throw new InvoiceDomainException(
                    'An unapproved correction draft already exists for this invoice chain.',
                    ['open_correction_draft_exists'],
                    409
                );
            }

            $latestAcceptedCorrId = $this->repository->findLatestAcceptedCorrectionId($rootInvoiceId);
            $effectiveStateSourceId = $latestAcceptedCorrId ?? $sourceInvoiceId;
            $effectiveStateDoc = $latestAcceptedCorrId !== null
                ? ($this->repository->findInvoiceById($latestAcceptedCorrId) ?? $source)
                : $source;

            $sourceKind = InvoiceKind::tryFrom((string) ($source['invoice_kind'] ?? 'VAT')) ?? InvoiceKind::Vat;
            $targetKind = match ($sourceKind) {
                InvoiceKind::Advance, InvoiceKind::AdvanceCorrection => InvoiceKind::AdvanceCorrection,
                InvoiceKind::Settlement, InvoiceKind::SettlementCorrection => InvoiceKind::SettlementCorrection,
                default => InvoiceKind::Correction,
            };

            $defaultBasis = CalculationBasis::tryFrom((string) ($source['calculation_basis'] ?? 'net'))
                ?? CalculationBasis::Net;
            $margin = MarginProcedure::tryFrom((string) ($source['margin_procedure'] ?? 'none'))
                ?? MarginProcedure::None;

            $rawStateLines = $this->repository->findInvoiceLines($effectiveStateSourceId);
            $currency = (string) ($source['currency'] ?? '');
            $exchangeRate = (string) ($source['exchange_rate'] ?? '1.000000');
            $comparison = (new CorrectionComparisonCalculator($this->calculator))->compare(
                $rawStateLines,
                $correctedTargetLines,
                $defaultBasis,
                $currency,
                $exchangeRate,
                $margin
            );
            $summary = $comparison['delta_summary'];

            $draftNumber = sprintf('DRAFT-KOR-%d-%s', $sourceInvoiceId, strtoupper(bin2hex(random_bytes(2))));
            $invoiceData = $this->buildCorrectionHeader($source, $effectiveStateDoc, $summary, $context, [
                'source_id' => $sourceInvoiceId,
                'root_id' => $rootInvoiceId,
                'target_kind' => $targetKind,
                'basis' => $defaultBasis,
                'margin' => $margin,
                'draft_number' => $draftNumber,
                'reason' => $correctionReason,
                'type' => $correctionType,
                'currency' => $currency,
                'exchange_rate' => $exchangeRate,
                'options' => $extraOptions,
            ]);
            $storageLines = $this->mapLinesForStorage($comparison['after_lines'], $currency);
            $correctionId = $this->repository->insertInvoiceWithLines($invoiceData, $storageLines);

            return [
                'invoice_id' => $correctionId,
                'invoice_number' => $draftNumber,
                'invoice_kind' => $targetKind->value,
                'invoice_status' => InvoiceStatus::Draft->value,
                'corrected_invoice_id' => $sourceInvoiceId,
                'root_invoice_id' => $rootInvoiceId,
                'grand_total_delta' => $summary->grandTotalGross,
                'target_grand_total' => $comparison['after_summary']->grandTotalGross,
                'change_lines' => $comparison['change_lines'],
                'is_shared' => 0,
            ];
        });
    }

    private function assertCorrectionPermissions(PermissionContext $context): void
    {
        if (
            !$context->isAuthenticated()
            || $this->permissionGuard === null
            || (!$this->permissionGuard->canAction($context, 'create_invoice_correction', 'invoices')
                && !$this->permissionGuard->canAction($context, 'create', 'invoices'))
        ) {
            throw PermissionDeniedException::superuserRequired('invoices');
        }
    }

    /**
     * @param array<string, mixed>                                               $source
     * @param array<string, mixed>                                               $effectiveStateDoc
     * @param \App\Modules\Workspace\Accounting\Invoices\Domain\ValueObject\InvoiceTaxSummaryResult $summary
     * @param array<string, mixed>                                               $meta
     * @return array<string, mixed>
     */
    private function buildCorrectionHeader(
        array $source,
        array $effectiveStateDoc,
        object $summary,
        PermissionContext $context,
        array $meta,
    ): array {
        $sourceInvoiceId = (int) $meta['source_id'];
        $rootInvoiceId = (int) $meta['root_id'];
        /** @var InvoiceKind $targetKind */
        $targetKind = $meta['target_kind'];
        /** @var CalculationBasis $defaultBasis */
        $defaultBasis = $meta['basis'];
        /** @var MarginProcedure $margin */
        $margin = $meta['margin'];
        $draftNumber = (string) $meta['draft_number'];
        $correctionReason = (string) $meta['reason'];
        $correctionType = (int) $meta['type'];
        $currency = (string) $meta['currency'];
        $exchangeRate = (string) $meta['exchange_rate'];
        $extraOptions = is_array($meta['options'] ?? null) ? $meta['options'] : [];
        $correctedMeta = [[
            'issue_date' => (string) ($source['issue_date'] ?? date('Y-m-d')),
            'invoice_number' => (string) ($source['invoice_number'] ?? ''),
            'ksef_number' => $source['ksef_number'] ?? null,
        ]];
        $p15Zk = $targetKind->requiresP15Zk()
            ? (string) ($extraOptions['amount_before_correction_p15zk'] ?? $effectiveStateDoc['grand_total'] ?? '0.00')
            : null;

        return [
            'invoice_number' => $draftNumber,
            'draft_code' => $draftNumber,
            'subject' => 'Correction to ' . ($source['invoice_number'] ?? ('#' . $sourceInvoiceId)),
            'invoice_kind' => $targetKind->value,
            'invoice_status' => InvoiceStatus::Draft->value,
            'buyer_entity_type' => (string) ($source['buyer_entity_type'] ?? 'company'),
            'calculation_basis' => $defaultBasis->value,
            'margin_procedure' => $margin->value,
            'structure_id' => $source['structure_id'] ?? null,
            'company_id' => $source['company_id'] ?? null,
            'contact_id' => $source['contact_id'] ?? null,
            'recipient_company_id' => $source['recipient_company_id'] ?? null,
            'payer_company_id' => $source['payer_company_id'] ?? null,
            'order_id' => $source['order_id'] ?? null,
            'proforma_id' => $source['proforma_id'] ?? null,
            'quote_id' => $source['quote_id'] ?? null,
            'contract_id' => $source['contract_id'] ?? null,
            'project_id' => $source['project_id'] ?? null,
            'seller_bank_account_id' => $source['seller_bank_account_id'] ?? null,
            'corrected_invoice_id' => $sourceInvoiceId,
            'root_invoice_id' => $rootInvoiceId,
            'issue_date' => (new DateTimeImmutable())->format('Y-m-d'),
            'issue_place' => $source['issue_place'] ?? null,
            'sale_date' => $source['sale_date'] ?? null,
            'currency' => $currency,
            'currency_id' => (int) ($source['currency_id'] ?? 1),
            'exchange_rate' => $exchangeRate,
            'subtotal' => $summary->subtotalNet,
            'discount_total' => $summary->discountTotal,
            'tax_total' => $summary->taxTotal,
            'tax_total_pln' => $summary->taxTotalPln,
            'grand_total' => $summary->grandTotalGross,
            'remaining_amount' => $summary->grandTotalGross,
            'amount_before_correction_p15zk' => $p15Zk,
            'rate_before_correction_zk' => $targetKind->requiresP15Zk() && $currency !== 'PLN' ? $exchangeRate : null,
            'correction_reason' => trim($correctionReason),
            'correction_type' => in_array($correctionType, [1, 2, 3], true) ? $correctionType : 2,
            'seller_snapshot_json' => $source['seller_snapshot_json'] ?? null,
            'buyer_snapshot_json' => $extraOptions['new_buyer_snapshot_json']
                ?? ($source['buyer_snapshot_json'] ?? null),
            'recipient_snapshot_json' => $source['recipient_snapshot_json'] ?? null,
            'payer_snapshot_json' => $source['payer_snapshot_json'] ?? null,
            'third_parties_json' => $source['third_parties_json'] ?? null,
            'corrected_buyer_snapshot_json' => isset($extraOptions['new_buyer_snapshot_json'])
                ? ($source['buyer_snapshot_json'] ?? null)
                : null,
            'corrected_invoices_json' => json_encode($correctedMeta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'tax_buckets_json' => json_encode($summary->rateBuckets, JSON_THROW_ON_ERROR),
            'ksef_issue_mode' => (string) ($source['ksef_issue_mode'] ?? 'outside_ksef'),
            'ksef_sync_status' => 'not_applicable',
            'is_immutable' => 0,
            'is_shared' => 0,
            'created_by' => max(1, $context->actorUserId),
            'owner' => !empty($source['owner']) ? (int) $source['owner'] : max(1, $context->actorUserId),
        ];
    }

    /**
     * @param list<array<string, mixed>> $calculatedLines
     * @return list<array<string, mixed>>
     */
    private function mapLinesForStorage(array $calculatedLines, string $currency): array
    {
        $rows = [];
        foreach ($calculatedLines as $idx => $line) {
            $rows[] = [
                'item_name' => (string) $line['item_name'],
                'sku' => $line['sku'] ?? null,
                'line_uuid' => $line['line_uuid'] ?? $line['unique_line_uuid'] ?? null,
                'pkwiu' => $line['pkwiu'] ?? null,
                'cn_code' => $line['cn_code'] ?? null,
                'pkob' => $line['pkob'] ?? null,
                'gtin_ean' => $line['gtin_ean'] ?? null,
                'gtu_code' => $line['gtu_code'] ?? null,
                'procedure_code' => $line['procedure_code'] ?? null,
                'calculation_basis' => (string) $line['calculation_basis'],
                'is_before_correction' => 0,
                'is_mpp_annex15' => !empty($line['is_mpp_annex15']) ? 1 : 0,
                'is_margin_line' => !empty($line['is_margin_line']) ? 1 : 0,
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
}
