<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\CostInvoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\CostInvoices\Domain\ValueObject\ExtractedCostInvoiceDraft;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\Fa3XmlParserService;
use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DOMDocument;
use DOMElement;
use DOMNodeList;
use DOMXPath;

/**
 * Deterministic, XXE-hardened local XML parser supporting Polish KSeF schemas (`FA(3)`, `FA(2)`,
 * `FA(1)`, `FA_RR(1)`) and delegating European EN 16931 (`UBL 2.1 / PEF` & `CII`) to `En16931XmlInvoiceParserService`.
 */
final readonly class StructuredInvoiceXmlParserService
{
    private const string ACQ_XML_IMPORT = 'xml_import';
    private const string DEFAULT_UNIT = 'pcs';
    private const string ZERO_MONEY = '0.00';

    public function __construct(
        private Fa3XmlParserService $fa3Parser = new Fa3XmlParserService(),
        private En16931XmlInvoiceParserService $en16931Parser = new En16931XmlInvoiceParserService(),
        private CostInvoiceExtractionReconciler $reconciler = new CostInvoiceExtractionReconciler(),
    ) {
    }

    /**
     * Quick non-throwing check whether raw bytes look like an XML invoice document.
     */
    public function looksLikeInvoiceXml(string $rawContent): bool
    {
        $clean = ltrim($this->stripUtf8Bom($rawContent));
        if ($clean === '' || $clean[0] !== '<') {
            return false;
        }
        $head = substr($clean, 0, 2048);

        return preg_match('/<(?:[\w-]+:)?(?:Faktura|Invoice|CreditNote|CrossIndustryInvoice)\b/i', $head) === 1;
    }

    /**
     * Parses a supported structured invoice XML into a reconciled `ExtractedCostInvoiceDraft`.
     */
    public function parse(string $rawXml, string $methodOverride = ''): ExtractedCostInvoiceDraft
    {
        $cleanXml = trim($this->stripUtf8Bom($rawXml));
        $this->assertSafeXmlEnvelope($cleanXml);

        $dom = $this->loadSafeDom($cleanXml);
        $root = $dom->documentElement;
        if (!$root instanceof DOMElement) {
            throw InvoiceDomainException::validationFailed(['malformed_invoice_xml']);
        }

        $shaHex = hash('sha256', $cleanXml);
        $xpath = new DOMXPath($dom);
        $rootLocal = strtolower($root->localName ?? $root->nodeName);

        $draft = match ($rootLocal) {
            'faktura' => $this->parsePolishFaFamily($xpath, $cleanXml, $shaHex, $methodOverride),
            'invoice', 'creditnote' => $this->en16931Parser->parseUbl(
                $xpath, $rootLocal === 'creditnote', $cleanXml, $shaHex, $methodOverride
            ),
            'crossindustryinvoice' => $this->en16931Parser->parseCii($xpath, $cleanXml, $shaHex, $methodOverride),
            default => throw InvoiceDomainException::validationFailed([
                sprintf('unsupported_xml_invoice_root:%s', $rootLocal),
            ]),
        };

        return $this->reconciler->reconcile($draft);
    }

    private function stripUtf8Bom(string $raw): string
    {
        return str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw;
    }

    private function assertSafeXmlEnvelope(string $xml): void
    {
        if ($xml === '' || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw InvoiceDomainException::validationFailed(['invalid_or_unsafe_xml_payload']);
        }
        $withoutProlog = preg_replace('/^\s*<\?xml\b[^?]*\?>/i', '', $xml) ?? $xml;
        if (str_contains($withoutProlog, '<?')) {
            throw InvoiceDomainException::validationFailed(['xml_processing_instructions_forbidden']);
        }
    }

    private function loadSafeDom(string $xml): DOMDocument
    {
        $prev = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $dom = new DOMDocument();
        $ok = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            throw InvoiceDomainException::validationFailed(['malformed_invoice_xml']);
        }

        return $dom;
    }

    private function parsePolishFaFamily(
        DOMXPath $xp,
        string $rawXml,
        string $shaHex,
        string $methodOverride,
    ): ExtractedCostInvoiceDraft {
        $sysCode = strtoupper($this->xpStr(
            $xp,
            "/*[local-name()='Faktura']/*[local-name()='Naglowek']/*[local-name()='KodFormularza']/@kodSystemowy"
        ));
        $hasRrNode = $this->xpElements($xp, "/*[local-name()='Faktura']/*[local-name()='FakturaRR']") !== [];
        if (str_contains($sysCode, 'FA_RR') || $hasRrNode) {
            return $this->parseGenericPolishFa($xp, $rawXml, $shaHex, $methodOverride ?: 'local_xml_farr', true);
        }
        $docEl = $xp->document->documentElement;
        $nsUri = $docEl !== null ? (string) ($docEl->namespaceURI ?? '') : '';
        if ($sysCode === 'FA (3)' && str_contains($nsUri, '2025/06/25/13775')) {
            return $this->mapFa3ParsedArray($this->fa3Parser->parse($rawXml), $rawXml, $shaHex, $methodOverride);
        }

        $detected = match (true) {
            $sysCode === 'FA (3)' => 'local_xml_fa3',
            str_contains($sysCode, 'FA (2)') => 'local_xml_fa2',
            default => 'local_xml_fa1',
        };

        return $this->parseGenericPolishFa($xp, $rawXml, $shaHex, $methodOverride ?: $detected, false);
    }

    /** @param array<string, mixed> $parsed */
    private function mapFa3ParsedArray(
        array $parsed,
        string $rawXml,
        string $shaHex,
        string $methodOverride,
    ): ExtractedCostInvoiceDraft {
        $seller = is_array($parsed['seller'] ?? null) ? $parsed['seller'] : [];
        $buyer = is_array($parsed['buyer'] ?? null) ? $parsed['buyer'] : [];
        $payment = is_array($parsed['payment'] ?? null) ? $parsed['payment'] : [];
        $addr = trim(((string) ($seller['address_line_1'] ?? '')) . ' ' . ((string) ($seller['address_line_2'] ?? '')));

        $lines = [];
        foreach (is_array($parsed['lines'] ?? null) ? $parsed['lines'] : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $lines[] = [
                'item_name' => (string) ($row['item_name'] ?? 'Item'),
                'sku' => (string) ($row['sku'] ?? ''),
                'unit' => (string) ($row['unit'] ?? self::DEFAULT_UNIT),
                'quantity' => (string) ($row['quantity'] ?? '1'),
                'unit_price' => (string) ($row['unit_price'] ?? self::ZERO_MONEY),
                'unit_price_gross' => (string) ($row['unit_price_gross'] ?? self::ZERO_MONEY),
                'discount_amount' => (string) ($row['discount_amount'] ?? self::ZERO_MONEY),
                'net_amount' => (string) ($row['net_amount'] ?? self::ZERO_MONEY),
                'tax_code' => (string) ($row['tax_code'] ?? ''),
                'gross_amount' => (string) ($row['gross_amount'] ?? ''),
                'pkwiu' => (string) ($row['pkwiu'] ?? ''),
                'gtu_code' => (string) ($row['gtu_code'] ?? ''),
                'is_mpp_annex15' => !empty($row['is_mpp_annex15']),
            ];
        }

        return new ExtractedCostInvoiceDraft(
            invoiceNumber: (string) ($parsed['invoice_number'] ?? ''),
            invoiceKind: (string) ($parsed['invoice_kind'] ?? 'VAT'),
            sellerTaxId: $this->resolveFaPartyTaxId($seller),
            sellerName: (string) ($seller['name'] ?? ''),
            issueDate: (string) ($parsed['issue_date'] ?? ''),
            currency: (string) ($parsed['currency'] ?? ''),
            subtotal: (string) ($parsed['subtotal'] ?? self::ZERO_MONEY),
            taxTotal: (string) ($parsed['tax_total'] ?? self::ZERO_MONEY),
            grandTotal: (string) ($parsed['grand_total'] ?? self::ZERO_MONEY),
            extractionMethod: $methodOverride !== '' ? $methodOverride : 'local_xml_fa3',
            acquisitionSource: self::ACQ_XML_IMPORT,
            sellerCountryCode: (string) ($seller['country_code'] ?? ''),
            sellerAddress: $addr !== '' ? $addr : null,
            sellerIban: (string) ($payment['iban'] ?? ''),
            sellerSwift: (string) ($payment['swift'] ?? ''),
            buyerTaxId: $this->resolveFaPartyTaxId($buyer),
            buyerName: (string) ($buyer['name'] ?? ''),
            saleDate: (string) ($parsed['sale_date'] ?? ''),
            paymentDueDate: (string) ($payment['due_date'] ?? ''),
            exchangeRate: (string) ($parsed['exchange_rate'] ?? '1.000000'),
            isSplitPayment: !empty($parsed['is_split_payment_p18a']),
            rawXml: $rawXml,
            xmlSha256Hex: $shaHex,
            lines: $lines,
        );
    }

    /** @param array<string, mixed> $party */
    private function resolveFaPartyTaxId(array $party): string
    {
        $nip = trim((string) ($party['nip'] ?? ''));
        if ($nip !== '') {
            return $nip;
        }
        $euVat = trim((string) ($party['eu_vat_id'] ?? ''));
        if ($euVat !== '') {
            return trim((string) ($party['eu_code'] ?? '')) . $euVat;
        }

        return trim((string) ($party['foreign_tax_id'] ?? ''));
    }

    private function parseGenericPolishFa(
        DOMXPath $xp,
        string $rawXml,
        string $shaHex,
        string $method,
        bool $isRr,
    ): ExtractedCostInvoiceDraft {
        $bodyNode = $isRr ? 'FakturaRR' : 'Fa';
        $base = "/*[local-name()='Faktura']/*[local-name()='{$bodyNode}']";
        $p1 = "/*[local-name()='Faktura']/*[local-name()='Podmiot1']";
        $p2 = "/*[local-name()='Faktura']/*[local-name()='Podmiot2']";

        $sellerNip = $this->xpStr($xp, "{$p1}//*[local-name()='NIP']");
        if ($sellerNip === '') {
            $sellerNip = $this->xpStr($xp, "{$p1}//*[local-name()='KodUE']")
                . $this->xpStr($xp, "{$p1}//*[local-name()='NrVatUE' or local-name()='NrID']");
        }
        [$netSum, $vatSum] = $this->sumPolishFaTaxFields($xp, $base, $isRr);

        $lineTag = $isRr ? 'FakturaRRWiersz' : 'FaWiersz';
        $lines = [];
        foreach ($this->xpElements($xp, "{$base}/*[local-name()='{$lineTag}']") as $ln) {
            $lines[] = [
                'item_name' => $this->xpStr($xp, "*[local-name()='P_7' or local-name()='P_6A']", $ln) ?: 'Item',
                'unit' => $this->xpStr($xp, "*[local-name()='P_8A' or local-name()='P_6B']", $ln) ?: self::DEFAULT_UNIT,
                'quantity' => $this->xpStr($xp, "*[local-name()='P_8B' or local-name()='P_6C']", $ln) ?: '1',
                'unit_price' => $this->xpStr($xp, "*[local-name()='P_9A' or local-name()='P_7']", $ln),
                'unit_price_gross' => $this->xpStr($xp, "*[local-name()='P_9B']", $ln),
                'net_amount' => $this->xpStr($xp, "*[local-name()='P_11' or local-name()='P_8']", $ln),
                'tax_code' => $this->xpStr($xp, "*[local-name()='P_12' or local-name()='P_9']", $ln),
                'tax_amount' => $this->xpStr($xp, "*[local-name()='P_11Vat' or local-name()='P_10']", $ln),
                'gross_amount' => $this->xpStr($xp, "*[local-name()='P_11A' or local-name()='P_11']", $ln),
            ];
        }

        return new ExtractedCostInvoiceDraft(
            invoiceNumber: $this->xpStr($xp, "{$base}/*[local-name()='P_2' or local-name()='P_4E']"),
            invoiceKind: $this->xpStr($xp, "{$base}/*[local-name()='RodzajFaktury']") ?: 'VAT',
            sellerTaxId: $sellerNip,
            sellerName: $this->xpStr($xp, "{$p1}//*[local-name()='Nazwa' or local-name()='PelnaNazwa']"),
            issueDate: $this->xpStr($xp, "{$base}/*[local-name()='P_1' or local-name()='P_4B']"),
            currency: $this->xpStr($xp, "{$base}/*[local-name()='KodWaluty']") ?: 'PLN',
            subtotal: $netSum,
            taxTotal: $vatSum,
            grandTotal: $this->xpStr($xp, "{$base}/*[local-name()='P_15' or local-name()='P_12_1']")
                ?: self::ZERO_MONEY,
            extractionMethod: $method,
            acquisitionSource: self::ACQ_XML_IMPORT,
            sellerCountryCode: $this->xpStr($xp, "{$p1}//*[local-name()='KodKraju']"),
            sellerAddress: trim(
                $this->xpStr($xp, "{$p1}//*[local-name()='AdresL1' or local-name()='Ulica']") . ' '
                . $this->xpStr($xp, "{$p1}//*[local-name()='AdresL2' or local-name()='Miejscowosc']")
            ),
            sellerIban: $this->xpStr($xp, "{$base}//*[local-name()='RachunekBankowy']/*[local-name()='NrRB']"),
            buyerTaxId: $this->xpStr($xp, "{$p2}//*[local-name()='NIP']"),
            buyerName: $this->xpStr($xp, "{$p2}//*[local-name()='Nazwa' or local-name()='PelnaNazwa']"),
            saleDate: $this->xpStr($xp, "{$base}/*[local-name()='P_6' or local-name()='P_4A']"),
            paymentDueDate: $this->xpStr($xp, "{$base}//*[local-name()='TerminPlatnosci']/*[local-name()='Termin']"),
            isSplitPayment: $this->xpStr($xp, "{$base}//*[local-name()='Adnotacje']/*[local-name()='P_18A']") === '1',
            rawXml: $rawXml,
            xmlSha256Hex: $shaHex,
            lines: $lines,
        );
    }

    /** @return array{0: string, 1: string} */
    private function sumPolishFaTaxFields(DOMXPath $xp, string $base, bool $isRr): array
    {
        if ($isRr) {
            return [
                $this->xpStr($xp, "{$base}/*[local-name()='P_11_1']") ?: self::ZERO_MONEY,
                $this->xpStr($xp, "{$base}/*[local-name()='P_11_2']") ?: self::ZERO_MONEY,
            ];
        }
        $net = BigDecimal::zero();
        $vat = BigDecimal::zero();
        foreach ($this->xpElements($xp, "{$base}/*[starts-with(local-name(), 'P_13_')]") as $el) {
            $val = trim($el->textContent);
            if ($val !== '' && is_numeric($val)) {
                $net = $net->plus(BigDecimal::of($val));
            }
        }
        foreach ($this->xpElements($xp, "{$base}/*[starts-with(local-name(), 'P_14_')]") as $el) {
            $ln = $el->localName ?? $el->nodeName;
            $val = trim($el->textContent);
            if (!str_ends_with($ln, 'W') && $val !== '' && is_numeric($val)) {
                $vat = $vat->plus(BigDecimal::of($val));
            }
        }

        return [
            $net->toScale(2, RoundingMode::HalfUp)->__toString(),
            $vat->toScale(2, RoundingMode::HalfUp)->__toString(),
        ];
    }

    /** @return list<DOMElement> */
    private function xpElements(DOMXPath $xp, string $expr, ?DOMElement $ctx = null): array
    {
        $list = $ctx !== null ? $xp->evaluate($expr, $ctx) : $xp->evaluate($expr);
        if (!$list instanceof DOMNodeList) {
            return [];
        }
        $out = [];
        foreach ($list as $node) {
            if ($node instanceof DOMElement) {
                $out[] = $node;
            }
        }

        return $out;
    }

    private function xpStr(DOMXPath $xp, string $expr, ?DOMElement $ctx = null): string
    {
        $list = $ctx !== null ? $xp->evaluate($expr, $ctx) : $xp->evaluate($expr);
        if (!$list instanceof DOMNodeList || $list->length === 0 || $list->item(0) === null) {
            return '';
        }

        return trim((string) $list->item(0)->nodeValue);
    }
}
