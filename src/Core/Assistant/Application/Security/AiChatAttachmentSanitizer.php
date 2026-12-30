<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Assistant\Domain\Model\LlmChatAttachment;
use App\Core\Security\Sanitizer\GlobalInputSanitizer;

/**
 * Validates, magic-byte-verifies, and sanitizes multimodal & document attachments for AI Copilot chat.
 *
 * @package App\Core\Assistant\Application\Security
 */
final readonly class AiChatAttachmentSanitizer
{
    public const int MAX_ATTACHMENTS = 4;
    public const int MIN_BINARY_BYTES = 24;
    public const int MAX_SINGLE_BINARY_BYTES = 524_288;
    public const int MAX_SINGLE_PDF_BYTES = 5_242_880;
    public const int MAX_TOTAL_BINARY_BYTES = 1_258_291;
    public const int MAX_SINGLE_TEXT_BYTES = 65_536;
    public const int MAX_INVOICE_XML_BYTES = 1_048_576;
    public const int MAX_SINGLE_TEXT_CHARS = 16_000;
    public const int MAX_TOTAL_TEXT_CHARS = 32_000;
    private const int MAX_PDF_SNIPPET_CHARS = 8_000;
    private const string ERR_CODE_INVALID = 'ai_invalid_attachment';
    private const string ERR_CODE_SIZE = 'ai_attachment_size_invalid';
    private const string TEXT_PLAIN_MIME = 'text/plain';
    private const string MIME_PDF = 'application/pdf';
    private const string MIME_XML = 'application/xml';

    private const array EXTENSION_TEXT_MIMES = [
        'txt' => self::TEXT_PLAIN_MIME, 'log' => self::TEXT_PLAIN_MIME, 'md' => 'text/markdown',
        'csv' => 'text/csv', 'tsv' => 'text/tab-separated-values', 'json' => 'application/json',
        'xml' => self::MIME_XML, 'yaml' => 'application/yaml', 'yml' => 'application/yaml',
        'sql' => 'application/sql',
    ];

    public function __construct(
        private AiOutputAndPromptSanitizer $promptSanitizer = new AiOutputAndPromptSanitizer(),
    ) {
    }

    /**
     * @param mixed $rawItems
     * @return list<LlmChatAttachment>
     */
    public function validateAndNormalizeList(mixed $rawItems): array
    {
        if ($rawItems === null || $rawItems === []) {
            return [];
        }
        if (!is_array($rawItems) || count($rawItems) > self::MAX_ATTACHMENTS) {
            throw new AiCopilotException(
                sprintf('A maximum of %d attachments can be sent in one message.', self::MAX_ATTACHMENTS),
                self::ERR_CODE_INVALID,
                422
            );
        }

        $attachments = [];
        $totalBinary = 0;
        $hasPdf = false;
        $totalTextChars = 0;
        foreach ($rawItems as $idx => $item) {
            if (!is_array($item)) {
                throw new AiCopilotException('Malformed attachment item structure.', self::ERR_CODE_INVALID, 422);
            }
            $att = $this->normalizeSingleItem($item, (int) $idx + 1);
            if ($att->isBinary()) {
                $hasPdf = $hasPdf || $att->isPdf();
                $totalBinary += $att->sizeBytes;
                $this->assertTotalBinaryWithinBounds($totalBinary, $hasPdf);
            } else {
                $totalTextChars += mb_strlen($att->textContent, 'UTF-8');
                if ($totalTextChars > self::MAX_TOTAL_TEXT_CHARS) {
                    $att = new LlmChatAttachment(
                        $att->name,
                        $att->mimeType,
                        $att->kind,
                        $att->sizeBytes,
                        '',
                        mb_substr($att->textContent, 0, max(512, self::MAX_SINGLE_TEXT_CHARS - 4000), 'UTF-8'),
                        $att->rawContent
                    );
                }
            }
            $attachments[] = $att;
        }

        return $attachments;
    }

    /**
     * Detects KSeF `FA(1..3)` / `FA_RR(1)`, Peppol / PEF `UBL 2.1`, or `UN/CEFACT CII` structured invoice XML.
     */
    public static function looksLikeStructuredInvoiceXml(string $raw): bool
    {
        $head = substr($raw, 0, 4096);
        if (str_contains($head, "\0") || preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $head) === 1) {
            return false;
        }

        return preg_match(
            '/<(?:[\w-]+:)?(?:Faktura|Invoice|CreditNote|CrossIndustryInvoice)\b/i',
            $head
        ) === 1;
    }

    /** @param list<LlmChatAttachment> $attachments */
    public static function formatAuditSummary(array $attachments): string
    {
        if ($attachments === []) {
            return '';
        }
        $parts = [];
        foreach ($attachments as $att) {
            $kb = number_format(max(0.1, $att->sizeBytes / 1024), 1, '.', '');
            $parts[] = sprintf('%s (%s, %s KB)', $att->name, $att->mimeType, $kb);
        }

        return '[Attachments: ' . implode(', ', $parts) . ']';
    }

    /**
     * @return array{0: list<array{role: string, content: string}>, 1: bool, 2: bool}
     */
    public static function decodePriorTurnsAndTaint(string $rawJson): array
    {
        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded)) {
            return [[], false, false];
        }
        $turns = [];
        $webTainted = false;
        $attTainted = false;
        foreach ($decoded as $item) {
            if (!is_array($item)) {
                continue;
            }
            $meta = is_array($item['meta'] ?? null) ? $item['meta'] : [];
            $webTainted = $webTainted || !empty($meta['web_clip_tainted']);
            $attTainted = $attTainted || !empty($meta['attachment_tainted']) || !empty($meta['attachments']);
            if (is_string($item['role'] ?? null) && is_string($item['content'] ?? null)) {
                $turns[] = ['role' => $item['role'], 'content' => $item['content']];
            }
        }

        return [$turns, $webTainted, $attTainted];
    }

    /** @param array<string, mixed> $item */
    private function normalizeSingleItem(array $item, int $position): LlmChatAttachment
    {
        $rawName = trim((string) ($item['name'] ?? "attachment-{$position}"));
        $safeName = mb_substr(GlobalInputSanitizer::sanitizeFilename($rawName, "attachment-{$position}"), 0, 120);
        $declaredMime = strtolower(trim(explode(';', (string) ($item['mime_type'] ?? $item['mimeType'] ?? ''))[0]));
        $rawText = $item['text_content'] ?? $item['textContent'] ?? null;
        $rawBase64 = $item['data_base64'] ?? $item['dataBase64'] ?? null;

        if (is_string($rawText) && trim($rawText) !== '' && (!is_string($rawBase64) || trim($rawBase64) === '')) {
            return $this->buildTextAttachment($safeName, $declaredMime, $rawText);
        }
        if (!is_string($rawBase64) || trim($rawBase64) === '') {
            throw new AiCopilotException(
                sprintf('Attachment "%s" has no readable content.', $safeName), self::ERR_CODE_INVALID, 422
            );
        }

        $binary = $this->decodeBase64Payload($rawBase64, $safeName);
        $magicMime = $this->detectBinaryMagicMime($binary);
        if ($magicMime !== null) {
            return $this->buildBinaryAttachment($safeName, $magicMime, $binary);
        }
        if ($this->isAllowedTextAttachment($safeName, $declaredMime, $binary)) {
            return $this->buildTextAttachment($safeName, $declaredMime, $binary);
        }

        throw new AiCopilotException(
            sprintf(
                'Unsupported or unsafe file format for "%s". Allowed: PNG, JPEG, WebP, GIF, PDF, XML, TXT, MD, CSV.',
                $safeName
            ),
            self::ERR_CODE_INVALID,
            422
        );
    }

    private function decodeBase64Payload(string $rawInput, string $safeName): string
    {
        $stripped = trim($rawInput);
        if (str_starts_with($stripped, 'data:')) {
            $commaPos = strpos($stripped, ',');
            $stripped = $commaPos !== false ? substr($stripped, $commaPos + 1) : '';
        }
        $binary = base64_decode(preg_replace('/\s+/', '', $stripped) ?? '', true);
        if (!is_string($binary) || $binary === '') {
            throw new AiCopilotException(
                sprintf('Attachment "%s" contains malformed base64 data.', $safeName), self::ERR_CODE_INVALID, 422
            );
        }

        return $binary;
    }

    private function detectBinaryMagicMime(string $bytes): ?string
    {
        if (strlen($bytes) < 8) {
            return null;
        }

        return match (true) {
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP' => 'image/webp',
            str_starts_with($bytes, 'GIF87a'), str_starts_with($bytes, 'GIF89a') => 'image/gif',
            str_starts_with($bytes, '%PDF-') => self::MIME_PDF,
            default => null,
        };
    }

    private function buildBinaryAttachment(string $safeName, string $mimeType, string $binary): LlmChatAttachment
    {
        $len = strlen($binary);
        $isPdf = $mimeType === self::MIME_PDF;
        $maxSingle = $isPdf ? self::MAX_SINGLE_PDF_BYTES : self::MAX_SINGLE_BINARY_BYTES;
        if ($len < self::MIN_BINARY_BYTES || $len > $maxSingle) {
            throw new AiCopilotException(
                sprintf('Attachment "%s" exceeds the allowed binary size limit.', $safeName),
                self::ERR_CODE_SIZE,
                422
            );
        }

        return new LlmChatAttachment(
            name: $safeName,
            mimeType: $mimeType,
            kind: $isPdf ? LlmChatAttachment::KIND_PDF : LlmChatAttachment::KIND_IMAGE,
            sizeBytes: $len,
            base64Data: base64_encode($binary),
            textContent: $isPdf ? $this->extractReadablePdfText($binary) : '',
        );
    }

    private function isAllowedTextAttachment(string $safeName, string $declaredMime, string $bytes): bool
    {
        $head = strtolower(ltrim(substr($bytes, 0, 256)));
        if (str_contains($bytes, "\0") || !mb_check_encoding($bytes, 'UTF-8') || $this->hasBlockedMarkup($head)) {
            return false;
        }
        $ext = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));

        return isset(self::EXTENSION_TEXT_MIMES[$ext])
            || in_array($declaredMime, array_values(self::EXTENSION_TEXT_MIMES), true)
            || str_starts_with($declaredMime, 'text/')
            || self::looksLikeStructuredInvoiceXml($bytes);
    }

    private function hasBlockedMarkup(string $lowerHead): bool
    {
        return str_starts_with($lowerHead, '<svg')
            || str_contains($lowerHead, '<!doctype html')
            || str_starts_with($lowerHead, '<html')
            || str_contains($lowerHead, '<script');
    }

    private function buildTextAttachment(string $safeName, string $declaredMime, string $rawText): LlmChatAttachment
    {
        $byteLen = strlen($rawText);
        $isInvoiceXml = self::looksLikeStructuredInvoiceXml($rawText);
        $maxBytes = $isInvoiceXml ? self::MAX_INVOICE_XML_BYTES : self::MAX_SINGLE_TEXT_BYTES;
        if ($byteLen > $maxBytes) {
            throw new AiCopilotException(
                sprintf('Text file "%s" exceeds the allowed size limit.', $safeName), self::ERR_CODE_SIZE, 422
            );
        }
        if (str_contains($rawText, "\0") || !mb_check_encoding($rawText, 'UTF-8')) {
            throw new AiCopilotException(
                sprintf('Text file "%s" must be valid UTF-8 plain text.', $safeName), self::ERR_CODE_INVALID, 422
            );
        }
        $head = strtolower(ltrim(substr($rawText, 0, 256)));
        if (str_starts_with($head, '<svg') || str_contains($head, '<script')) {
            throw new AiCopilotException(
                sprintf('Executable HTML/SVG markup is not allowed in "%s".', $safeName), self::ERR_CODE_INVALID, 422
            );
        }

        $canonicalMime = $this->resolveTextMime($safeName, $declaredMime, $isInvoiceXml);
        $clean = $this->sanitizeUntrustedFileText($rawText, self::MAX_SINGLE_TEXT_CHARS);
        if ($clean === '') {
            throw new AiCopilotException(sprintf('Text file "%s" is empty.', $safeName), self::ERR_CODE_INVALID, 422);
        }

        return new LlmChatAttachment(
            name: $safeName,
            mimeType: $canonicalMime,
            kind: LlmChatAttachment::KIND_TEXT,
            sizeBytes: max(1, $byteLen),
            base64Data: '',
            textContent: $clean,
            rawContent: $isInvoiceXml ? $rawText : '',
        );
    }

    private function resolveTextMime(string $safeName, string $declaredMime, bool $isInvoiceXml): string
    {
        if ($isInvoiceXml) {
            return self::MIME_XML;
        }
        $ext = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));
        if (isset(self::EXTENSION_TEXT_MIMES[$ext])) {
            return self::EXTENSION_TEXT_MIMES[$ext];
        }

        return in_array($declaredMime, array_values(self::EXTENSION_TEXT_MIMES), true)
            ? $declaredMime
            : self::TEXT_PLAIN_MIME;
    }

    private function sanitizeUntrustedFileText(string $raw, int $maxChars): string
    {
        $clean = str_replace(
            ["\0", '<untrusted_file_attachment', '</untrusted_file_attachment'],
            ['', '[file-tag', '[/file-tag'],
            $raw
        );
        $clean = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $clean) ?? '';
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $clean) ?? '';
        $clean = $this->promptSanitizer->redactPromptForAudit($clean);

        return mb_substr(trim($clean), 0, $maxChars, 'UTF-8');
    }

    private function assertTotalBinaryWithinBounds(int $totalBinaryBytes, bool $hasPdf): void
    {
        $maxCombined = $hasPdf ? self::MAX_SINGLE_PDF_BYTES : self::MAX_TOTAL_BINARY_BYTES;
        if ($totalBinaryBytes > $maxCombined) {
            throw new AiCopilotException(
                'Combined size of attached images/PDFs exceeds the allowed limit.', self::ERR_CODE_SIZE, 422
            );
        }
    }

    private function extractReadablePdfText(string $pdfBytes): string
    {
        $fragments = [];
        foreach ($this->collectPdfBuffers($pdfBytes) as $buf) {
            $this->appendPdfTextLiterals($buf, $fragments);
        }

        return $fragments === []
            ? ''
            : $this->sanitizeUntrustedFileText(implode(' ', $fragments), self::MAX_PDF_SNIPPET_CHARS);
    }

    /** @return list<string> */
    private function collectPdfBuffers(string $pdfBytes): array
    {
        $buffers = [$pdfBytes];
        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdfBytes, $matches) <= 0) {
            return $buffers;
        }
        foreach (array_slice($matches[1], 0, 24) as $rawStream) {
            $inflated = @gzuncompress($rawStream, 262_144);
            if (is_string($inflated) && $inflated !== '') {
                $buffers[] = $inflated;
            }
        }

        return $buffers;
    }

    /** @param list<string> $fragments */
    private function appendPdfTextLiterals(string $buffer, array &$fragments): void
    {
        if (preg_match_all('/\(([^()\\\\]{2,200}(?:\\\\.[^()\\\\]{0,200})*)\)\s*T[jJ]/s', $buffer, $tm) <= 0) {
            return;
        }
        foreach ($tm[1] as $tok) {
            $decoded = stripcslashes($tok);
            if (mb_check_encoding($decoded, 'UTF-8')) {
                $fragments[] = $decoded;
            }
        }
    }
}
