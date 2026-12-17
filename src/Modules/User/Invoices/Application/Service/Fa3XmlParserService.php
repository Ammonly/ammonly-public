<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\User\Invoices\Domain\Exception\InvoiceDomainException;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * XXE-safe parser extracting normalized invoice, party, tax bucket, and line structures from FA(3) XML.
 *
 * Powers both KSeF Subject2 inbound purchase invoice ingestion and 100% faithful XML-driven Visualization.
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

        return [
            'invoice_number' => $this->val($xpath, 'invoice_body', 'invoice_number'),
            'invoice_kind' => $this->val($xpath, 'invoice_body', 'invoice_kind') ?: 'VAT',
            'currency' => $this->val($xpath, 'invoice_body', 'currency_code') ?: 'PLN',
            'issue_date' => $this->val($xpath, 'invoice_body', 'issue_date'),
            'issue_place' => $this->val($xpath, 'invoice_body', 'issue_place'),
            'sale_date' => $this->val($xpath, 'invoice_body', 'sale_date'),
            'grand_total' => $this->val($xpath, 'invoice_body', 'gross_total') ?: '0.00',
            'exchange_rate' => $this->val($xpath, 'invoice_body', 'exchange_rate') ?: '1.000000',
            'correction_reason' => $this->val($xpath, 'invoice_body', 'correction_reason'),
            'is_split_payment_p18a' => $this->nestedVal(
                $xpath,
                ['invoice_body', 'annotations', 'split_payment']
            ) === '1',
            'is_cash_method_p16' => $this->nestedVal(
                $xpath,
                ['invoice_body', 'annotations', 'cash_method']
            ) === '1',
            'is_self_billing_p17' => $this->nestedVal(
                $xpath,
                ['invoice_body', 'annotations', 'self_billing']
            ) === '1',
            'is_reverse_charge_p18' => $this->nestedVal(
                $xpath,
                ['invoice_body', 'annotations', 'reverse_charge']
            ) === '1',
            'exemption_basis' => $this->resolveExemptionBasis($xpath),
            'is_margin_scheme' => $this->nestedVal(
                $xpath,
                ['invoice_body', 'annotations', 'margin_node', 'margin_active_flag']
            ) === '1',
            'seller' => $this->parseParty($xpath, 'seller'),
            'buyer' => $this->parseParty($xpath, 'buyer'),
            'lines' => $this->parseLines($xpath),
            'payment' => $this->parsePayment($xpath),
            'footer_notes' => $this->nestedVal($xpath, ['footer', 'footer_info', 'footer_text']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function parseParty(DOMXPath $xpath, string $partyKey): array
    {
        $pTag = $this->registry->node($partyKey);
        $idBase = "/fa:Faktura/fa:{$pTag}/fa:" . $this->registry->node('identification') . '/fa:';
        $addrBase = "/fa:Faktura/fa:{$pTag}/fa:" . $this->registry->node('address') . '/fa:';

        $nip = $this->queryText($xpath, $idBase . $this->registry->node('nip'));
        $brakId = $this->queryText($xpath, $idBase . $this->registry->node('no_tax_id'));

        return [
            'nip' => $nip,
            'no_tax_id' => $brakId === '1',
            'name' => $this->queryText($xpath, $idBase . $this->registry->node('full_name')),
            'country_code' => $this->queryText($xpath, $addrBase . $this->registry->node('country_code')),
            'address_line_1' => $this->queryText($xpath, $addrBase . $this->registry->node('address_line_1')),
            'address_line_2' => $this->queryText($xpath, $addrBase . $this->registry->node('address_line_2')),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parseLines(DOMXPath $xpath): array
    {
        $faTag = $this->registry->node('invoice_body');
        $lineTag = $this->registry->node('line_item');
        $nodes = $xpath->query("/fa:Faktura/fa:{$faTag}/fa:{$lineTag}");
        if ($nodes === false) {
            return [];
        }

        $lines = [];
        foreach ($nodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $lines[] = [
                'line_number' => (int) $this->childText($xpath, $node, 'line_number'),
                'item_name' => $this->childText($xpath, $node, 'line_name'),
                'pkwiu' => $this->childText($xpath, $node, 'line_pkwiu'),
                'unit' => $this->childText($xpath, $node, 'line_unit') ?: 'pcs',
                'quantity' => $this->childText($xpath, $node, 'line_quantity') ?: '1',
                'unit_price' => $this->childText($xpath, $node, 'line_unit_net'),
                'unit_price_gross' => $this->childText($xpath, $node, 'line_unit_gross'),
                'net_amount' => $this->childText($xpath, $node, 'line_net_value'),
                'gross_amount' => $this->childText($xpath, $node, 'line_gross_value'),
                'tax_code' => $this->childText($xpath, $node, 'line_vat_code'),
                'gtu_code' => $this->childText($xpath, $node, 'line_gtu'),
                'is_before_correction' => $this->childText($xpath, $node, 'line_before_correction') === '1',
            ];
        }

        return $lines;
    }

    /**
     * @return array<string, string>
     */
    private function parsePayment(DOMXPath $xpath): array
    {
        return [
            'due_date' => $this->nestedVal($xpath, ['invoice_body', 'payment', 'due_date_node', 'due_date']),
            'paid_date' => $this->nestedVal($xpath, ['invoice_body', 'payment', 'paid_date']),
            'payment_method_code' => $this->nestedVal($xpath, ['invoice_body', 'payment', 'payment_method']),
            'iban' => $this->nestedVal($xpath, ['invoice_body', 'payment', 'bank_account', 'iban']),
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

    /**
     * @param list<string> $logicalKeys
     */
    private function nestedVal(DOMXPath $xpath, array $logicalKeys): string
    {
        $segments = array_map(fn(string $k): string => 'fa:' . $this->registry->node($k), $logicalKeys);

        return $this->queryText($xpath, '/fa:' . $this->registry->node('root') . '/' . implode('/', $segments));
    }

    private function childText(DOMXPath $xpath, DOMElement $context, string $logicalKey): string
    {
        $list = $xpath->query('fa:' . $this->registry->node($logicalKey), $context);
        if ($list === false || $list->length === 0 || $list->item(0) === null) {
            return '';
        }

        return trim((string) $list->item(0)->textContent);
    }

    private function queryText(DOMXPath $xpath, string $expr): string
    {
        $list = $xpath->query($expr);
        if ($list === false || $list->length === 0 || $list->item(0) === null) {
            return '';
        }

        return trim((string) $list->item(0)->textContent);
    }
}
