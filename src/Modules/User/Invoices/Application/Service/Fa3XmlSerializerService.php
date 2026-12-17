<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\User\Invoices\Domain\Enum\CalculationBasis;
use App\Modules\User\Invoices\Domain\Enum\InvoiceKind;
use App\Modules\User\Invoices\Domain\Enum\MarginProcedure;
use App\Modules\User\Invoices\Domain\ValueObject\InvoiceTaxSummaryResult;
use DOMDocument;
use DOMElement;

/**
 * Deterministic compiler serializing domain Invoice payloads into canonical KSeF FA(3) v1-0E XML.
 */
final readonly class Fa3XmlSerializerService
{
    private Fa3PartyAndFooterXmlBuilder $partyBuilder;

    public function __construct(
        private Fa3SchemaRegistry $registry = new Fa3SchemaRegistry(),
        ?Fa3PartyAndFooterXmlBuilder $partyBuilder = null,
    ) {
        $this->partyBuilder = $partyBuilder ?? new Fa3PartyAndFooterXmlBuilder($this->registry);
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
        $faKind = $kind->isStructuredFa3() ? $kind->value : InvoiceKind::Vat->value;
        $fa = $this->partyBuilder->addChild($dom, $root, $ns, 'invoice_body');

        $currency = strtoupper(trim((string) ($invoice['currency'] ?? 'PLN')));
        $this->partyBuilder->addText($dom, $fa, $ns, 'currency_code', $currency);
        $this->partyBuilder->addText($dom, $fa, $ns, 'issue_date', (string) ($invoice['issue_date'] ?? date('Y-m-d')));
        if (!empty($invoice['issue_place'])) {
            $this->partyBuilder->addText($dom, $fa, $ns, 'issue_place', (string) $invoice['issue_place']);
        }
        $invNo = (string) ($invoice['invoice_number'] ?? 'DRAFT');
        $this->partyBuilder->addText($dom, $fa, $ns, 'invoice_number', $invNo);
        $this->appendSaleDateOrPeriod($dom, $fa, $ns, $invoice);
        $this->appendSummaryBuckets($dom, $fa, $ns, $invoice, $summary, $currency);
        $this->appendAnnotations($dom, $fa, $ns, $invoice, $summary);
        $this->partyBuilder->addText($dom, $fa, $ns, 'invoice_kind', $faKind);

        $this->appendCorrectionMetadata($dom, $fa, $ns, $invoice, $kind);
        $this->appendAdvanceReferences($dom, $fa, $ns, $invoice, $kind);
        $this->appendAdditionalDescriptions($dom, $fa, $ns, $invoice);

        if ($kind !== InvoiceKind::Advance) {
            $this->appendLineItems($dom, $fa, $ns, $lines, $invoice);
        }
        $this->appendPaymentAndOrderTerms($dom, $fa, $ns, $invoice);
        if ($kind->isAdvance()) {
            $this->appendAdvanceOrderNode($dom, $fa, $ns, $invoice, $lines, $summary);
        }
    }

    /**
     * @param array<string, mixed> $invoice
     */
    private function appendSaleDateOrPeriod(DOMDocument $dom, DOMElement $fa, string $ns, array $invoice): void
    {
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

    /**
     * @param array<string, mixed> $invoice
     */
    private function appendSummaryBuckets(
        DOMDocument $dom,
        DOMElement $fa,
        string $ns,
        array $invoice,
        InvoiceTaxSummaryResult $summary,
        string $currency,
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
        if ($currency !== 'PLN' && !empty($invoice['exchange_rate'])) {
            $rateStr = number_format((float) $invoice['exchange_rate'], 6, '.', '');
            $this->partyBuilder->addText($dom, $fa, $ns, 'exchange_rate', $rateStr);
        }
    }

    /**
     * @param array<string, mixed> $invoice
     */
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
        if (((int) ($invoice['is_tax_exempt_p19'] ?? 0)) === 1) {
            $basis = (string) ($invoice['tax_exemption_legal_basis'] ?? 'Art. 43');
            $this->partyBuilder->addText($dom, $zw, $ns, 'exemption_flag', '1');
            $this->partyBuilder->addText($dom, $zw, $ns, 'exemption_act', $basis);
        } else {
            $this->partyBuilder->addText($dom, $zw, $ns, 'no_exemption_flag', '1');
        }

        $nst = $this->partyBuilder->addChild($dom, $ann, $ns, 'new_transport_means');
        $this->partyBuilder->addText($dom, $nst, $ns, 'no_new_transport_flag', '1');
        $this->partyBuilder->addText($dom, $ann, $ns, 'simplified_triangulation', '2');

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

    /**
     * @param array<string, mixed> $invoice
     */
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
            $this->partyBuilder->addText($dom, $fa, $ns, 'correction_reason', (string) $invoice['correction_reason']);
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
    }

    /** @param array<string, mixed> $invoice */
    private function appendAdvanceReferences(
        DOMDocument $dom,
        DOMElement $fa,
        string $ns,
        array $invoice,
        InvoiceKind $kind,
    ): void {
        if (!$kind->isSettlement()) {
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
                $advNo = (string) ($adv['invoice_number'] ?? '');
                $this->partyBuilder->addText($dom, $node, $ns, 'advance_outside_ksef_flag', '1');
                $this->partyBuilder->addText($dom, $node, $ns, 'advance_number', $advNo);
            }
        }
    }

    /**
     * @param array<string, mixed> $invoice
     */
    private function appendAdditionalDescriptions(DOMDocument $dom, DOMElement $fa, string $ns, array $invoice): void
    {
        $entries = $this->partyBuilder->decodeBag($invoice['additional_descriptions_json'] ?? []);
        foreach ($entries as $entry) {
            if (!is_array($entry) || empty($entry['key']) || !isset($entry['value'])) {
                continue;
            }
            $node = $this->partyBuilder->addChild($dom, $fa, $ns, 'additional_description');
            $this->partyBuilder->addText($dom, $node, $ns, 'desc_key', (string) $entry['key']);
            $this->partyBuilder->addText($dom, $node, $ns, 'desc_value', (string) $entry['value']);
        }
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @param array<string, mixed>       $invoice
     */
    private function appendLineItems(DOMDocument $dom, DOMElement $fa, string $ns, array $lines, array $invoice): void
    {
        $margin = MarginProcedure::tryFrom((string) ($invoice['margin_procedure'] ?? 'none')) ?? MarginProcedure::None;
        foreach ($lines as $idx => $line) {
            $row = $this->partyBuilder->addChild($dom, $fa, $ns, 'line_item');
            $this->partyBuilder->addText($dom, $row, $ns, 'line_number', (string) ($idx + 1));
            $itemName = mb_substr((string) ($line['item_name'] ?? 'Item'), 0, 512, 'UTF-8');
            $this->partyBuilder->addText($dom, $row, $ns, 'line_name', $itemName);
            if (!empty($line['pkwiu'])) {
                $this->partyBuilder->addText($dom, $row, $ns, 'line_pkwiu', (string) $line['pkwiu']);
            }
            $this->partyBuilder->addText($dom, $row, $ns, 'line_unit', (string) ($line['unit'] ?? 'pcs'));
            $this->partyBuilder->addText($dom, $row, $ns, 'line_quantity', (string) ($line['quantity'] ?? '1.0000'));

            $basis = CalculationBasis::tryFrom((string) ($line['calculation_basis'] ?? 'net')) ?? CalculationBasis::Net;
            $pb = $this->partyBuilder;
            if ($margin->isMarginActive() || $basis === CalculationBasis::Gross) {
                $pb->addText($dom, $row, $ns, 'line_unit_gross', (string) ($line['unit_price_gross'] ?? '0.00'));
                $pb->addText($dom, $row, $ns, 'line_gross_value', (string) ($line['gross_amount'] ?? '0.00'));
            } else {
                $pb->addText($dom, $row, $ns, 'line_unit_net', (string) ($line['unit_price'] ?? '0.00'));
                $pb->addText($dom, $row, $ns, 'line_net_value', (string) ($line['net_amount'] ?? '0.00'));
            }
            if (!$margin->isMarginActive()) {
                $rawLineTaxCode = (string) ($line['einvoice_rate_code'] ?? $line['tax_code'] ?? '');
                $fa3RateCode = \App\Modules\User\Invoices\Domain\Service\Fa3TaxCodeNormalizer::toFa3RateCode(
                    $rawLineTaxCode
                );
                $this->partyBuilder->addText($dom, $row, $ns, 'line_vat_code', $fa3RateCode);
            }
            if (!empty($line['gtu_code'])) {
                $this->partyBuilder->addText($dom, $row, $ns, 'line_gtu', (string) $line['gtu_code']);
            }
            if (!empty($line['is_before_correction'])) {
                $this->partyBuilder->addText($dom, $row, $ns, 'line_before_correction', '1');
            }
        }
    }

    /** @param array<string, mixed> $invoice */
    private function appendPaymentAndOrderTerms(DOMDocument $dom, DOMElement $fa, string $ns, array $invoice): void
    {
        $pay = $this->partyBuilder->addChild($dom, $fa, $ns, 'payment');
        if (($invoice['payment_status'] ?? '') === 'paid' && !empty($invoice['paid_date'])) {
            $this->partyBuilder->addText($dom, $pay, $ns, 'paid_flag', '1');
            $this->partyBuilder->addText($dom, $pay, $ns, 'paid_date', (string) $invoice['paid_date']);
        }
        if (!empty($invoice['payment_due_date'])) {
            $dueNode = $this->partyBuilder->addChild($dom, $pay, $ns, 'due_date_node');
            $this->partyBuilder->addText($dom, $dueNode, $ns, 'due_date', (string) $invoice['payment_due_date']);
        }
        if (!empty($invoice['payment_method_code'])) {
            $method = (string) (int) $invoice['payment_method_code'];
            $this->partyBuilder->addText($dom, $pay, $ns, 'payment_method', $method);
        }
        if (!empty($invoice['bank_account_iban'])) {
            $rb = $this->partyBuilder->addChild($dom, $pay, $ns, 'bank_account');
            $iban = (string) preg_replace('/\s+/', '', (string) $invoice['bank_account_iban']);
            $this->partyBuilder->addText($dom, $rb, $ns, 'iban', $iban);
        }
        if (!empty($invoice['order_number_ref'])) {
            $terms = $this->partyBuilder->addChild($dom, $fa, $ns, 'transaction_terms');
            $ord = $this->partyBuilder->addChild($dom, $terms, $ns, 'order_ref');
            if (!empty($invoice['order_date_ref'])) {
                $this->partyBuilder->addText($dom, $ord, $ns, 'order_date', (string) $invoice['order_date_ref']);
            }
            $this->partyBuilder->addText($dom, $ord, $ns, 'order_number', (string) $invoice['order_number_ref']);
        }
    }

    /**
     * @param array<string, mixed>       $invoice
     * @param list<array<string, mixed>> $lines
     */
    private function appendAdvanceOrderNode(
        DOMDocument $dom,
        DOMElement $fa,
        string $ns,
        array $invoice,
        array $lines,
        InvoiceTaxSummaryResult $summary,
    ): void {
        $orderLines = isset($invoice['advance_order_lines']) && is_array($invoice['advance_order_lines'])
            ? $invoice['advance_order_lines']
            : $lines;
        if ($orderLines === []) {
            return;
        }
        $ordNode = $this->partyBuilder->addChild($dom, $fa, $ns, 'advance_order');
        $total = (string) ($invoice['advance_order_total'] ?? $summary->grandTotalGross);
        $this->partyBuilder->addText($dom, $ordNode, $ns, 'advance_order_total', $total);
        foreach ($orderLines as $idx => $line) {
            if (!is_array($line)) {
                continue;
            }
            $row = $this->partyBuilder->addChild($dom, $ordNode, $ns, 'advance_order_line');
            $this->partyBuilder->addText($dom, $row, $ns, 'advance_line_number', (string) ($idx + 1));
            $this->partyBuilder->addText($dom, $row, $ns, 'line_name', (string) ($line['item_name'] ?? 'Order Item'));
            $this->partyBuilder->addText($dom, $row, $ns, 'line_unit', (string) ($line['unit'] ?? 'pcs'));
            $this->partyBuilder->addText($dom, $row, $ns, 'line_quantity', (string) ($line['quantity'] ?? '1.0000'));
            $this->partyBuilder->addText($dom, $row, $ns, 'line_vat_code', (string) ($line['tax_code'] ?? '23'));
        }
    }
}
