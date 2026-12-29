<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * XXE-safe parser extracting normalized invoice, party, tax bucket, line, advance-order, payment,
 * and correction reference structures from canonical FA(3) v1-0E XML.
 */
final readonly class Fa3XmlParserService
{
    public function __construct(
        private Fa3SchemaRegistry $registry = new Fa3SchemaRegistry(),
    ) {
    }

    /**
     * Parses a canonical FA(3) XML document into a structured array.
     *
     * @return array<string, mixed>
     */
    public function parse(string $xmlContent): array
    {
        $trimmed = trim($xmlContent);
        if ($trimmed === '' || stripos($trimmed, '<!DOCTYPE') !== false || stripos($trimmed, '<!ENTITY') !== false) {
            throw InvoiceDomainException::validationFailed(['invalid_or_unsafe_xml_payload']);
        }

        $prevInternal = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $dom = new DOMDocument();
        $loaded = $dom->loadXML($trimmed, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($prevInternal);

        if (!$loaded || !$dom->documentElement instanceof DOMElement) {
            throw InvoiceDomainException::validationFailed(['malformed_fa3_xml']);
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('fa', $this->registry->namespaceUri());

        $lines = $this->parseLines($xpath);
        $advanceOrderLines = $this->parseAdvanceOrderLines($xpath);
        [$subtotal, $taxTotal] = $this->sumTaxBuckets($xpath);
        $headerRate = $this->val($xpath, 'invoice_body', 'advance_exchange_rate');
        $firstLineRate = $lines[0]['line_exchange_rate'] ?? '';
        $fallbackRate = $firstLineRate !== '' ? (string) $firstLineRate : '1.000000';
        $effectiveRate = $headerRate !== '' ? $headerRate : $fallbackRate;
        $annPath = ['invoice_body', 'annotations'];

        return [
            'invoice_number' => $this->val($xpath, 'invoice_body', 'invoice_number'),
            'invoice_kind' => $this->val($xpath, 'invoice_body', 'invoice_kind') ?: 'VAT',
            'currency' => $this->val($xpath, 'invoice_body', 'currency_code'),
            'issue_date' => $this->val($xpath, 'invoice_body', 'issue_date'),
            'issue_place' => $this->val($xpath, 'invoice_body', 'issue_place'),
            'sale_date' => $this->val($xpath, 'invoice_body', 'sale_date'),
            'period_from' => $this->nestedVal($xpath, ['invoice_body', 'billing_period', 'period_from']),
            'period_to' => $this->nestedVal($xpath, ['invoice_body', 'billing_period', 'period_to']),
            'subtotal' => $subtotal,
            'tax_total' => $taxTotal,
            'grand_total' => $this->val($xpath, 'invoice_body', 'gross_total') ?: '0.00',
            'exchange_rate' => $effectiveRate,
            'correction_reason' => $this->val($xpath, 'invoice_body', 'correction_reason'),
            'correction_type' => $this->val($xpath, 'invoice_body', 'correction_type'),
            'amount_before_correction_p15zk' => $this->val($xpath, 'invoice_body', 'amount_before_correction_zk'),
            'corrected_invoices' => $this->parseCorrectedReferences($xpath),
            'is_split_payment_p18a' => $this->nestedVal($xpath, [...$annPath, 'split_payment']) === '1',
            'is_cash_method_p16' => $this->nestedVal($xpath, [...$annPath, 'cash_method']) === '1',
            'is_self_billing_p17' => $this->nestedVal($xpath, [...$annPath, 'self_billing']) === '1',
            'is_reverse_charge_p18' => $this->nestedVal($xpath, [...$annPath, 'reverse_charge']) === '1',
            'is_triangular_p23' => $this->nestedVal($xpath, [...$annPath, 'simplified_triangulation']) === '1',
            'is_receipt_invoice_fp' => $this->val($xpath, 'invoice_body', 'receipt_invoice_fp') === '1',
            'is_related_party_tp' => $this->val($xpath, 'invoice_body', 'related_party_tp') === '1',
            'exemption_basis' => $this->resolveExemptionBasis($xpath),
            'is_margin_scheme' => $this->nestedVal($xpath, [...$annPath, 'margin_node', 'margin_active_flag']) === '1',
            'seller' => $this->parseParty($xpath, 'seller'),
            'buyer' => $this->parseParty($xpath, 'buyer'),
            'lines' => $lines,
            'advance_order_total' => $this->nestedVal($xpath, ['invoice_body', 'advance_order', 'advance_order_total']),
            'advance_order_lines' => $advanceOrderLines,
            'payment' => $this->parsePayment($xpath),
            'registries' => [
                'full_legal_name' => $this->nestedVal($xpath, ['footer', 'registries', 'full_legal_name']),
                'krs' => $this->nestedVal($xpath, ['footer', 'registries', 'krs']),
                'regon' => $this->nestedVal($xpath, ['footer', 'registries', 'regon']),
                'bdo' => $this->nestedVal($xpath, ['footer', 'registries', 'bdo']),
            ],
            'footer_notes' => $this->nestedVal($xpath, ['footer', 'footer_info', 'footer_text']),
        ];
    }

    /** @return array<string, mixed> */
    private function parseParty(DOMXPath $xpath, string $partyKey): array
    {
        $pTag = $this->registry->node($partyKey);
        $idBase = "/fa:Faktura/fa:{$pTag}/fa:" . $this->registry->node('identification') . '/fa:';
        $addrBase = "/fa:Faktura/fa:{$pTag}/fa:" . $this->registry->node('address') . '/fa:';

        $nip = $this->queryText($xpath, $idBase . $this->registry->node('nip'));
        $euCode = $this->queryText($xpath, $idBase . $this->registry->node('eu_code'));
        $euVat = $this->queryText($xpath, $idBase . $this->registry->node('eu_vat_id'));
        $foreignId = $this->queryText($xpath, $idBase . $this->registry->node('foreign_tax_id'));
        $internalId = $this->queryText($xpath, $idBase . $this->registry->node('internal_id'));
        $brakId = $this->queryText($xpath, $idBase . $this->registry->node('no_tax_id'));

        return [
            'nip' => $nip,
            'eu_code' => $euCode,
            'eu_vat_id' => $euVat,
            'foreign_tax_id' => $foreignId,
            'internal_id' => $internalId,
            'no_tax_id' => $brakId === '1',
            'name' => $this->queryText($xpath, $idBase . $this->registry->node('full_name')),
            'country_code' => $this->queryText($xpath, $addrBase . $this->registry->node('country_code')),
            'address_line_1' => $this->queryText($xpath, $addrBase . $this->registry->node('address_line_1')),
            'address_line_2' => $this->queryText($xpath, $addrBase . $this->registry->node('address_line_2')),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function parseLines(DOMXPath $xpath): array
    {
        $faTag = $this->registry->node('invoice_body');
        $lineTag = $this->registry->node('line_item');
        $nodes = $this->selectElements($xpath, "/fa:Faktura/fa:{$faTag}/fa:{$lineTag}");

        $lines = [];
        foreach ($nodes as $node) {
            $lines[] = [
                'line_number' => (int) $this->childText($xpath, $node, 'line_number'),
                'item_name' => $this->childText($xpath, $node, 'line_name'),
                'sku' => $this->childText($xpath, $node, 'line_sku'),
                'pkwiu' => $this->childText($xpath, $node, 'line_pkwiu'),
                'cn_code' => $this->childText($xpath, $node, 'line_cn'),
                'pkob' => $this->childText($xpath, $node, 'line_pkob'),
                'gtin_ean' => $this->childText($xpath, $node, 'line_gtin'),
                'unit' => $this->childText($xpath, $node, 'line_unit') ?: 'pcs',
                'quantity' => $this->childText($xpath, $node, 'line_quantity') ?: '1',
                'unit_price' => $this->childText($xpath, $node, 'line_unit_net'),
                'unit_price_gross' => $this->childText($xpath, $node, 'line_unit_gross'),
                'discount_amount' => $this->childText($xpath, $node, 'line_discount') ?: '0.00',
                'net_amount' => $this->childText($xpath, $node, 'line_net_value'),
                'gross_amount' => $this->childText($xpath, $node, 'line_gross_value'),
                'tax_code' => $this->childText($xpath, $node, 'line_vat_code'),
                'oss_vat_rate' => $this->childText($xpath, $node, 'line_oss_rate'),
                'is_mpp_annex15' => $this->childText($xpath, $node, 'line_mpp_annex15') === '1',
                'gtu_code' => $this->childText($xpath, $node, 'line_gtu'),
                'procedure_code' => $this->childText($xpath, $node, 'line_procedure'),
                'line_exchange_rate' => $this->childText($xpath, $node, 'line_exchange_rate'),
                'is_before_correction' => $this->childText($xpath, $node, 'line_before_correction') === '1',
            ];
        }

        return $lines;
    }

    /** @return list<array<string, mixed>> */
    private function parseAdvanceOrderLines(DOMXPath $xpath): array
    {
        $faTag = $this->registry->node('invoice_body');
        $ordTag = $this->registry->node('advance_order');
        $lineTag = $this->registry->node('advance_order_line');
        $nodes = $this->selectElements($xpath, "/fa:Faktura/fa:{$faTag}/fa:{$ordTag}/fa:{$lineTag}");

        $out = [];
        foreach ($nodes as $node) {
            $out[] = [
                'line_number' => (int) $this->childText($xpath, $node, 'advance_line_number'),
                'item_name' => $this->childText($xpath, $node, 'adv_line_name'),
                'sku' => $this->childText($xpath, $node, 'adv_line_sku'),
                'unit' => $this->childText($xpath, $node, 'adv_line_unit') ?: 'pcs',
                'quantity' => $this->childText($xpath, $node, 'adv_line_quantity') ?: '1',
                'unit_price' => $this->childText($xpath, $node, 'adv_line_unit_net'),
                'net_amount' => $this->childText($xpath, $node, 'adv_line_net_value'),
                'tax_amount' => $this->childText($xpath, $node, 'adv_line_vat_value'),
                'tax_code' => $this->childText($xpath, $node, 'adv_line_vat_code'),
                'is_before_correction' => $this->childText($xpath, $node, 'adv_line_before_correction') === '1',
            ];
        }

        return $out;
    }

    /** @return list<array<string, string>> */
    private function parseCorrectedReferences(DOMXPath $xpath): array
    {
        $faTag = $this->registry->node('invoice_body');
        $corrTag = $this->registry->node('corrected_invoice');
        $nodes = $this->selectElements($xpath, "/fa:Faktura/fa:{$faTag}/fa:{$corrTag}");
        $refs = [];
        foreach ($nodes as $node) {
            $refs[] = [
                'issue_date' => $this->childText($xpath, $node, 'corrected_issue_date'),
                'invoice_number' => $this->childText($xpath, $node, 'corrected_number'),
                'ksef_number' => $this->childText($xpath, $node, 'corrected_ksef_number'),
            ];
        }

        return $refs;
    }

    /** @return array{0: string, 1: string} */
    private function sumTaxBuckets(DOMXPath $xpath): array
    {
        $netKeys = [
            'net_23', 'net_8', 'net_5', 'net_taxi', 'net_foreign', 'net_0_kr',
            'net_0_wdt', 'net_0_ex', 'net_exempt', 'net_np_i', 'net_np_ii', 'net_oo',
        ];
        $vatKeys = ['vat_23', 'vat_8', 'vat_5', 'vat_taxi', 'vat_foreign'];
        $netSum = BigDecimal::zero();
        $vatSum = BigDecimal::zero();

        foreach ($netKeys as $nk) {
            $raw = $this->val($xpath, 'invoice_body', $nk);
            if ($raw !== '' && is_numeric($raw)) {
                $netSum = $netSum->plus(BigDecimal::of($raw));
            }
        }
        foreach ($vatKeys as $vk) {
            $raw = $this->val($xpath, 'invoice_body', $vk);
            if ($raw !== '' && is_numeric($raw)) {
                $vatSum = $vatSum->plus(BigDecimal::of($raw));
            }
        }

        return [
            $netSum->toScale(2, RoundingMode::HalfUp)->__toString(),
            $vatSum->toScale(2, RoundingMode::HalfUp)->__toString(),
        ];
    }

    /** @return array<string, string> */
    private function parsePayment(DOMXPath $xpath): array
    {
        return [
            'due_date' => $this->nestedVal($xpath, ['invoice_body', 'payment', 'due_date_node', 'due_date']),
            'paid_date' => $this->nestedVal($xpath, ['invoice_body', 'payment', 'paid_date']),
            'payment_method_code' => $this->nestedVal($xpath, ['invoice_body', 'payment', 'payment_method']),
            'other_payment_desc' => $this->nestedVal($xpath, ['invoice_body', 'payment', 'other_payment_desc']),
            'iban' => $this->nestedVal($xpath, ['invoice_body', 'payment', 'bank_account', 'iban']),
            'swift' => $this->nestedVal($xpath, ['invoice_body', 'payment', 'bank_account', 'swift']),
            'ksef_payment_id' => $this->nestedVal($xpath, ['invoice_body', 'payment', 'ksef_payment_id']),
        ];
    }

    private function val(DOMXPath $xpath, string $sectionKey, string $leafKey): string
    {
        return $this->nestedVal($xpath, [$sectionKey, $leafKey]);
    }

    private function resolveExemptionBasis(DOMXPath $xpath): string
    {
        foreach (['exemption_act', 'exemption_directive', 'exemption_other'] as $leaf) {
            $basis = $this->nestedVal($xpath, ['invoice_body', 'annotations', 'exemption', $leaf]);
            if ($basis !== '') {
                return $basis;
            }
        }

        return '';
    }

    /** @param list<string> $logicalKeys */
    private function nestedVal(DOMXPath $xpath, array $logicalKeys): string
    {
        $segments = array_map(fn(string $k): string => 'fa:' . $this->registry->node($k), $logicalKeys);

        return $this->queryText($xpath, '/fa:' . $this->registry->node('root') . '/' . implode('/', $segments));
    }

    private function childText(DOMXPath $xpath, DOMElement $context, string $logicalKey): string
    {
        return $this->queryText($xpath, 'fa:' . $this->registry->node($logicalKey), $context);
    }

    /** @return list<DOMElement> */
    private function selectElements(DOMXPath $xpath, string $expr): array
    {
        $fn = [$xpath, 'query'];
        $list = $fn($expr);
        if ($list === false) {
            return [];
        }
        $elements = [];
        foreach ($list as $node) {
            if ($node instanceof DOMElement) {
                $elements[] = $node;
            }
        }

        return $elements;
    }

    private function queryText(DOMXPath $xpath, string $expr, ?DOMElement $context = null): string
    {
        $fn = [$xpath, 'query'];
        $list = $context !== null ? $fn($expr, $context) : $fn($expr);
        if ($list === false || $list->length === 0 || $list->item(0) === null) {
            return '';
        }

        return trim((string) $list->item(0)->textContent);
    }
}
