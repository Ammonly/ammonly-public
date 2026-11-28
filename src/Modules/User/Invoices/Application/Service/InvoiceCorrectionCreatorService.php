<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\User\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use App\Modules\User\Invoices\Domain\Enum\CalculationBasis;
use App\Modules\User\Invoices\Domain\Enum\InvoiceKind;
use App\Modules\User\Invoices\Domain\Enum\InvoiceStatus;
use App\Modules\User\Invoices\Domain\Enum\MarginProcedure;
use App\Modules\User\Invoices\Domain\Exception\InvoiceDomainException;
use App\Modules\User\Invoices\Domain\Repository\InvoicePersistenceRepositoryInterface;
use App\Modules\User\Invoices\Domain\Service\InvoiceTaxSummaryCalculator;
use App\Modules\User\Invoices\Domain\ValueObject\InvoiceLineCalculationInput;
use DateTimeImmutable;

/**
 * Generates draft correction invoices (KOR, KOR_ZAL, KOR_ROZ) with paired StanPrzed=1 and after-correction lines.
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
     * @return array<string, mixed>
     */
    public function createCorrectionDraft(
        int $sourceInvoiceId,
        string $correctionReason,
        array $correctedTargetLines,
        PermissionContext $context,
        int $correctionType = 2,
    ): array {
        if (
            !$context->isAuthenticated()
            || $this->permissionGuard === null
            || (!$this->permissionGuard->canAction($context, 'create_invoice_correction', 'invoices')
                && !$this->permissionGuard->canAction($context, 'create', 'invoices'))
        ) {
            throw PermissionDeniedException::superuserRequired('invoices');
        }

        if (trim($correctionReason) === '') {
            throw InvoiceDomainException::validationFailed([
                'missing_correction_reason: Correction reason is required.',
            ]);
        }

        $source = $this->repository->findInvoiceById($sourceInvoiceId);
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
                'source_not_accepted: Only accepted invoices can be corrected via KOR.',
            ]);
        }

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
        $beforeLines = $this->repository->findInvoiceLines($sourceInvoiceId);
        $lineInputs = $this->buildBeforeAndAfterInputs($beforeLines, $correctedTargetLines, $defaultBasis);

        $currency = (string) ($source['currency'] ?? 'PLN');
        $exchangeRate = (string) ($source['exchange_rate'] ?? '1.000000');
        $summary = $this->calculator->calculate($lineInputs, $currency, $exchangeRate, $margin);

        $draftNumber = sprintf('DRAFT-KOR-%d-%s', $sourceInvoiceId, strtoupper(bin2hex(random_bytes(2))));
        $correctedMeta = [[
            'issue_date' => (string) ($source['issue_date'] ?? date('Y-m-d')),
            'invoice_number' => (string) ($source['invoice_number'] ?? ''),
            'ksef_number' => $source['ksef_number'] ?? null,
        ]];

        $invoiceData = [
            'invoice_number' => $draftNumber,
            'subject' => 'Correction to ' . ($source['invoice_number'] ?? '#' . $sourceInvoiceId),
            'invoice_kind' => $targetKind->value,
            'invoice_status' => InvoiceStatus::Draft->value,
            'buyer_entity_type' => (string) ($source['buyer_entity_type'] ?? 'company'),
            'calculation_basis' => $defaultBasis->value,
            'margin_procedure' => $margin->value,
            'structure_id' => $source['structure_id'] ?? null,
            'company_id' => $source['company_id'] ?? null,
            'contact_id' => $source['contact_id'] ?? null,
            'order_id' => $source['order_id'] ?? null,
            'corrected_invoice_id' => $sourceInvoiceId,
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
            'correction_reason' => trim($correctionReason),
            'correction_type' => in_array($correctionType, [1, 2, 3], true) ? $correctionType : 2,
            'seller_snapshot_json' => $source['seller_snapshot_json'] ?? null,
            'buyer_snapshot_json' => $source['buyer_snapshot_json'] ?? null,
            'corrected_invoices_json' => json_encode($correctedMeta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'tax_buckets_json' => json_encode($summary->rateBuckets, JSON_THROW_ON_ERROR),
            'ksef_issue_mode' => (string) ($source['ksef_issue_mode'] ?? 'outside_ksef'),
            'ksef_sync_status' => 'not_applicable',
            'is_immutable' => 0,
            'is_shared' => 0,
            'created_by' => max(1, $context->actorUserId),
            'owner' => !empty($source['owner']) ? (int) $source['owner'] : max(1, $context->actorUserId),
        ];

        $storageLines = [];
        foreach ($summary->calculatedLines as $idx => $line) {
            $storageLines[] = [
                'item_name' => (string) $line['item_name'],
                'calculation_basis' => (string) $line['calculation_basis'],
                'is_before_correction' => !empty($line['is_before_correction']) ? 1 : 0,
                'currency' => $currency,
                'unit' => (string) $line['unit'],
                'quantity' => (string) $line['quantity'],
                'unit_price' => (string) $line['unit_price'],
                'unit_price_gross' => (string) $line['unit_price_gross'],
                'discount_percent' => (string) $line['discount_percent'],
                'discount_amount' => (string) $line['discount_amount'],
                'net_amount' => (string) $line['net_amount'],
                'tax_percent' => (string) $line['tax_percent'],
                'tax_code' => (string) $line['tax_code'],
                'tax_amount' => (string) $line['tax_amount'],
                'gross_amount' => (string) $line['gross_amount'],
                'sort_order' => ($idx + 1) * 10,
            ];
        }

        $correctionId = $this->repository->insertInvoiceWithLines($invoiceData, $storageLines);

        return [
            'invoice_id' => $correctionId,
            'invoice_number' => $draftNumber,
            'invoice_kind' => $targetKind->value,
            'invoice_status' => InvoiceStatus::Draft->value,
            'grand_total_delta' => $summary->grandTotalGross,
            'is_shared' => 0,
        ];
    }

    /**
     * @param list<array<string, mixed>> $beforeLines
     * @param list<array<string, mixed>> $afterLines
     * @return list<InvoiceLineCalculationInput>
     */
    private function buildBeforeAndAfterInputs(
        array $beforeLines,
        array $afterLines,
        CalculationBasis $defaultBasis,
    ): array {
        $inputs = [];
        foreach ($beforeLines as $before) {
            $before['is_before_correction'] = 1;
            $inputs[] = InvoiceLineCalculationInput::fromArray($before, $defaultBasis);
        }
        foreach ($afterLines as $after) {
            $after['is_before_correction'] = 0;
            $inputs[] = InvoiceLineCalculationInput::fromArray($after, $defaultBasis);
        }

        return $inputs;
    }
}
