<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\CostInvoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\CostInvoices\Domain\ValueObject\ExtractedCostInvoiceDraft;
use DOMElement;
use DOMNodeList;
use DOMXPath;

/**
 * Extracts European EN 16931 e-invoices (`OASIS UBL 2.1 / Peppol BIS 3.0 / PEF(3)`
 * and `UN/CEFACT Cross-Industry Invoice CII D16B` used by XRechnung, ZUGFeRD 2.x, and Factur-X).
 */
final readonly class En16931XmlInvoiceParserService
{
    private const string ACQ_XML_IMPORT = 'xml_import';
    private const string DEFAULT_UNIT = 'pcs';
    private const string ZERO_MONEY = '0.00';

    public function parseUbl(
        DOMXPath $xp,
        bool $isCreditNote,
        string $rawXml,
        string $shaHex,
        string $methodOverride = '',
    ): ExtractedCostInvoiceDraft {
        $sup = "/*/*[local-name()='AccountingSupplierParty']/*[local-name()='Party']";
        $cus = "/*/*[local-name()='AccountingCustomerParty']/*[local-name()='Party']";
        $tot = "/*/*[local-name()='LegalMonetaryTotal']";
        $lines = $this->extractUblLines($xp, $isCreditNote);

        $sellerTax = $this->xpStr($xp, "{$sup}/*[local-name()='PartyTaxScheme']/*[local-name()='CompanyID']");
        if ($sellerTax === '') {
            $sellerTax = $this->xpStr($xp, "{$sup}/*[local-name()='PartyLegalEntity']/*[local-name()='CompanyID']");
        }
        $sellerName = $this->xpStr(
            $xp,
            "{$sup}/*[local-name()='PartyLegalEntity']/*[local-name()='RegistrationName']"
        );
        if ($sellerName === '') {
            $sellerName = $this->xpStr($xp, "{$sup}/*[local-name()='PartyName']/*[local-name()='Name']");
        }

        $gross = $this->xpStr($xp, "{$tot}/*[local-name()='TaxInclusiveAmount']");
        if ($gross === '') {
            $gross = $this->xpStr($xp, "{$tot}/*[local-name()='PayableAmount']") ?: self::ZERO_MONEY;
        }
        $countryPath = "{$sup}/*[local-name()='PostalAddress']/*[local-name()='Country']"
            . "/*[local-name()='IdentificationCode']";
        $ibanPath = "/*/*[local-name()='PaymentMeans']/*[local-name()='PayeeFinancialAccount']/*[local-name()='ID']";
        $buyerNamePath = "{$cus}/*[local-name()='PartyLegalEntity']/*[local-name()='RegistrationName']";

        return new ExtractedCostInvoiceDraft(
            invoiceNumber: $this->xpStr($xp, "/*/*[local-name()='ID']"),
            invoiceKind: $isCreditNote ? 'KOR' : 'VAT',
            sellerTaxId: $sellerTax,
            sellerName: $sellerName,
            issueDate: $this->xpStr($xp, "/*/*[local-name()='IssueDate']"),
            currency: $this->xpStr($xp, "/*/*[local-name()='DocumentCurrencyCode']"),
            subtotal: $this->xpStr($xp, "{$tot}/*[local-name()='TaxExclusiveAmount']") ?: self::ZERO_MONEY,
            taxTotal: $this->xpStr($xp, "/*/*[local-name()='TaxTotal'][1]/*[local-name()='TaxAmount']")
                ?: self::ZERO_MONEY,
            grandTotal: $gross,
            extractionMethod: $methodOverride !== '' ? $methodOverride : 'local_xml_ubl',
            acquisitionSource: self::ACQ_XML_IMPORT,
            sellerCountryCode: $this->xpStr($xp, $countryPath),
            sellerAddress: $this->extractUblAddress($xp, $sup),
            sellerIban: $this->xpStr($xp, $ibanPath),
            buyerTaxId: $this->xpStr($xp, "{$cus}/*[local-name()='PartyTaxScheme']/*[local-name()='CompanyID']"),
            buyerName: $this->xpStr($xp, $buyerNamePath),
            saleDate: $this->xpStr($xp, "/*/*[local-name()='Delivery']/*[local-name()='ActualDeliveryDate']"),
            paymentDueDate: $this->xpStr($xp, "/*/*[local-name()='DueDate']"),
            rawXml: $rawXml,
            xmlSha256Hex: $shaHex,
            lines: $lines,
        );
    }

    public function parseCii(
        DOMXPath $xp,
        string $rawXml,
        string $shaHex,
        string $methodOverride = '',
    ): ExtractedCostInvoiceDraft {
        $tx = "/*/*[local-name()='SupplyChainTradeTransaction']";
        $agr = "{$tx}/*[local-name()='ApplicableHeaderTradeAgreement']";
        $set = "{$tx}/*[local-name()='ApplicableHeaderTradeSettlement']";
        $sum = "{$set}/*[local-name()='SpecifiedTradeSettlementHeaderMonetarySummation']";
        $typeCode = $this->xpStr($xp, "/*/*[local-name()='ExchangedDocument']/*[local-name()='TypeCode']");

        $sellerTaxPath = "{$agr}/*[local-name()='SellerTradeParty']"
            . "/*[local-name()='SpecifiedTaxRegistration']/*[local-name()='ID']";
        $buyerTaxPath = "{$agr}/*[local-name()='BuyerTradeParty']"
            . "/*[local-name()='SpecifiedTaxRegistration']/*[local-name()='ID']";
        $countryPath = "{$agr}/*[local-name()='SellerTradeParty']//*[local-name()='CountryID']";
        $ibanPath = "{$set}//*[local-name()='PayeePartyCreditorFinancialAccount']/*[local-name()='IBANID']";
        $delivDatePath = "{$tx}/*[local-name()='ApplicableHeaderTradeDelivery']//*[local-name()='DateTimeString']";
        $dueDatePath = "{$set}/*[local-name()='SpecifiedTradePaymentTerms']//*[local-name()='DateTimeString']";

        return new ExtractedCostInvoiceDraft(
            invoiceNumber: $this->xpStr($xp, "/*/*[local-name()='ExchangedDocument']/*[local-name()='ID']"),
            invoiceKind: $typeCode === '381' ? 'KOR' : 'VAT',
            sellerTaxId: $this->xpStr($xp, $sellerTaxPath),
            sellerName: $this->xpStr($xp, "{$agr}/*[local-name()='SellerTradeParty']/*[local-name()='Name']"),
            issueDate: $this->normalizeCiiDate(
                $this->xpStr($xp, "/*/*[local-name()='ExchangedDocument']//*[local-name()='DateTimeString']")
            ),
            currency: $this->xpStr($xp, "{$set}/*[local-name()='InvoiceCurrencyCode']"),
            subtotal: $this->xpStr($xp, "{$sum}/*[local-name()='TaxBasisTotalAmount']") ?: self::ZERO_MONEY,
            taxTotal: $this->xpStr($xp, "{$sum}/*[local-name()='TaxTotalAmount']") ?: self::ZERO_MONEY,
            grandTotal: $this->xpStr($xp, "{$sum}/*[local-name()='GrandTotalAmount']") ?: self::ZERO_MONEY,
            extractionMethod: $methodOverride !== '' ? $methodOverride : 'local_xml_cii',
            acquisitionSource: self::ACQ_XML_IMPORT,
            sellerCountryCode: $this->xpStr($xp, $countryPath),
            sellerIban: $this->xpStr($xp, $ibanPath),
            buyerTaxId: $this->xpStr($xp, $buyerTaxPath),
            buyerName: $this->xpStr($xp, "{$agr}/*[local-name()='BuyerTradeParty']/*[local-name()='Name']"),
            saleDate: $this->normalizeCiiDate($this->xpStr($xp, $delivDatePath)),
            paymentDueDate: $this->normalizeCiiDate($this->xpStr($xp, $dueDatePath)),
            rawXml: $rawXml,
            xmlSha256Hex: $shaHex,
            lines: $this->extractCiiLines($xp, $tx),
        );
    }

    /** @return list<array<string, string>> */
    private function extractUblLines(DOMXPath $xp, bool $isCreditNote): array
    {
        $lineTag = $isCreditNote ? 'CreditNoteLine' : 'InvoiceLine';
        $qtyTag = $isCreditNote ? 'CreditedQuantity' : 'InvoicedQuantity';
        $skuExpr = "*[local-name()='Item']/*[local-name()='SellersItemIdentification']/*[local-name()='ID']";
        $rateExpr = ".//*[local-name()='ClassifiedTaxCategory']/*[local-name()='Percent']";

        $lines = [];
        foreach ($this->xpElements($xp, "/*/*[local-name()='{$lineTag}']") as $ln) {
            $qtyNode = $this->xpElements($xp, "*[local-name()='{$qtyTag}']", $ln)[0] ?? null;
            $unitCode = $qtyNode instanceof DOMElement ? trim($qtyNode->getAttribute('unitCode')) : '';
            $rate = $this->xpStr($xp, $rateExpr, $ln);
            $lines[] = [
                'item_name' => $this->xpStr($xp, "*[local-name()='Item']/*[local-name()='Name']", $ln) ?: 'Item',
                'sku' => $this->xpStr($xp, $skuExpr, $ln),
                'unit' => $unitCode !== '' ? $unitCode : self::DEFAULT_UNIT,
                'quantity' => $qtyNode instanceof DOMElement ? trim($qtyNode->textContent) : '1',
                'unit_price' => $this->xpStr($xp, "*[local-name()='Price']/*[local-name()='PriceAmount']", $ln),
                'net_amount' => $this->xpStr($xp, "*[local-name()='LineExtensionAmount']", $ln),
                'tax_percent' => $rate,
                'tax_code' => $rate,
                'tax_amount' => $this->xpStr($xp, "*[local-name()='TaxTotal']/*[local-name()='TaxAmount']", $ln),
            ];
        }

        return $lines;
    }

    /** @return list<array<string, string>> */
    private function extractCiiLines(DOMXPath $xp, string $txBase): array
    {
        $nameExpr = ".//*[local-name()='SpecifiedTradeProduct']/*[local-name()='Name']";
        $priceExpr = ".//*[local-name()='NetPriceProductTradePrice']/*[local-name()='ChargeAmount']";
        $rateExpr = ".//*[local-name()='ApplicableTradeTax']/*[local-name()='RateApplicablePercent']";

        $lines = [];
        foreach ($this->xpElements($xp, "{$txBase}/*[local-name()='IncludedSupplyChainTradeLineItem']") as $ln) {
            $rate = $this->xpStr($xp, $rateExpr, $ln);
            $lines[] = [
                'item_name' => $this->xpStr($xp, $nameExpr, $ln) ?: 'Item',
                'quantity' => $this->xpStr($xp, ".//*[local-name()='BilledQuantity']", $ln) ?: '1',
                'unit_price' => $this->xpStr($xp, $priceExpr, $ln),
                'net_amount' => $this->xpStr($xp, ".//*[local-name()='LineTotalAmount']", $ln),
                'tax_percent' => $rate,
                'tax_code' => $rate,
            ];
        }

        return $lines;
    }

    private function extractUblAddress(DOMXPath $xp, string $partyPath): string
    {
        $street = $this->xpStr($xp, "{$partyPath}/*[local-name()='PostalAddress']/*[local-name()='StreetName']");
        $city = $this->xpStr($xp, "{$partyPath}/*[local-name()='PostalAddress']/*[local-name()='CityName']");

        return trim($street . ' ' . $city);
    }

    private function normalizeCiiDate(string $raw): string
    {
        $digits = (string) preg_replace('/\D/', '', $raw);

        return strlen($digits) === 8
            ? sprintf('%s-%s-%s', substr($digits, 0, 4), substr($digits, 4, 2), substr($digits, 6, 2))
            : trim($raw);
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
