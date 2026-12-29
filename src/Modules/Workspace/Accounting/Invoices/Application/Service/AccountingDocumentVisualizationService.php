<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Transformer\CounterpartyRolesTransformer;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Accounting\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use App\Modules\Workspace\Accounting\Invoices\Domain\Repository\InvoicePersistenceRepositoryInterface;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Repository\SqlAccountingDocumentLookupRepository;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Repository\SqlKsefIntegrationConfigReader;
use PDO;

/**
 * Renders HTML/PDF-ready visualizations for CRM Proforma Invoices (`#73`, non-fiscal commercial layout)
 * and Cost Invoices (`#72`, FA(3) XML or manual purchase record).
 */
final readonly class AccountingDocumentVisualizationService
{
    private SqlAccountingDocumentLookupRepository $lookupRepo;
    private InvoicePartySnapshotResolver $partyResolver;

    public function __construct(
        PDO|SqlAccountingDocumentLookupRepository $lookupRepoOrPdo,
        private InvoicePersistenceRepositoryInterface $invoiceRepository,
        private InvoiceVisualizationService $invoiceVisService,
        private ?SqlKsefIntegrationConfigReader $ksefConfigReader = null,
        private ?PermissionGuard $permissionGuard = null,
        private InvoiceVisualizationHtmlRenderer $htmlRenderer = new InvoiceVisualizationHtmlRenderer(),
        ?InvoicePartySnapshotResolver $partyResolver = null,
        ?string $prefix = null,
    ) {
        $this->lookupRepo = $lookupRepoOrPdo instanceof SqlAccountingDocumentLookupRepository
            ? $lookupRepoOrPdo
            : new SqlAccountingDocumentLookupRepository($lookupRepoOrPdo, $prefix);
        $this->partyResolver = $partyResolver ?? new InvoicePartySnapshotResolver($this->invoiceRepository);
    }

    /**
     * @return array{title: string, is_draft: bool, is_margin: bool, html: string, context: array<string, mixed>}
     */
    public function buildProformaVisualization(
        int $proformaId,
        PermissionContext $context,
        string $locale = 'pl',
    ): array {
        $this->assertViewAllowed('proforma_invoices', $context);
        $proforma = $this->lookupRepo->findRecordById('mod_proforma_invoices_records', $proformaId);
        if ($proforma === null) {
            throw RecordNotFoundException::forId('proforma_invoices', $proformaId);
        }
        InvoiceRecordAuthorizationGuard::assertRecordAccessible(
            $proforma, 'proforma_invoices', $context, $this->permissionGuard, 'read'
        );

        $lines = $this->lookupRepo->findInventoryLines('mod_proforma_invoices_line_items', $proformaId);
        $structureId = !empty($proforma['structure_id']) ? (int) $proforma['structure_id'] : null;
        $bankId = !empty($proforma['seller_bank_account_id']) ? (int) $proforma['seller_bank_account_id'] : null;
        $currency = (string) ($proforma['currency'] ?? '');
        $seller = CounterpartyRolesTransformer::decodeSnapshot($proforma['seller_snapshot_json'] ?? null);
        if ($seller === [] || empty($seller['name'])) {
            $seller = $this->partyResolver->resolveSellerSnapshot($structureId, $bankId, $currency);
        }
        [, , $buyer] = $this->partyResolver->resolveBuyerProfile([
            'company_id' => $proforma['company_id'] ?? null,
            'contact_id' => $proforma['contact_id'] ?? null,
            'buyer_entity_type' => $proforma['buyer_entity_type'] ?? null,
            'buyer_snapshot_json' => $proforma['buyer_snapshot_json'] ?? null,
        ]);
        $recipient = CounterpartyRolesTransformer::decodeSnapshot($proforma['recipient_snapshot_json'] ?? null);
        $payer = CounterpartyRolesTransformer::decodeSnapshot($proforma['payer_snapshot_json'] ?? null);

        $heading = InvoiceTranslationResolver::translate('proforma_visualization_heading', 'Proforma Invoice', $locale);
        $subtitle = InvoiceTranslationResolver::translate(
            'proforma_non_accounting_notice',
            'NON-ACCOUNTING COMMERCIAL DOCUMENT (OUTSIDE KSEF)',
            $locale
        );
        $status = strtolower(trim((string) ($proforma['proforma_status'] ?? 'draft')));
        $isDraft = $status === 'draft';
        $number = (string) ($proforma['proforma_number'] ?? ('PRO-' . $proformaId));

        $visContext = [
            'custom_heading' => $heading, 'custom_subtitle' => $subtitle,
            'invoice_number' => $number, 'invoice_kind' => 'PROFORMA', 'invoice_status' => $status,
            'issue_date' => (string) ($proforma['issue_date'] ?? ''),
            'sale_date' => (string) ($proforma['valid_until'] ?? ''),
            'currency' => $currency, 'grand_total' => (string) ($proforma['grand_total'] ?? '0.00'),
            'ksef_number' => '', 'is_draft' => $isDraft, 'is_margin' => false, 'margin_procedure' => 'none',
            'is_split_payment' => false, 'is_reverse_charge' => false, 'is_cash_method' => false,
            'is_self_billing' => false, 'exemption_basis' => $subtitle,
            'seller' => $seller, 'buyer' => $buyer, 'recipient' => $recipient, 'payer' => $payer,
            'lines' => $lines, 'qr_html' => '',
        ];

        return [
            'title' => $heading . ' — ' . $number,
            'is_draft' => $isDraft,
            'is_margin' => false,
            'html' => $this->htmlRenderer->renderDocument($visContext, $locale),
            'context' => $visContext,
        ];
    }

    /**
     * @return array{title: string, is_draft: bool, is_margin: bool, html: string, context: array<string, mixed>}
     */
    public function buildCostInvoiceVisualization(
        int $costInvoiceId,
        PermissionContext $context,
        string $locale = 'pl',
    ): array {
        $this->assertViewAllowed('cost_invoices', $context);
        $row = $this->lookupRepo->findRecordById('mod_cost_invoices_records', $costInvoiceId);
        if ($row === null) {
            throw RecordNotFoundException::forId('cost_invoices', $costInvoiceId);
        }
        InvoiceRecordAuthorizationGuard::assertRecordAccessible(
            $row, 'cost_invoices', $context, $this->permissionGuard, 'read'
        );

        $fa3Xml = trim((string) ($row['fa3_xml'] ?? ''));
        if ($fa3Xml !== '') {
            $integ = $this->ksefConfigReader?->findKsefIntegration(
                !empty($row['structure_id']) ? (int) $row['structure_id'] : null
            );
            $qrBaseUrl = is_array($integ) ? trim((string) ($integ['ksef_qr_base_url'] ?? '')) : '';

            return $this->invoiceVisService->buildVisualizationFromFa3Xml(
                $fa3Xml,
                !empty($row['ksef_number']) ? (string) $row['ksef_number'] : null,
                $locale,
                $qrBaseUrl
            );
        }

        $lines = $this->lookupRepo->findInventoryLines('mod_cost_invoices_line_items', $costInvoiceId);
        $parties = [];
        if (is_string($row['parsed_parties_json'] ?? null) && $row['parsed_parties_json'] !== '') {
            $decoded = json_decode($row['parsed_parties_json'], true);
            $parties = is_array($decoded) ? $decoded : [];
        }
        $seller = is_array($parties['seller'] ?? null) ? $parties['seller'] : [
            'name' => (string) ($row['seller_name'] ?? '-'),
            'nip' => (string) ($row['seller_nip'] ?? ''),
        ];
        $buyer = is_array($parties['buyer'] ?? null) ? $parties['buyer'] : ['name' => '-'];
        $number = (string) ($row['invoice_number'] ?? $row['internal_number'] ?? ('CINV-' . $costInvoiceId));
        $isDraft = strtolower((string) ($row['invoice_status'] ?? 'draft')) === 'draft';

        $visContext = [
            'invoice_number' => $number,
            'invoice_kind' => (string) ($row['invoice_kind'] ?? 'VAT'),
            'invoice_status' => (string) ($row['invoice_status'] ?? 'draft'),
            'issue_date' => (string) ($row['issue_date'] ?? ''),
            'sale_date' => (string) ($row['sale_date'] ?? ''),
            'currency' => (string) ($row['currency'] ?? ''),
            'grand_total' => (string) ($row['grand_total'] ?? '0.00'),
            'ksef_number' => (string) ($row['ksef_number'] ?? ''),
            'is_draft' => $isDraft, 'is_margin' => false, 'margin_procedure' => 'none',
            'is_split_payment' => !empty($row['is_split_payment_p18a']),
            'is_reverse_charge' => false, 'is_cash_method' => false, 'is_self_billing' => false,
            'exemption_basis' => '', 'seller' => $seller, 'buyer' => $buyer, 'lines' => $lines, 'qr_html' => '',
        ];
        $heading = InvoiceTranslationResolver::translate('Invoice Visualization', 'Invoice Visualization', $locale);

        return [
            'title' => $heading . ' — ' . $number,
            'is_draft' => $isDraft,
            'is_margin' => false,
            'html' => $this->htmlRenderer->renderDocument($visContext, $locale),
            'context' => $visContext,
        ];
    }

    private function assertViewAllowed(string $module, PermissionContext $context): void
    {
        if (!$context->isAuthenticated() || $this->permissionGuard === null) {
            throw PermissionDeniedException::superuserRequired($module);
        }
        if (!$this->permissionGuard->canView($context, $module)) {
            throw PermissionDeniedException::superuserRequired($module);
        }
    }
}
