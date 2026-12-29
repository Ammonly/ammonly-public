<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Tax\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Invoices\Domain\ValueObject\CmsInvoiceTaxSummaryResult;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;

/**
 * Self-contained offline FA(3) XML DOM serializer and XSD validator for CMS orders.
 */
final readonly class CmsFa3XmlDomBuilder
{
    private const array SUMMARY_NODE_ORDER = [
        'P_13_1', 'P_14_1', 'P_13_2', 'P_14_2', 'P_13_3', 'P_14_3',
        'P_13_4', 'P_14_4', 'P_13_5', 'P_14_5', 'P_13_6_1', 'P_13_6_2',
        'P_13_6_3', 'P_13_7', 'P_13_8', 'P_13_9', 'P_13_10', 'P_13_11',
    ];

    /**
     * @param array<string, string> $schema
     * @param array<string, mixed>  $invoice
     * @return array{xml: string, sha256: string}
     */
    public function serializeAndValidate(
        array $schema,
        string $xsdFilePath,
        array $invoice,
        CmsInvoiceTaxSummaryResult $summary,
    ): array {
        $ns = trim((string) ($schema['namespace'] ?? ''));
        if ($ns === '') {
            throw new InvalidArgumentException('FA(3) XML namespace is missing in cms_ksef_tax_draft configuration.');
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = false;

        $root = $dom->createElementNS($ns, 'Faktura');
        $dom->appendChild($root);

        $this->appendHeader($dom, $root, $ns, $schema, $invoice);
        $this->appendSeller($dom, $root, $ns, $invoice['seller'] ?? []);
        $this->appendBuyer($dom, $root, $ns, $invoice['buyer'] ?? []);
        $this->appendInvoiceBody($dom, $root, $ns, $invoice, $summary);

        $xml = (string) $dom->saveXML();
        $this->assertValidXsd($xml, $xsdFilePath);

        return ['xml' => $xml, 'sha256' => hash('sha256', $xml)];
    }

    /**
     * @param array<string, string> $schema
     * @param array<string, mixed>  $invoice
     */
    private function appendHeader(
        DOMDocument $dom,
        DOMElement $root,
        string $ns,
        array $schema,
        array $invoice,
    ): void {
        $header = $this->addChild($dom, $root, $ns, 'Naglowek');
        $formCode = $this->addText($dom, $header, $ns, 'KodFormularza', $schema['form_code'] ?? 'FA');
        $formCode->setAttribute('kodSystemowy', $schema['system_code'] ?? 'FA (3)');
        $formCode->setAttribute('wersjaSchemy', $schema['schema_version'] ?? '1-0E');
        $this->addText($dom, $header, $ns, 'WariantFormularza', $schema['form_variant'] ?? '3');
        $this->addText($dom, $header, $ns, 'DataWytworzeniaFa', (string) $invoice['created_at_utc']);
        $this->addText($dom, $header, $ns, 'SystemInfo', (string) ($invoice['system_info'] ?? 'Ammonly CMS'));
    }

    /** @param array<string, mixed> $seller */
    private function appendSeller(DOMDocument $dom, DOMElement $root, string $ns, array $seller): void
    {
        $node = $this->addChild($dom, $root, $ns, 'Podmiot1');
        $ident = $this->addChild($dom, $node, $ns, 'DaneIdentyfikacyjne');
        $this->addText($dom, $ident, $ns, 'NIP', (string) ($seller['nip'] ?? ''));
        $this->addText($dom, $ident, $ns, 'Nazwa', (string) ($seller['name'] ?? 'Seller'));

        $addr = $this->addChild($dom, $node, $ns, 'Adres');
        $this->addText($dom, $addr, $ns, 'KodKraju', (string) ($seller['country_code'] ?? ''));
        $this->addText($dom, $addr, $ns, 'AdresL1', (string) ($seller['address_line_1'] ?? '-'));
    }

    /** @param array<string, mixed> $buyer */
    private function appendBuyer(DOMDocument $dom, DOMElement $root, string $ns, array $buyer): void
    {
        $node = $this->addChild($dom, $root, $ns, 'Podmiot2');
        $ident = $this->addChild($dom, $node, $ns, 'DaneIdentyfikacyjne');
        $nip = trim((string) ($buyer['nip'] ?? ''));
        if ($nip !== '') {
            $this->addText($dom, $ident, $ns, 'NIP', $nip);
        } else {
            $this->addText($dom, $ident, $ns, 'BrakID', '1');
        }
        $name = trim((string) ($buyer['name'] ?? ''));
        if ($name !== '') {
            $this->addText($dom, $ident, $ns, 'Nazwa', $name);
        }

        $this->addText($dom, $node, $ns, 'JST', ((int) ($buyer['jst_flag'] ?? 2)) === 1 ? '1' : '2');
        $this->addText($dom, $node, $ns, 'GV', ((int) ($buyer['vat_group_gv_flag'] ?? 2)) === 1 ? '1' : '2');
    }

    /** @param array<string, mixed> $invoice */
    private function appendInvoiceBody(
        DOMDocument $dom,
        DOMElement $root,
        string $ns,
        array $invoice,
        CmsInvoiceTaxSummaryResult $summary,
    ): void {
        $fa = $this->addChild($dom, $root, $ns, 'Fa');
        $this->addText($dom, $fa, $ns, 'KodWaluty', (string) $invoice['currency']);
        $this->addText($dom, $fa, $ns, 'P_1', (string) $invoice['issue_date']);
        $this->addText($dom, $fa, $ns, 'P_2', (string) $invoice['invoice_number']);
        if (!empty($invoice['sale_date'])) {
            $this->addText($dom, $fa, $ns, 'P_6', (string) $invoice['sale_date']);
        }

        foreach (self::SUMMARY_NODE_ORDER as $nodeName) {
            if (isset($summary->fa3SummaryNodes[$nodeName])) {
                $this->addText($dom, $fa, $ns, $nodeName, $summary->fa3SummaryNodes[$nodeName]);
            }
        }
        $this->addText($dom, $fa, $ns, 'P_15', $summary->grandTotalGross);

        $this->appendAnnotations($dom, $fa, $ns, $invoice);
        $this->addText($dom, $fa, $ns, 'RodzajFaktury', (string) ($invoice['invoice_kind'] ?? 'VAT'));

        foreach ($summary->calculatedLines as $idx => $line) {
            $row = $this->addChild($dom, $fa, $ns, 'FaWiersz');
            $this->addText($dom, $row, $ns, 'NrWierszaFa', (string) ($idx + 1));
            $this->addText($dom, $row, $ns, 'P_7', mb_substr((string) ($line['item_name'] ?? 'Item'), 0, 512, 'UTF-8'));
            $this->addText($dom, $row, $ns, 'P_8A', (string) ($line['unit'] ?? 'pcs'));
            $this->addText($dom, $row, $ns, 'P_8B', (string) ($line['quantity'] ?? '1'));
            $this->addText($dom, $row, $ns, 'P_9A', (string) ($line['unit_price_net'] ?? '0.00'));
            $this->addText($dom, $row, $ns, 'P_11', (string) ($line['net_amount'] ?? '0.00'));
            $this->addText($dom, $row, $ns, 'P_12', (string) ($line['fa3_code'] ?? '0 KR'));
        }
    }

    /** @param array<string, mixed> $invoice */
    private function appendAnnotations(DOMDocument $dom, DOMElement $fa, string $ns, array $invoice): void
    {
        $ann = $this->addChild($dom, $fa, $ns, 'Adnotacje');
        $this->addText($dom, $ann, $ns, 'P_16', !empty($invoice['is_cash_method_p16']) ? '1' : '2');
        $this->addText($dom, $ann, $ns, 'P_17', !empty($invoice['is_self_billing_p17']) ? '1' : '2');
        $this->addText($dom, $ann, $ns, 'P_18', !empty($invoice['is_reverse_charge_p18']) ? '1' : '2');
        $this->addText($dom, $ann, $ns, 'P_18A', !empty($invoice['is_split_payment_p18a']) ? '1' : '2');

        $zw = $this->addChild($dom, $ann, $ns, 'Zwolnienie');
        $basis = trim((string) ($invoice['tax_exemption_legal_basis'] ?? ''));
        if (!empty($invoice['is_tax_exempt_p19']) && $basis !== '') {
            $this->addText($dom, $zw, $ns, 'P_19', '1');
            $this->addText($dom, $zw, $ns, 'P_19A', mb_substr($basis, 0, 256, 'UTF-8'));
        } else {
            $this->addText($dom, $zw, $ns, 'P_19N', '1');
        }

        $nst = $this->addChild($dom, $ann, $ns, 'NoweSrodkiTransportu');
        $this->addText($dom, $nst, $ns, 'P_22N', '1');
        $this->addText($dom, $ann, $ns, 'P_23', '2');

        $pm = $this->addChild($dom, $ann, $ns, 'PMarzy');
        $this->addText($dom, $pm, $ns, 'P_PMarzyN', '1');
    }

    private function assertValidXsd(string $xml, string $xsdFilePath): void
    {
        if (!is_file($xsdFilePath)) {
            throw new InvalidArgumentException('FA(3) XSD file is missing: ' . $xsdFilePath);
        }
        $prev = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $check = new DOMDocument('1.0', 'UTF-8');
            $loaded = $check->loadXML($xml, LIBXML_NONET);
            $valid = $loaded && $check->schemaValidate($xsdFilePath);
            if (!$valid) {
                $errs = libxml_get_errors();
                $first = isset($errs[0]) ? trim($errs[0]->message) : 'Invalid XML structure.';
                throw new InvalidArgumentException('Generated CMS FA(3) XML violates FA(3) XSD: ' . $first);
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    private function addChild(DOMDocument $dom, DOMElement $parent, string $ns, string $name): DOMElement
    {
        $el = $dom->createElementNS($ns, $name);
        $parent->appendChild($el);

        return $el;
    }

    private function addText(DOMDocument $dom, DOMElement $parent, string $ns, string $name, string $val): DOMElement
    {
        $el = $dom->createElementNS($ns, $name);
        $el->appendChild($dom->createTextNode($val));
        $parent->appendChild($el);

        return $el;
    }
}
