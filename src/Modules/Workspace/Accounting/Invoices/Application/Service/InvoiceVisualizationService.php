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
use App\Modules\Workspace\Accounting\Invoices\Domain\Repository\InvoicePersistenceRepositoryInterface;
use App\Modules\Workspace\Accounting\Invoices\Domain\Service\CorrectionComparisonCalculator;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Repository\SqlInvoicePersistenceRepository;

/**
 * Compiles XML-faithful "Invoice Visualization" ("Wizualizacja faktury") HTML & structured context.
 *
 * Enforces draft watermarks on unapproved documents, hides net/VAT columns on PMarzy margin invoices,
 * renders Art. 106e statutory fields, and embeds KSeF 2.0 QR verification blocks (draft skeleton).
 */
final readonly class InvoiceVisualizationService
{
    private const string LABEL_VISUALIZATION = 'Invoice Visualization';

    public function __construct(
        private InvoicePersistenceRepositoryInterface $repository,
        private Fa3XmlParserService $xmlParser = new Fa3XmlParserService(),
        private KsefQrCodeBuilderService $qrBuilder = new KsefQrCodeBuilderService(),
        private ?PermissionGuard $permissionGuard = null,
        private InvoiceVisualizationHtmlRenderer $htmlRenderer = new InvoiceVisualizationHtmlRenderer(),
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
        ?PermissionContext $context = null,
        ?PermissionGuard $permissionGuard = null,
    ): array {
        $effectiveGuard = $this->assertVisualizationPermitted($context, $permissionGuard);
        $invoice = $this->repository->findInvoiceById($invoiceId);
        if ($invoice === null) {
            throw RecordNotFoundException::forId('invoices', $invoiceId);
        }
        InvoiceRecordAuthorizationGuard::assertRecordAccessible(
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
        $visContext = $this->assembleSalesVisualizationContext(
            $invoiceId,
            $invoice,
            $parsedXml,
            $isAccepted,
            $qrOptions
        );

        return $this->buildVisualizationPayload($visContext, $locale);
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
            'issue_date'     => $parsed['issue_date'],
            'ksef_number'    => $ksefNumber,
            'seller'         => $parsed['seller'],
        ];
        $qrHtml = $this->qrBuilder->renderQrBlockHtml($pseudoInvoice, [
            'qr_base_url'          => $qrBaseUrl,
            'xml_sha256_base64url' => $hashB64Url,
            'locale'               => $locale,
        ]);

        $isMargin = !empty($parsed['is_margin_scheme']);
        $visContext = [
            'invoice_number'    => (string) $parsed['invoice_number'],
            'invoice_kind'      => (string) $parsed['invoice_kind'],
            'invoice_status'    => 'accepted',
            'issue_date'        => (string) $parsed['issue_date'],
            'sale_date'         => (string) $parsed['sale_date'],
            'currency'          => (string) $parsed['currency'],
            'grand_total'       => (string) $parsed['grand_total'],
            'ksef_number'       => (string) ($ksefNumber ?? ''),
            'is_draft'          => false,
            'is_margin'         => $isMargin,
            'margin_procedure'  => $isMargin ? 'used_goods' : 'none',
            'is_split_payment'  => !empty($parsed['is_split_payment_p18a']),
            'is_reverse_charge' => !empty($parsed['is_reverse_charge_p18']),
            'is_cash_method'    => !empty($parsed['is_cash_method_p16']),
            'is_self_billing'   => !empty($parsed['is_self_billing_p17']),
            'exemption_basis'   => (string) ($parsed['exemption_basis'] ?? ''),
            'seller'            => $parsed['seller'],
            'buyer'             => $parsed['buyer'],
            'lines'             => $parsed['lines'],
            'qr_html'           => $qrHtml,
        ];

        return $this->buildVisualizationPayload($visContext, $locale);
    }

    /** @phpstan-assert !null $context */
    private function assertVisualizationPermitted(
        ?PermissionContext $context,
        ?PermissionGuard $permissionGuard,
    ): PermissionGuard {
        $effectiveGuard = $permissionGuard ?? $this->permissionGuard;
        $canAccess = $context !== null
            && $context->isAuthenticated()
            && $effectiveGuard !== null
            && ($effectiveGuard->canView($context, 'invoices')
                || $effectiveGuard->canAction($context, 'visualize_invoice', 'invoices'));
        if (!$canAccess) {
            throw PermissionDeniedException::superuserRequired('invoices');
        }

        return $effectiveGuard;
    }

    /**
     * @param array<string, mixed>      $invoice
     * @param array<string, mixed>|null $parsedXml
     * @param array<string, mixed>      $qrOptions
     * @return array<string, mixed>
     */
    private function assembleSalesVisualizationContext(
        int $invoiceId,
        array $invoice,
        ?array $parsedXml,
        bool $isAccepted,
        array $qrOptions,
    ): array {
        $lines = $parsedXml !== null ? $parsedXml['lines'] : $this->repository->findInvoiceLines($invoiceId);
        $kindStr = (string) ($parsedXml['invoice_kind'] ?? $invoice['invoice_kind'] ?? 'VAT');
        $kindEnum = InvoiceKind::tryFrom($kindStr) ?? InvoiceKind::Vat;
        $margin = MarginProcedure::tryFrom((string) ($invoice['margin_procedure'] ?? 'none')) ?? MarginProcedure::None;
        $correctionSections = $kindEnum->isCorrection()
            ? $this->buildCorrectionSections($invoiceId, $invoice, $margin)
            : null;
        $seller = $parsedXml['seller'] ?? $this->decodeParty($invoice['seller_snapshot_json'] ?? null);
        $buyer = $parsedXml['buyer'] ?? $this->decodeParty($invoice['buyer_snapshot_json'] ?? null);
        [$recipient, $payer] = $this->extractRecipientAndPayer($invoice, $parsedXml);
        $isMargin = $margin->isMarginActive() || !empty($parsedXml['is_margin_scheme']);
        $exemption = trim((string) (
            $parsedXml['exemption_basis']
            ?? $invoice['tax_exemption_legal_basis']
            ?? $invoice['exemption_reason']
            ?? ''
        ));

        return [
            'invoice_number'    => (string) ($parsedXml['invoice_number'] ?? $invoice['invoice_number'] ?? ''),
            'invoice_kind'      => (string) ($parsedXml['invoice_kind'] ?? $invoice['invoice_kind'] ?? 'VAT'),
            'invoice_status'    => (string) ($invoice['invoice_status'] ?? 'draft'),
            'issue_date'        => (string) ($parsedXml['issue_date'] ?? $invoice['issue_date'] ?? ''),
            'sale_date'         => (string) ($parsedXml['sale_date'] ?? $invoice['sale_date'] ?? ''),
            'currency'          => (string) ($parsedXml['currency'] ?? $invoice['currency'] ?? ''),
            'grand_total'       => (string) ($parsedXml['grand_total'] ?? $invoice['grand_total'] ?? '0.00'),
            'ksef_number'       => (string) ($invoice['ksef_number'] ?? ''),
            'is_draft'          => !$isAccepted,
            'is_margin'         => $isMargin,
            'margin_procedure'  => $margin->value,
            'is_split_payment'  => $this->resolveBoolFlag($invoice, $parsedXml, 'is_split_payment_p18a'),
            'is_reverse_charge' => $this->resolveBoolFlag($invoice, $parsedXml, 'is_reverse_charge_p18'),
            'is_cash_method'    => $this->resolveBoolFlag($invoice, $parsedXml, 'is_cash_method_p16'),
            'is_self_billing'   => $this->resolveBoolFlag($invoice, $parsedXml, 'is_self_billing_p17'),
            'exemption_basis'   => $exemption,
            'seller'            => $seller,
            'buyer'             => $buyer,
            'recipient'         => $recipient,
            'payer'             => $payer,
            'lines'               => $lines,
            'correction_sections' => $correctionSections,
            'qr_html'             => $isAccepted ? $this->qrBuilder->renderQrBlockHtml($invoice, $qrOptions) : '',
        ];
    }

    /**
     * @param array<string, mixed> $invoice
     * @return array{
     *     before_lines: list<array<string, mixed>>,
     *     after_lines: list<array<string, mixed>>,
     *     change_lines: list<array<string, mixed>>
     * }|null
     */
    private function buildCorrectionSections(int $invoiceId, array $invoice, MarginProcedure $margin): ?array
    {
        $afterStored = $this->repository->findInvoiceLines($invoiceId);
        $embeddedBefore = array_values(array_filter(
            $afterStored,
            static fn (array $r): bool => ((int) ($r['is_before_correction'] ?? 0)) === 1
        ));
        if ($embeddedBefore !== []) {
            $beforeLines = $embeddedBefore;
        } else {
            $prevId = null;
            if ($this->repository instanceof SqlInvoicePersistenceRepository) {
                $prevId = $this->repository->findPrecedingAcceptedStateInvoiceId($invoiceId, $invoice);
            } elseif (!empty($invoice['corrected_invoice_id'])) {
                $prevId = (int) $invoice['corrected_invoice_id'];
            }
            $beforeLines = $prevId !== null && $prevId > 0 ? $this->repository->findInvoiceLines($prevId) : [];
        }
        if ($beforeLines === []) {
            return null;
        }
        $basis = CalculationBasis::tryFrom((string) ($invoice['calculation_basis'] ?? 'net')) ?? CalculationBasis::Net;
        $comp = (new CorrectionComparisonCalculator())->compare(
            $beforeLines,
            $afterStored,
            $basis,
            (string) ($invoice['currency'] ?? ''),
            (string) ($invoice['exchange_rate'] ?? '1.000000'),
            $margin
        );

        return [
            'before_lines' => $comp['before_lines'],
            'after_lines'  => $comp['after_lines'],
            'change_lines' => $comp['change_lines'],
        ];
    }

    /**
     * @param array<string, mixed>      $invoice
     * @param array<string, mixed>|null $parsedXml
     */
    private function resolveBoolFlag(array $invoice, ?array $parsedXml, string $key): bool
    {
        return ((int) ($invoice[$key] ?? 0)) === 1 || !empty($parsedXml[$key]);
    }

    /**
     * @param array<string, mixed> $visContext
     * @return array{title: string, is_draft: bool, is_margin: bool, html: string, context: array<string, mixed>}
     */
    private function buildVisualizationPayload(array $visContext, string $locale): array
    {
        $titlePrefix = InvoiceTranslationResolver::translate(
            self::LABEL_VISUALIZATION,
            self::LABEL_VISUALIZATION,
            $locale
        );

        return [
            'title'     => $titlePrefix . ' — ' . (string) $visContext['invoice_number'],
            'is_draft'  => (bool) $visContext['is_draft'],
            'is_margin' => (bool) $visContext['is_margin'],
            'html'      => $this->htmlRenderer->renderDocument($visContext, $locale),
            'context'   => $visContext,
        ];
    }

    /** @return array<string, mixed> */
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

    /**
     * @param array<string, mixed>      $invoice
     * @param array<string, mixed>|null $parsedXml
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function extractRecipientAndPayer(array $invoice, ?array $parsedXml): array
    {
        $recipient = $this->decodeParty($invoice['recipient_snapshot_json'] ?? null);
        $payer = $this->decodeParty($invoice['payer_snapshot_json'] ?? null);
        $third = $parsedXml['third_parties'] ?? $this->decodeParty($invoice['third_parties_json'] ?? null);
        foreach (is_array($third) ? $third : [] as $tp) {
            if (!is_array($tp)) {
                continue;
            }
            $role = (int) ($tp['role'] ?? 0);
            if ($role === 2 && empty($recipient['name'])) {
                $recipient = $tp;
            } elseif ($role === 5 && empty($payer['name'])) {
                $payer = $tp;
            }
        }

        return [$recipient, $payer];
    }
}
