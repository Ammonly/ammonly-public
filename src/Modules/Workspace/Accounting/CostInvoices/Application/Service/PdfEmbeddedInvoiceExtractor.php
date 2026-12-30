<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\CostInvoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\CostInvoices\Domain\ValueObject\ExtractedCostInvoiceDraft;
use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;

/**
 * Pure-PHP PDF inspector that extracts:
 * 1. Embedded structured e-invoice XML streams (`ZUGFeRD`, `Factur-X`, `XRechnung`, `UBL`, `FA(3)`) for 0-token local
 *    parsing without external AI calls.
 * 2. Multi-page readable text literals (`Tj` / `TJ` operators across `FlateDecode` streams) for text-only local LLMs.
 * 3. Deterministic SEPA **EPC QR / GiroCode** payment payloads (`BCD\n002...`) without following untrusted URLs.
 */
final readonly class PdfEmbeddedInvoiceExtractor
{
    private const int MAX_DECOMPRESSED_STREAMS = 64;
    private const int MAX_STREAM_INFLATE_BYTES = 1_048_576;
    private const int MAX_EXTRACTED_TEXT_CHARS = 24_000;

    public function __construct(
        private StructuredInvoiceXmlParserService $xmlParser = new StructuredInvoiceXmlParserService(),
    ) {
    }

    /**
     * Inspects a PDF binary for an embedded EN 16931 / KSeF XML invoice attachment (`ZUGFeRD` / `Factur-X`).
     */
    public function tryExtractEmbeddedXmlInvoice(string $pdfBytes): ?ExtractedCostInvoiceDraft
    {
        if (!str_starts_with($pdfBytes, '%PDF-')) {
            return null;
        }
        foreach ($this->extractCandidateBuffers($pdfBytes) as $buffer) {
            $xmlCandidate = $this->locateEmbeddedInvoiceXml($buffer);
            if ($xmlCandidate === null) {
                continue;
            }
            try {
                return $this->xmlParser->parse($xmlCandidate, 'local_pdf_zugferd');
            } catch (InvoiceDomainException) {
                continue;
            }
        }

        return null;
    }

    /**
     * Extracts readable multi-page text from PDF streams (`Tj` and `TJ` arrays) for local text-model fallback.
     */
    public function extractReadableText(string $pdfBytes): string
    {
        if (!str_starts_with($pdfBytes, '%PDF-')) {
            return '';
        }
        $fragments = [];
        foreach ($this->extractCandidateBuffers($pdfBytes) as $buffer) {
            $this->collectTextOperators($buffer, $fragments);
        }
        if ($fragments === []) {
            return '';
        }
        $joined = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', ' ', implode(' ', $fragments)) ?? '';

        return mb_substr(trim($joined), 0, self::MAX_EXTRACTED_TEXT_CHARS, 'UTF-8');
    }

    /**
     * Parses a European Payments Council SEPA Credit Transfer QR payload (`EPC069-12` / GiroCode).
     *
     * @return array{
     *     bic: string,
     *     beneficiary_name: string,
     *     iban: string,
     *     currency: string,
     *     amount: string,
     *     reference: string
     * }|null
     */
    public static function parseEpcQrPayload(string $rawText): ?array
    {
        $pos = strpos($rawText, "BCD\n");
        if ($pos === false) {
            $pos = strpos($rawText, "BCD\r\n");
        }
        $lines = $pos !== false ? preg_split('/\r\n|\n|\r/', substr($rawText, $pos, 600)) : false;
        if (!is_array($lines) || count($lines) < 8 || trim($lines[0]) !== 'BCD' || trim($lines[3]) !== 'SCT') {
            return null;
        }

        $bic = trim($lines[4]);
        $name = trim($lines[5]);
        $iban = strtoupper((string) preg_replace('/\s+/', '', $lines[6]));
        [$currency, $amount] = ['', ''];
        if (preg_match('/^([A-Z]{3})(\d+(?:\.\d{1,2})?)$/', trim($lines[7]), $m) === 1) {
            [$currency, $amount] = [$m[1], $m[2]];
        }
        $ref = trim(($lines[9] ?? '') !== '' ? $lines[9] : ($lines[10] ?? ''));

        return ($iban !== '' && $name !== '')
            ? [
                'bic' => $bic,
                'beneficiary_name' => $name,
                'iban' => $iban,
                'currency' => $currency,
                'amount' => $amount,
                'reference' => $ref,
            ]
            : null;
    }

    /** @return list<string> */
    private function extractCandidateBuffers(string $pdfBytes): array
    {
        $buffers = [$pdfBytes];
        if (preg_match_all('/stream(?:\r\n|\n)(.*?)(?:\r\n|\n)endstream/s', $pdfBytes, $matches) <= 0) {
            return $buffers;
        }

        foreach (array_slice($matches[1], 0, self::MAX_DECOMPRESSED_STREAMS) as $rawStream) {
            $inflated = $this->inflatePdfStream($rawStream);
            if ($inflated !== null) {
                $buffers[] = $inflated;
            }
        }

        return $buffers;
    }

    private function inflatePdfStream(string $rawStream): ?string
    {
        $zlib = @gzuncompress($rawStream, self::MAX_STREAM_INFLATE_BYTES);
        if (is_string($zlib) && $zlib !== '') {
            return $zlib;
        }
        $rawDeflate = @gzinflate($rawStream, self::MAX_STREAM_INFLATE_BYTES);

        return (is_string($rawDeflate) && $rawDeflate !== '') ? $rawDeflate : null;
    }

    private function locateEmbeddedInvoiceXml(string $buffer): ?string
    {
        $tags = ['CrossIndustryInvoice', 'Faktura', 'Invoice', 'CreditNote'];
        foreach ($tags as $tag) {
            $pattern = sprintf(
                '/(?:<\?xml\b[^?]*\?>\s*)?<(?:([\w-]+):)?%s\b.*<\/(?:(?:\1:)?%s)>/s',
                $tag,
                $tag
            );
            if (preg_match($pattern, $buffer, $m) === 1 && $this->xmlParser->looksLikeInvoiceXml($m[0])) {
                return $m[0];
            }
        }

        return null;
    }

    /** @param list<string> $fragments */
    private function collectTextOperators(string $buffer, array &$fragments): void
    {
        if (preg_match_all('/\(([^()\\\\]{1,250}(?:\\\\.[^()\\\\]{0,250})*)\)\s*Tj/s', $buffer, $single) > 0) {
            foreach ($single[1] as $tok) {
                $this->pushDecodedPdfToken($tok, $fragments);
            }
        }
        if (preg_match_all('/\[(.*?)\]\s*TJ/s', $buffer, $arrays) <= 0) {
            return;
        }
        foreach ($arrays[1] as $arrBody) {
            if (preg_match_all('/\(([^()\\\\]{1,250}(?:\\\\.[^()\\\\]{0,250})*)\)/s', $arrBody, $parts) <= 0) {
                continue;
            }
            $word = [];
            foreach ($parts[1] as $piece) {
                $decoded = stripcslashes($piece);
                if (mb_check_encoding($decoded, 'UTF-8')) {
                    $word[] = $decoded;
                }
            }
            if ($word !== []) {
                $fragments[] = implode('', $word);
            }
        }
    }

    /** @param list<string> $fragments */
    private function pushDecodedPdfToken(string $rawToken, array &$fragments): void
    {
        $decoded = stripcslashes($rawToken);
        if ($decoded !== '' && mb_check_encoding($decoded, 'UTF-8')) {
            $fragments[] = $decoded;
        }
    }
}
