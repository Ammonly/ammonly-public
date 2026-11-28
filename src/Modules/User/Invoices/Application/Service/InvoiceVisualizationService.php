<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Modules\User\Invoices\Domain\Enum\InvoiceStatus;
use App\Modules\User\Invoices\Domain\Enum\MarginProcedure;
use App\Modules\User\Invoices\Domain\Repository\InvoicePersistenceRepositoryInterface;

/**
 * Compiles 100% XML-faithful "Invoice Visualization" ("Wizualizacja faktury") HTML & structured context.
 *
 * Replaces legacy "invoice printout" terminology, enforces draft watermarks on unapproved documents,
 * hides net/VAT columns on PMarzy margin invoices, and embeds KSeF 2.0 QR verification codes.
 */
final readonly class InvoiceVisualizationService
{
    private const string LABEL_VISUALIZATION = 'Invoice Visualization';

    public function __construct(
        private InvoicePersistenceRepositoryInterface $repository,
        private Fa3XmlParserService $xmlParser = new Fa3XmlParserService(),
        private KsefQrCodeBuilderService $qrBuilder = new KsefQrCodeBuilderService(),
        private ?\App\Core\Engine\Application\Security\PermissionGuard $permissionGuard = null,
    ) {
    }

    /**
     * Renders an Invoice Visualization for a CRM sales invoice (#70).
     *
     * @param array<string, mixed> $qrOptions
     * @return array{title: string, is_draft: bool, is_margin: bool, html: string, context: array<string, mixed>}
     */
    public function buildSalesInvoiceVisualization(
        int $invoiceId,
        string $locale = 'pl',
        array $qrOptions = [],
        ?\App\Core\Engine\Domain\Model\PermissionContext $context = null,
        ?\App\Core\Engine\Application\Security\PermissionGuard $permissionGuard = null,
    ): array {
        $effectiveGuard = $permissionGuard ?? $this->permissionGuard;
        if (
            $context === null
            || !$context->isAuthenticated()
            || $effectiveGuard === null
            || (!$effectiveGuard->canView($context, 'invoices')
                && !$effectiveGuard->canAction($context, 'visualize_invoice', 'invoices'))
        ) {
            throw \App\Core\Engine\Domain\Exception\PermissionDeniedException::superuserRequired('invoices');
        }

        $invoice = $this->repository->findInvoiceById($invoiceId);
        if ($invoice === null) {
            throw RecordNotFoundException::forId('invoices', $invoiceId);
        }
        \App\Modules\User\Invoices\Application\Security\InvoiceRecordAuthorizationGuard::assertRecordAccessible(
            $invoice,
            'invoices',
            $context,
            $effectiveGuard,
            'read'
        );

        $ksefDoc = $this->repository->findKsefDocument($invoiceId);
        if ($ksefDoc !== null && !empty($ksefDoc['xml_sha256_base64url'])) {
            $qrOptions['xml_sha256_base64url'] ??= (string) $ksefDoc['xml_sha256_base64url'];
        }
        $qrOptions['locale'] = $locale;

        $isAccepted = ($invoice['invoice_status'] ?? '') === InvoiceStatus::Accepted->value;
        $parsedXml = ($isAccepted && $ksefDoc !== null && !empty($ksefDoc['fa3_xml']))
            ? $this->xmlParser->parse((string) $ksefDoc['fa3_xml'])
            : null;

        $lines = $parsedXml !== null
            ? $parsedXml['lines']
            : $this->repository->findInvoiceLines($invoiceId);
        $seller = $parsedXml['seller'] ?? $this->decodeParty($invoice['seller_snapshot_json'] ?? null);
        $buyer = $parsedXml['buyer'] ?? $this->decodeParty($invoice['buyer_snapshot_json'] ?? null);

        $margin = MarginProcedure::tryFrom((string) ($invoice['margin_procedure'] ?? 'none')) ?? MarginProcedure::None;
        $isMargin = $margin->isMarginActive() || !empty($parsedXml['is_margin_scheme']);
        $qrHtml = $isAccepted ? $this->qrBuilder->renderQrBlockHtml($invoice, $qrOptions) : '';

        $context = [
            'invoice_number' => (string) ($parsedXml['invoice_number'] ?? $invoice['invoice_number'] ?? ''),
            'invoice_kind' => (string) ($parsedXml['invoice_kind'] ?? $invoice['invoice_kind'] ?? 'VAT'),
            'invoice_status' => (string) ($invoice['invoice_status'] ?? 'draft'),
            'issue_date' => (string) ($parsedXml['issue_date'] ?? $invoice['issue_date'] ?? ''),
            'sale_date' => (string) ($parsedXml['sale_date'] ?? $invoice['sale_date'] ?? ''),
            'currency' => (string) ($parsedXml['currency'] ?? $invoice['currency'] ?? 'PLN'),
            'grand_total' => (string) ($parsedXml['grand_total'] ?? $invoice['grand_total'] ?? '0.00'),
            'ksef_number' => (string) ($invoice['ksef_number'] ?? ''),
            'is_draft' => !$isAccepted,
            'is_margin' => $isMargin,
            'margin_procedure' => $margin->value,
            'is_split_payment' => ((int) ($invoice['is_split_payment_p18a'] ?? 0)) === 1,
            'seller' => $seller,
            'buyer' => $buyer,
            'lines' => $lines,
            'qr_html' => $qrHtml,
        ];

        $titlePrefix = InvoiceTranslationResolver::translate(
            self::LABEL_VISUALIZATION,
            self::LABEL_VISUALIZATION,
            $locale
        );

        return [
            'title' => $titlePrefix . ' — ' . $context['invoice_number'],
            'is_draft' => !$isAccepted,
            'is_margin' => $isMargin,
            'html' => $this->renderVisualizationDocumentHtml($context, $locale),
            'context' => $context,
        ];
    }

    /**
     * Renders a local Invoice Visualization directly from a Subject2 FA(3) XML document (#72 Purchase Invoices).
     *
     * @return array{title: string, is_draft: bool, is_margin: bool, html: string, context: array<string, mixed>}
     */
    public function buildVisualizationFromFa3Xml(
        string $fa3Xml,
        ?string $ksefNumber = null,
        string $locale = 'pl',
        string $qrBaseUrl = '',
    ): array {
        $parsed = $this->xmlParser->parse($fa3Xml);
        $rawHash = hash('sha256', $fa3Xml, true);
        $hashB64Url = rtrim(strtr(base64_encode($rawHash), '+/', '-_'), '=');

        $pseudoInvoice = [
            'invoice_number' => $parsed['invoice_number'],
            'issue_date' => $parsed['issue_date'],
            'ksef_number' => $ksefNumber,
            'seller' => $parsed['seller'],
        ];
        $qrHtml = $this->qrBuilder->renderQrBlockHtml($pseudoInvoice, [
            'qr_base_url' => $qrBaseUrl,
            'xml_sha256_base64url' => $hashB64Url,
            'locale' => $locale,
        ]);

        $context = [
            'invoice_number' => (string) $parsed['invoice_number'],
            'invoice_kind' => (string) $parsed['invoice_kind'],
            'invoice_status' => 'accepted',
            'issue_date' => (string) $parsed['issue_date'],
            'sale_date' => (string) $parsed['sale_date'],
            'currency' => (string) $parsed['currency'],
            'grand_total' => (string) $parsed['grand_total'],
            'ksef_number' => (string) ($ksefNumber ?? ''),
            'is_draft' => false,
            'is_margin' => !empty($parsed['is_margin_scheme']),
            'margin_procedure' => !empty($parsed['is_margin_scheme']) ? 'used_goods' : 'none',
            'is_split_payment' => !empty($parsed['is_split_payment_p18a']),
            'seller' => $parsed['seller'],
            'buyer' => $parsed['buyer'],
            'lines' => $parsed['lines'],
            'qr_html' => $qrHtml,
        ];

        $titlePrefix = InvoiceTranslationResolver::translate(
            self::LABEL_VISUALIZATION,
            self::LABEL_VISUALIZATION,
            $locale
        );

        return [
            'title' => $titlePrefix . ' — ' . $context['invoice_number'],
            'is_draft' => false,
            'is_margin' => $context['is_margin'],
            'html' => $this->renderVisualizationDocumentHtml($context, $locale),
            'context' => $context,
        ];
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function renderVisualizationDocumentHtml(array $ctx, string $locale): string
    {
        $heading = $this->esc(
            InvoiceTranslationResolver::translate(self::LABEL_VISUALIZATION, self::LABEL_VISUALIZATION, $locale)
        );
        $subtitle = $this->esc(
            InvoiceTranslationResolver::translate(
                'invoice_visualization_subtitle',
                'Structured e-Invoice FA(3)',
                $locale
            )
        );
        $watermark = $ctx['is_draft']
            ? sprintf(
                '<p class="invoice-draft-banner">%s</p>',
                $this->esc(InvoiceTranslationResolver::translate('invoice_draft_watermark', 'DRAFT', $locale))
            )
            : '';

        $sellerHtml = $this->renderPartyBox('Seller', (array) $ctx['seller']);
        $buyerHtml = $this->renderPartyBox('Buyer', (array) $ctx['buyer']);
        $tableHtml = $this->renderLinesTable(
            (array) $ctx['lines'],
            (bool) $ctx['is_margin'],
            (string) $ctx['currency']
        );
        $notices = $this->renderStatutoryNotices($ctx, $locale);

        return sprintf(
            '<article class="ammonly-invoice-visualization">'
            . '%s'
            . '<header class="invoice-vis-header">'
            . '<section class="invoice-vis-title"><h1>%s</h1><p>%s</p></section>'
            . '<section class="invoice-vis-meta"><strong>%s</strong><span>%s | %s</span></section>'
            . '</header>'
            . '<section class="invoice-vis-parties">%s%s</section>'
            . '%s'
            . '<footer class="invoice-vis-total">%s %s</footer>'
            . '%s%s'
            . '</article>',
            $watermark,
            $heading,
            $subtitle,
            $this->esc((string) $ctx['invoice_number']),
            $this->esc((string) $ctx['invoice_kind']),
            $this->esc((string) $ctx['issue_date']),
            $sellerHtml,
            $buyerHtml,
            $tableHtml,
            $this->esc((string) $ctx['grand_total']),
            $this->esc((string) $ctx['currency']),
            $notices,
            (string) $ctx['qr_html']
        );
    }

    /**
     * @param array<string, mixed> $party
     */
    private function renderPartyBox(string $roleTitle, array $party): string
    {
        $nipLine = !empty($party['nip'])
            ? '<span class="invoice-vis-nip">NIP: ' . $this->esc((string) $party['nip']) . '</span>'
            : '';
        $addr = trim(((string) ($party['address_line_1'] ?? '')) . ' ' . ((string) ($party['address_line_2'] ?? '')));

        return sprintf(
            '<section class="invoice-vis-party-card">'
            . '<h2 class="invoice-vis-party-role">%s</h2>'
            . '<p class="invoice-vis-party-name">%s</p>%s'
            . '<p class="invoice-vis-party-addr">%s</p></section>',
            $this->esc($roleTitle),
            $this->esc((string) ($party['name'] ?? '-')),
            $nipLine,
            $this->esc($addr)
        );
    }

    /**
     * @param list<array<string, mixed>> $lines
     */
    private function renderLinesTable(array $lines, bool $isMargin, string $currency): string
    {
        $safeCurr = $this->esc($currency);
        $headers = $isMargin
            ? '<th>#</th><th>Item</th><th>Qty</th><th>Unit</th><th>Gross (' . $safeCurr . ')</th>'
            : '<th>#</th><th>Item</th><th>Qty</th><th>Unit</th><th>Net</th>'
                . '<th>VAT</th><th>Gross (' . $safeCurr . ')</th>';

        $rowsHtml = '';
        foreach ($lines as $idx => $line) {
            $prefix = !empty($line['is_before_correction']) ? '[Before] ' : '';
            $name = $this->esc($prefix . (string) ($line['item_name'] ?? ''));
            $qty = $this->esc((string) ($line['quantity'] ?? '1'));
            $unit = $this->esc((string) ($line['unit'] ?? 'pcs'));
            $gross = $this->esc((string) ($line['gross_amount'] ?? $line['net_amount'] ?? '0.00'));

            if ($isMargin) {
                $rowsHtml .= "<tr><td>" . ($idx + 1) . "</td><td>{$name}</td><td>{$qty}</td>"
                    . "<td>{$unit}</td><td>{$gross}</td></tr>";
                continue;
            }
            $net = $this->esc((string) ($line['net_amount'] ?? '0.00'));
            $vat = $this->esc((string) ($line['tax_code'] ?? ''));
            $rowsHtml .= "<tr><td>" . ($idx + 1) . "</td><td>{$name}</td><td>{$qty}</td>"
                . "<td>{$unit}</td><td>{$net}</td><td>{$vat}</td><td>{$gross}</td></tr>";
        }

        return '<table class="invoice-vis-table">'
            . '<thead><tr>' . $headers . '</tr></thead>'
            . '<tbody>' . $rowsHtml . '</tbody></table>';
    }

    /**
     * @param array<string, mixed> $ctx
     */
    private function renderStatutoryNotices(array $ctx, string $locale): string
    {
        $notes = [];
        if (!empty($ctx['is_split_payment'])) {
            $notes[] = InvoiceTranslationResolver::translate(
                'split_payment_notice',
                'Split payment mechanism',
                $locale
            );
        }
        if (!empty($ctx['is_margin'])) {
            $key = match ((string) ($ctx['margin_procedure'] ?? 'used_goods')) {
                'tourism' => 'margin_tourism_notice',
                'art_works' => 'margin_art_works_notice',
                'antiques' => 'margin_antiques_notice',
                default => 'margin_used_goods_notice',
            };
            $notes[] = InvoiceTranslationResolver::translate($key, 'Margin scheme', $locale);
        }
        if ($notes === []) {
            return '';
        }

        return '<p class="invoice-vis-notices">' . $this->esc(implode(' | ', $notes)) . '</p>';
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeParty(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    private function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
