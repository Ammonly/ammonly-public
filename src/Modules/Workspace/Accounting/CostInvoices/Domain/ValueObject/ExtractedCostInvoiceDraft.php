<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\CostInvoices\Domain\ValueObject;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Canonical normalized purchase/cost invoice draft extracted either deterministically from
 * structured XML / hybrid PDF (FA(1..3), FA_RR, UBL/PEF, CII/ZUGFeRD) or via Multimodal AI OCR.
 */
final readonly class ExtractedCostInvoiceDraft
{
    /**
     * @param list<array<string, mixed>> $lines
     * @param list<string>               $lowConfidenceFields
     * @param list<string>               $warnings
     */
    public function __construct(
        public string $invoiceNumber,
        public string $invoiceKind,
        public string $sellerTaxId,
        public string $sellerName,
        public string $issueDate,
        public string $currency,
        public string $subtotal,
        public string $taxTotal,
        public string $grandTotal,
        public string $extractionMethod,
        public string $acquisitionSource,
        public ?string $ksefNumber = null,
        public ?string $sellerCountryCode = null,
        public ?string $sellerAddress = null,
        public ?string $sellerIban = null,
        public ?string $sellerSwift = null,
        public ?string $buyerTaxId = null,
        public ?string $buyerName = null,
        public ?string $saleDate = null,
        public ?string $paymentDueDate = null,
        public string $exchangeRate = '1.000000',
        public bool $isSplitPayment = false,
        public ?string $rawXml = null,
        public ?string $xmlSha256Hex = null,
        public float $confidenceScore = 1.0,
        public array $lowConfidenceFields = [],
        public array $warnings = [],
        public array $lines = [],
        public ?string $modelIdentifier = null,
    ) {
    }

    public function isLocalExtraction(): bool
    {
        return str_starts_with($this->extractionMethod, 'local_');
    }

    /**
     * Builds the canonical column/API payload for `#72 cost_invoices` creation in `verification` status.
     *
     * @return array<string, mixed>
     */
    public function toRecordPayload(?int $sourceDocumentId = null, ?string $sourceFileSha256 = null): array
    {
        $ksefNo = self::nullIfEmpty($this->ksefNumber);
        $meta = [
            'confidence_score' => round($this->confidenceScore, 3),
            'low_confidence_fields' => array_values(array_unique($this->lowConfidenceFields)),
            'warnings' => array_values(array_unique($this->warnings)),
            'is_local_extraction' => $this->isLocalExtraction(),
            'model_identifier' => $this->modelIdentifier,
        ];

        $partiesJson = json_encode($this->buildPartiesMap(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $linesJson = json_encode($this->lines, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return [
            'invoice_number' => self::defaultIfEmpty($this->invoiceNumber, 'DRAFT-IMPORT'),
            'ksef_number' => $ksefNo,
            'invoice_kind' => self::defaultIfEmpty($this->invoiceKind, 'VAT'),
            'invoice_status' => 'verification',
            'acquisition_source' => $this->acquisitionSource,
            'ksef_subject_role' => $ksefNo !== null ? 'Subject2' : 'outside_ksef',
            'seller_nip' => self::defaultIfEmpty($this->sellerTaxId, 'UNKNOWN'),
            'seller_name' => self::defaultIfEmpty($this->sellerName, 'Unknown Supplier'),
            'seller_iban' => self::nullIfEmpty($this->sellerIban),
            'issue_date' => $this->issueDate,
            'sale_date' => self::nullIfEmpty($this->saleDate),
            'payment_due_date' => self::nullIfEmpty($this->paymentDueDate),
            'currency' => $this->currency,
            'exchange_rate' => $this->exchangeRate,
            'subtotal' => $this->subtotal,
            'tax_total' => $this->taxTotal,
            'grand_total' => $this->grandTotal,
            'remaining_amount' => $this->grandTotal,
            'payment_status' => 'unpaid',
            'is_split_payment_p18a' => $this->isSplitPayment ? 1 : 0,
            'source_scan_document_id' => $sourceDocumentId,
            'source_file_sha256' => $sourceFileSha256,
            'extraction_method' => $this->extractionMethod,
            'extraction_metadata_json' => json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'xml_sha256_hex' => $this->xmlSha256Hex,
            'fa3_xml' => $this->rawXml,
            'parsed_parties_json' => $partiesJson,
            'parsed_lines_json' => $linesJson,
            'items' => $this->lines,
        ];
    }

    /**
     * Compact summary suitable for REST API responses and AI Copilot context injection.
     *
     * @return array<string, mixed>
     */
    public function toSummaryArray(): array
    {
        return [
            'invoice_number' => $this->invoiceNumber,
            'invoice_kind' => $this->invoiceKind,
            'ksef_number' => $this->ksefNumber,
            'seller_nip' => $this->sellerTaxId,
            'seller_name' => $this->sellerName,
            'seller_country_code' => $this->sellerCountryCode,
            'seller_iban' => $this->sellerIban,
            'issue_date' => $this->issueDate,
            'sale_date' => $this->saleDate,
            'payment_due_date' => $this->paymentDueDate,
            'currency' => $this->currency,
            'subtotal' => $this->subtotal,
            'tax_total' => $this->taxTotal,
            'grand_total' => $this->grandTotal,
            'is_split_payment_p18a' => $this->isSplitPayment,
            'extraction_method' => $this->extractionMethod,
            'is_local_extraction' => $this->isLocalExtraction(),
            'confidence_score' => round($this->confidenceScore, 3),
            'low_confidence_fields' => $this->lowConfidenceFields,
            'warnings' => $this->warnings,
            'lines_count' => count($this->lines),
        ];
    }

    /** @return array<string, array<string, string>> */
    private function buildPartiesMap(): array
    {
        $notEmpty = static fn(?string $v): bool => $v !== null && $v !== '';

        return [
            'seller' => array_filter([
                'nip' => $this->sellerTaxId,
                'name' => $this->sellerName,
                'country_code' => $this->sellerCountryCode,
                'address_line_1' => $this->sellerAddress,
            ], $notEmpty),
            'buyer' => array_filter([
                'nip' => $this->buyerTaxId,
                'name' => $this->buyerName,
            ], $notEmpty),
        ];
    }

    private static function nullIfEmpty(?string $value): ?string
    {
        $trimmed = $value !== null ? trim($value) : '';

        return $trimmed !== '' ? $trimmed : null;
    }

    private static function defaultIfEmpty(string $value, string $fallback): string
    {
        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : $fallback;
    }
}
