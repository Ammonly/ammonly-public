<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\InvoiceKind;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\MarginProcedure;
use App\Modules\Workspace\Accounting\Invoices\Domain\ValueObject\InvoiceTaxSummaryResult;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DOMDocument;
use DOMElement;

/**
 * Deterministic compiler serializing domain Invoice payloads into canonical KSeF FA(3) v1-0E XML.
 */
final readonly class Fa3XmlSerializerService
{
    private const string STATUTORY_PLN = 'PLN';

    private Fa3PartyAndFooterXmlBuilder $partyBuilder;
    private Fa3LinesAndOrderXmlBuilder $linesBuilder;
    private Fa3PaymentAndTermsXmlBuilder $paymentBuilder;

    public function __construct(
        private Fa3SchemaRegistry $registry = new Fa3SchemaRegistry(),
        ?Fa3PartyAndFooterXmlBuilder $partyBuilder = null,
        ?Fa3LinesAndOrderXmlBuilder $linesBuilder = null,
        ?Fa3PaymentAndTermsXmlBuilder $paymentBuilder = null,
    ) {
        $this->partyBuilder = $partyBuilder ?? new Fa3PartyAndFooterXmlBuilder($this->registry);
        $this->linesBuilder = $linesBuilder ?? new Fa3LinesAndOrderXmlBuilder($this->partyBuilder);
        $this->paymentBuilder = $paymentBuilder ?? new Fa3PaymentAndTermsXmlBuilder($this->partyBuilder);
    }

    /**
     * Compiles canonical FA(3) XML and computes SHA-256 hex + Base64URL digests for KSeF 2.0 & QR codes.
     *
     * @param array<string, mixed>       $invoice
     * @param list<array<string, mixed>> $lines
     * @return array{xml: string, sha256_hex: string, sha256_base64url: string}
     */
    public function serialize(array $invoice, array $lines, InvoiceTaxSummaryResult $summary): array
    {
        $ns = $this->registry->namespaceUri();
        $meta = $this->registry->schemaMeta();

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = false;

        $root = $dom->createElementNS($ns, $this->registry->node('root'));
        $dom->appendChild($root);

        $this->partyBuilder->appendHeader($dom, $root, $ns, $meta, $invoice);
        $this->partyBuilder->appendSeller($dom, $root, $ns, $invoice);
        $this->partyBuilder->appendBuyer($dom, $root, $ns, $invoice);
        $this->partyBuilder->appendThirdParties($dom, $root, $ns, $invoice);
        $this->partyBuilder->appendAuthorizedParty($dom, $root, $ns, $invoice);
        $this->appendInvoiceBody($dom, $root, $ns, $invoice, $lines, $summary);
        $this->partyBuilder->appendFooter($dom, $root, $ns, $invoice);
        $this->partyBuilder->appendAttachment($dom, $root, $ns, $invoice);

        $xml = (string) $dom->saveXML();
        $rawHash = hash('sha256', $xml, true);

        return [
            'xml' => $xml,
            'sha256_hex' => bin2hex($rawHash),
            'sha256_base64url' => rtrim(strtr(base64_encode($rawHash), '+/', '-_'), '='),
        ];
    }

    /**
     * @param array<string, mixed>       $invoice
     * @param list<array<string, mixed>> $lines
     */
    private function appendInvoiceBody(
        DOMDocument $dom,
        DOMElement $root,
        string $ns,
        array $invoice,
        array $lines,
        InvoiceTaxSummaryResult $summary,
    ): void {
        $kind = InvoiceKind::tryFrom((string) ($invoice['invoice_kind'] ?? 'VAT')) ?? InvoiceKind::Vat;
        $fa = $this->partyBuilder->addChild($dom, $root, $ns, 'invoice_body');

        $currency = strtoupper(trim((string) ($invoice['currency'] ?? self::STATUTORY_PLN)));
        $this->partyBuilder->addText($dom, $fa, $ns, 'currency_code', $currency);
        $this->partyBuilder->addText($dom, $fa, $ns, 'issue_date', (string) ($invoice['issue_date'] ?? date('Y-m-d')));
        if (!empty($invoice['issue_place'])) {
            $this->partyBuilder->addText($dom, $fa, $ns, 'issue_place', (string) $invoice['issue_place']);
        }
        $invNumber = (string) ($invoice['invoice_number'] ?? 'DRAFT');
        $this->partyBuilder->addText($dom, $fa, $ns, 'invoice_number', $invNumber);
        $this->appendWzDocuments($dom, $fa, $ns, $invoice);
        $this->appendSaleDateOrPeriod($dom, $fa, $ns, $invoice);
        $this->appendSummaryBuckets($dom, $fa, $ns, $invoice, $summary, $currency, $kind);
        $this->appendAnnotations($dom, $fa, $ns, $invoice, $summary);
        $this->partyBuilder->addText($dom, $fa, $ns, 'invoice_kind', $kind->value);

        $this->appendCorrectionMetadata($dom, $fa, $ns, $invoice, $kind);
        $this->appendOptionalBodyMarkers($dom, $fa, $ns, $invoice);
        $this->appendAdditionalDescriptions($dom, $fa, $ns, $invoice);
        $this->appendAdvanceReferences($dom, $fa, $ns, $invoice, $kind);
        if (((int) ($invoice['is_excise_refund'] ?? 0)) === 1) {
            $this->partyBuilder->addText($dom, $fa, $ns, 'excise_refund', '1');
        }

        if (!$kind->isAdvance()) {
            $this->linesBuilder->appendLineItems($dom, $fa, $ns, $lines, $invoice, $currency);
            $this->paymentBuilder->appendSettlement($dom, $fa, $ns, $invoice);
        }
        $this->paymentBuilder->appendPayment($dom, $fa, $ns, $invoice);
        $this->paymentBuilder->appendTransactionTerms($dom, $fa, $ns, $invoice);
        if ($kind->isAdvance()) {
            $this->linesBuilder->appendAdvanceOrderNode($dom, $fa, $ns, $invoice, $lines, $summary);
        }
    }

    /** @param array<string, mixed> $invoice */
    private function appendWzDocuments(DOMDocument $dom, DOMElement $fa, string $ns, array $invoice): void
    {
        $rawWz = $invoice['wz_numbers'] ?? ($invoice['wz_document_numbers_json'] ?? []);
        $list = is_string($rawWz) && !str_starts_with(trim($rawWz), '[')
            ? array_filter(array_map('trim', explode(',', $rawWz)))
            : $this->partyBuilder->decodeBag($rawWz);
        foreach ($list as $wz) {
            if (is_string($wz) && trim($wz) !== '') {
                $this->partyBuilder->addText($dom, $fa, $ns, 'wz_number', mb_substr(trim($wz), 0, 256));
            }
        }
    }

    /** @param array<string, mixed> $invoice */
    private function appendSaleDateOrPeriod(DOMDocument $dom, DOMElement $fa, string $ns, array $invoice): void
    {
        $mode = (string) ($invoice['sale_date_mode'] ?? '');
        if ($mode === 'per_line_p6a' || $mode === 'none') {
            return;
        }
        if (!empty($invoice['period_from']) && !empty($invoice['period_to'])) {
            $period = $this->partyBuilder->addChild($dom, $fa, $ns, 'billing_period');
            $this->partyBuilder->addText($dom, $period, $ns, 'period_from', (string) $invoice['period_from']);
            $this->partyBuilder->addText($dom, $period, $ns, 'period_to', (string) $invoice['period_to']);
            return;
        }
        if (!empty($invoice['sale_date'])) {
            $this->partyBuilder->addText($dom, $fa, $ns, 'sale_date', (string) $invoice['sale_date']);
        }
    }

    /** @param array<string, mixed> $invoice */
    private function appendSummaryBuckets(
        DOMDocument $dom,
        DOMElement $fa,
        string $ns,
        array $invoice,
        InvoiceTaxSummaryResult $summary,
        string $currency,
        InvoiceKind $kind,
    ): void {
        $orderedKeys = [
            'net_23', 'vat_23', 'vat_23_pln', 'net_8', 'vat_8', 'vat_8_pln',
            'net_5', 'vat_5', 'vat_5_pln', 'net_taxi', 'vat_taxi', 'vat_taxi_pln',
            'net_foreign', 'vat_foreign', 'net_0_kr', 'net_0_wdt', 'net_0_ex',
            'net_exempt', 'net_np_i', 'net_np_ii', 'net_oo', 'gross_margin_total',
        ];
        foreach ($orderedKeys as $nodeKey) {
            if (isset($summary->fa3SummaryNodes[$nodeKey])) {
                $this->partyBuilder->addText($dom, $fa, $ns, $nodeKey, $summary->fa3SummaryNodes[$nodeKey]);
            }
        }
        $this->partyBuilder->addText($dom, $fa, $ns, 'gross_total', $summary->payableAfterAdvancesGross);
        if ($kind->isAdvance() && $currency !== self::STATUTORY_PLN && !empty($invoice['exchange_rate'])) {
            $rateStr = BigDecimal::of((string) $invoice['exchange_rate'])
                ->toScale(6, RoundingMode::HalfUp)
                ->__toString();
            $this->partyBuilder->addText($dom, $fa, $ns, 'advance_exchange_rate', $rateStr);
        }
    }

    /** @param array<string, mixed> $invoice */
    private function appendAnnotations(
        DOMDocument $dom,
        DOMElement $fa,
        string $ns,
        array $invoice,
        InvoiceTaxSummaryResult $summary,
    ): void {
        $ann = $this->partyBuilder->addChild($dom, $fa, $ns, 'annotations');
        $cashFlag = ((int) ($invoice['is_cash_method_p16'] ?? 0)) === 1 ? '1' : '2';
        $selfFlag = ((int) ($invoice['is_self_billing_p17'] ?? 0)) === 1 ? '1' : '2';
        $revFlag = ((int) ($invoice['is_reverse_charge_p18'] ?? 0)) === 1 ? '1' : '2';
        $mpp = (((int) ($invoice['is_split_payment_p18a'] ?? 0)) === 1) || $summary->requiresSplitPaymentMpp;

        $this->partyBuilder->addText($dom, $ann, $ns, 'cash_method', $cashFlag);
        $this->partyBuilder->addText($dom, $ann, $ns, 'self_billing', $selfFlag);
        $this->partyBuilder->addText($dom, $ann, $ns, 'reverse_charge', $revFlag);
        $this->partyBuilder->addText($dom, $ann, $ns, 'split_payment', $mpp ? '1' : '2');

        $zw = $this->partyBuilder->addChild($dom, $ann, $ns, 'exemption');
        $basisText = trim((string) ($invoice['tax_exemption_legal_basis'] ?? $invoice['legal_exemption_note'] ?? ''));
        if (((int) ($invoice['is_tax_exempt_p19'] ?? 0)) === 1 && $basisText !== '') {
            $basisKind = match ((string) ($invoice['tax_exemption_basis_kind'] ?? 'act')) {
                'directive' => 'exemption_directive',
                'other' => 'exemption_other',
                default => 'exemption_act',
            };
            $this->partyBuilder->addText($dom, $zw, $ns, 'exemption_flag', '1');
            $this->partyBuilder->addText($dom, $zw, $ns, $basisKind, mb_substr($basisText, 0, 256));
        } else {
            $this->partyBuilder->addText($dom, $zw, $ns, 'no_exemption_flag', '1');
        }

        $nst = $this->partyBuilder->addChild($dom, $ann, $ns, 'new_transport_means');
        $this->partyBuilder->addText($dom, $nst, $ns, 'no_new_transport_flag', '1');

        $triFlag = ((int) ($invoice['is_triangular_p23'] ?? 0)) === 1 ? '1' : '2';
        $this->partyBuilder->addText($dom, $ann, $ns, 'simplified_triangulation', $triFlag);

        $margin = MarginProcedure::tryFrom((string) ($invoice['margin_procedure'] ?? 'none')) ?? MarginProcedure::None;
        $pm = $this->partyBuilder->addChild($dom, $ann, $ns, 'margin_node');
        $marginNodeKey = $margin->schemaMapNodeKey();
        if ($marginNodeKey !== null) {
            $this->partyBuilder->addText($dom, $pm, $ns, 'margin_active_flag', '1');
            $this->partyBuilder->addText($dom, $pm, $ns, $marginNodeKey, '1');
        } else {
            $this->partyBuilder->addText($dom, $pm, $ns, 'no_margin_flag', '1');
        }
    }

    /** @param array<string, mixed> $invoice */
    private function appendCorrectionMetadata(
        DOMDocument $dom,
        DOMElement $fa,
        string $ns,
        array $invoice,
        InvoiceKind $kind,
    ): void {
        if (!$kind->isCorrection()) {
            return;
        }
        if (!empty($invoice['correction_reason'])) {
            $reason = mb_substr((string) $invoice['correction_reason'], 0, 256);
            $this->partyBuilder->addText($dom, $fa, $ns, 'correction_reason', $reason);
        }
        if (!empty($invoice['correction_type'])) {
            $this->partyBuilder->addText($dom, $fa, $ns, 'correction_type', (string) (int) $invoice['correction_type']);
        }
        $rawRefs = $invoice['corrected_invoices_json'] ?? ($invoice['corrected_invoices'] ?? []);
        $refs = $this->partyBuilder->decodeBag($rawRefs);
        foreach ($refs as $ref) {
            if (!is_array($ref)) {
                continue;
            }
            $node = $this->partyBuilder->addChild($dom, $fa, $ns, 'corrected_invoice');
            $issueDate = (string) ($ref['issue_date'] ?? date('Y-m-d'));
            $this->partyBuilder->addText($dom, $node, $ns, 'corrected_issue_date', $issueDate);
            $this->partyBuilder->addText($dom, $node, $ns, 'corrected_number', (string) ($ref['invoice_number'] ?? ''));
            if (!empty($ref['ksef_number'])) {
                $this->partyBuilder->addText($dom, $node, $ns, 'corrected_ksef_flag', '1');
                $this->partyBuilder->addText($dom, $node, $ns, 'corrected_ksef_number', (string) $ref['ksef_number']);
            } else {
                $this->partyBuilder->addText($dom, $node, $ns, 'corrected_outside_ksef_flag', '1');
            }
        }
        if (!empty($invoice['corrected_period_text'])) {
            $periodText = mb_substr((string) $invoice['corrected_period_text'], 0, 256);
            $this->partyBuilder->addText($dom, $fa, $ns, 'corrected_period', $periodText);
        }
        if (!empty($invoice['corrected_number_override'])) {
            $newNumber = mb_substr((string) $invoice['corrected_number_override'], 0, 256);
            $this->partyBuilder->addText($dom, $fa, $ns, 'corrected_number_new', $newNumber);
        }
        $this->partyBuilder->appendCorrectedParties($dom, $fa, $ns, $invoice);

        $rawP15Zk = (string) ($invoice['amount_before_correction_p15zk'] ?? '');
        if ($kind->requiresP15Zk() && $rawP15Zk !== '') {
            $p15zk = BigDecimal::of($rawP15Zk)->toScale(2, RoundingMode::HalfUp)->__toString();
            $this->partyBuilder->addText($dom, $fa, $ns, 'amount_before_correction_zk', $p15zk);
            if (!empty($invoice['rate_before_correction_zk'])) {
                $rzk = BigDecimal::of((string) $invoice['rate_before_correction_zk'])
                    ->toScale(6, RoundingMode::HalfUp)
                    ->__toString();
                $this->partyBuilder->addText($dom, $fa, $ns, 'rate_before_correction_zk', $rzk);
            }
        }
    }

    /** @param array<string, mixed> $invoice */
    private function appendOptionalBodyMarkers(DOMDocument $dom, DOMElement $fa, string $ns, array $invoice): void
    {
        if (((int) ($invoice['is_receipt_invoice_fp'] ?? 0)) === 1) {
            $this->partyBuilder->addText($dom, $fa, $ns, 'receipt_invoice_fp', '1');
        }
        if (((int) ($invoice['is_related_party_tp'] ?? 0)) === 1) {
            $this->partyBuilder->addText($dom, $fa, $ns, 'related_party_tp', '1');
        }
    }

    /** @param array<string, mixed> $invoice */
    private function appendAdditionalDescriptions(DOMDocument $dom, DOMElement $fa, string $ns, array $invoice): void
    {
        $rawDesc = $invoice['additional_descriptions_json'] ?? ($invoice['descriptions'] ?? []);
        $entries = $this->partyBuilder->decodeBag($rawDesc);
        foreach ($entries as $entry) {
            if (!is_array($entry) || empty($entry['key']) || !isset($entry['value'])) {
                continue;
            }
            $node = $this->partyBuilder->addChild($dom, $fa, $ns, 'additional_description');
            if (!empty($entry['line_number']) && (int) $entry['line_number'] > 0) {
                $lineNo = (string) (int) $entry['line_number'];
                $this->partyBuilder->addText($dom, $node, $ns, 'desc_line_number', $lineNo);
            }
            $this->partyBuilder->addText($dom, $node, $ns, 'desc_key', mb_substr((string) $entry['key'], 0, 256));
            $this->partyBuilder->addText($dom, $node, $ns, 'desc_value', mb_substr((string) $entry['value'], 0, 256));
        }
    }

    /** @param array<string, mixed> $invoice */
    private function appendAdvanceReferences(
        DOMDocument $dom,
        DOMElement $fa,
        string $ns,
        array $invoice,
        InvoiceKind $kind,
    ): void {
        if (!$kind->isSettlement() && empty($invoice['is_final_100_percent_advance'])) {
            return;
        }
        $advances = $this->partyBuilder->decodeBag($invoice['advance_references'] ?? []);
        foreach ($advances as $adv) {
            if (!is_array($adv)) {
                continue;
            }
            $node = $this->partyBuilder->addChild($dom, $fa, $ns, 'advance_invoice_ref');
            if (!empty($adv['ksef_number'])) {
                $this->partyBuilder->addText($dom, $node, $ns, 'advance_ksef_number', (string) $adv['ksef_number']);
            } else {
                $this->partyBuilder->addText($dom, $node, $ns, 'advance_outside_ksef_flag', '1');
                $advNo = (string) ($adv['invoice_number'] ?? '');
                $this->partyBuilder->addText($dom, $node, $ns, 'advance_number', $advNo);
            }
        }
    }
}
