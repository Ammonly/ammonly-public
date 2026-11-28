<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Infrastructure\Protocol\Imap\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Mail\Application\Service\Encoding\MailCharsetConverter;
use App\Modules\Mail\Application\Service\Encoding\Rfc2231ParameterDecoder;
use App\Modules\Mail\Application\Service\Formatter\PlainTextAndMarkdownMailFormatter;
use App\Modules\Mail\Application\Service\MimeDecoderService;
use App\Modules\Mail\Domain\Contract\MimeDecoderInterface;
use App\Modules\Mail\Domain\Model\MailAttachmentDto;
use App\Modules\Mail\Domain\Model\MailMessageDetailDto;
use App\Modules\Mail\Domain\Model\MailMessageSummaryDto;

/**
 * Universal RFC 822 MIME Parser.
 *
 * @phpstan-type MimeParseBuffers array{
 *     html: string,
 *     text: string,
 *     attachments: list<MailAttachmentDto>,
 *     cidMap: array<string, string>
 * }
 */
final readonly class ImapMimeParser
{
    private const string MIME_TEXT_PLAIN = 'text/plain';
    private const string MIME_RFC822 = 'message/rfc822';
    private const string MIME_OCTET_STREAM = 'application/octet-stream';
    private const int MAX_MIME_DEPTH = 16;
    private const int MAX_MIME_PARTS = 200;
    private const array FIRST_WINS_HEADERS = [
        'authentication-results',
        'received-spf',
        'arc-authentication-results',
    ];

    private MimeSecurityHeaderResolver $securityResolver;
    private MimeSummaryEnricher $summaryEnricher;
    private Rfc2231ParameterDecoder $paramDecoder;
    private MailCharsetConverter $charsetConverter;
    private PlainTextAndMarkdownMailFormatter $textFormatter;

    public function __construct(
        private MimeDecoderInterface $decoder,
        ?MimeSecurityHeaderResolver $securityResolver = null,
        ?MimeSummaryEnricher $summaryEnricher = null
    ) {
        $this->securityResolver = $securityResolver ?? new MimeSecurityHeaderResolver();
        $this->summaryEnricher = $summaryEnricher ?? new MimeSummaryEnricher($this->decoder);
        $this->charsetConverter = new MailCharsetConverter();
        $this->paramDecoder = new Rfc2231ParameterDecoder($this->decoder, $this->charsetConverter);
        $this->textFormatter = new PlainTextAndMarkdownMailFormatter();
    }

    public function parseMessage(
        string $rawSource,
        MailMessageSummaryDto $summary,
        ?string $charsetOverride = null
    ): MailMessageDetailDto {
        [$headerBlock, $bodyBlock] = $this->splitHeaderAndBody($rawSource);
        $headers = $this->parseHeaders($headerBlock);

        $spfStatus   = $this->securityResolver->resolveSpfStatus($headers);
        $dkimStatus  = $this->securityResolver->resolveDkimStatus($headers);
        $dmarcStatus = $this->securityResolver->resolveDmarcStatus($headers);

        $contentType = (string) ($headers['content-type'] ?? self::MIME_TEXT_PLAIN);
        $encoding    = (string) ($headers['content-transfer-encoding'] ?? '7bit');

        /** @var MimeParseBuffers $buffers */
        $buffers = ['html' => '', 'text' => '', 'attachments' => [], 'cidMap' => []];
        $isMultipart = (bool) preg_match('/multipart\/[a-z\-]+/i', $contentType);
        $boundary = $this->paramDecoder->extractParameter($contentType, 'boundary');
        if ($isMultipart && $boundary !== null && $boundary !== '') {
            $this->parseMultipart($bodyBlock, $boundary, $buffers, '', $charsetOverride);
        } else {
            $this->processTextPart($bodyBlock, $encoding, $contentType, $buffers, $charsetOverride);
        }

        foreach ($buffers['cidMap'] as $cid => $dataUri) {
            $buffers['html'] = str_ireplace('cid:' . $cid, $dataUri, $buffers['html']);
        }

        $hasDownloadableAttachments = array_any(
            $buffers['attachments'],
            static fn(MailAttachmentDto $att): bool => !$att->isInline
        );
        $rawBcc = (string) ($headers['bcc'] ?? '');
        $parsedBcc = $rawBcc !== '' ? $this->summaryEnricher->parseAddressList($rawBcc) : [];
        $enrichedSummary = $this->summaryEnricher->enrichSummary($headers, $summary, $hasDownloadableAttachments);

        return new MailMessageDetailDto(
            summary: $enrichedSummary,
            htmlBody: $buffers['html'] !== ''
                ? $buffers['html']
                : $this->textFormatter->formatPlainTextToHtml($buffers['text']),
            textBody: $buffers['text'],
            attachments: $buffers['attachments'],
            headers: $headers,
            replyTo: isset($headers['reply-to']) ? [$this->decoder->decodeHeader((string) $headers['reply-to'])] : [],
            bcc: $parsedBcc,
            spfStatus: $spfStatus,
            dkimStatus: $dkimStatus,
            dmarcStatus: $dmarcStatus
        );
    }

    /** @return array{0: string, 1: string} */
    private function splitHeaderAndBody(string $source): array
    {
        $parts = preg_split("/\r?\n\r?\n/", $source, 2);
        return [$parts[0] ?? '', $parts[1] ?? ''];
    }

    /** @return array<string, string> */
    private function parseHeaders(string $headerBlock): array
    {
        $headers = [];
        $unfolded = (string) preg_replace("/\r?\n[ \t]+/", ' ', $headerBlock);
        foreach (explode("\n", str_replace("\r", '', $unfolded)) as $line) {
            $colonPos = strpos($line, ':');
            if ($colonPos !== false) {
                $key = strtolower(trim(substr($line, 0, $colonPos)));
                $val = trim(substr($line, $colonPos + 1));
                if (in_array($key, self::FIRST_WINS_HEADERS, true) && array_key_exists($key, $headers)) {
                    continue;
                }
                $headers[$key] = $val;
            }
        }

        return $headers;
    }

    /**
     * @param MimeParseBuffers $buffers
     * @param-out MimeParseBuffers $buffers
     */
    private function parseMultipart(
        string $body,
        string $boundary,
        array &$buffers,
        string $partPrefix,
        ?string $charsetOverride = null,
    ): void {
        $depth = $partPrefix === '' ? 0 : (substr_count($partPrefix, '.') + 1);
        if ($depth > self::MAX_MIME_DEPTH || count($buffers['attachments']) >= self::MAX_MIME_PARTS) {
            return;
        }

        $sections = explode('--' . $boundary, $body);
        array_shift($sections);

        $partIndex = 1;
        foreach ($sections as $section) {
            if (str_starts_with(ltrim($section), '--') || count($buffers['attachments']) >= self::MAX_MIME_PARTS) {
                break;
            }
            $trimmed = trim($section);
            if ($trimmed === '') {
                continue;
            }
            $partId = $partPrefix === '' ? (string) $partIndex : sprintf('%s.%d', $partPrefix, $partIndex);
            $partIndex++;
            $this->processMultipartSection($trimmed, $partId, $buffers, $charsetOverride);
        }
    }

    /**
     * @param MimeParseBuffers $buffers
     * @param-out MimeParseBuffers $buffers
     */
    private function processMultipartSection(
        string $trimmed,
        string $partId,
        array &$buffers,
        ?string $charsetOverride = null,
    ): void {
        [$partHeadersRaw, $partBodyRaw] = $this->splitHeaderAndBody($trimmed);
        $partHeaders = $this->parseHeaders($partHeadersRaw);
        $contentType = (string) ($partHeaders['content-type'] ?? self::MIME_TEXT_PLAIN);
        $encoding    = (string) ($partHeaders['content-transfer-encoding'] ?? '7bit');
        $disposition = (string) ($partHeaders['content-disposition'] ?? '');

        if ($this->tryParseNestedMultipart($contentType, $partBodyRaw, $partId, $buffers, $charsetOverride)) {
            return;
        }

        $filename = $this->paramDecoder->extractFilename($disposition, $contentType);
        $contentId = isset($partHeaders['content-id']) ? trim($partHeaders['content-id'], '<>') : null;

        if ($this->isAttachmentPart($disposition, $filename, $contentId)) {
            $meta = [
                'partId' => $partId, 'encoding' => $encoding, 'contentType' => $contentType,
                'disposition' => $disposition, 'filename' => $filename, 'contentId' => $contentId,
                'charsetOverride' => $charsetOverride,
            ];
            $this->processAttachmentPart($meta, $partBodyRaw, $buffers);
        } else {
            $this->processTextPart($partBodyRaw, $encoding, $contentType, $buffers, $charsetOverride);
        }
    }

    /**
     * @param MimeParseBuffers $buffers
     * @param-out MimeParseBuffers $buffers
     */
    private function tryParseNestedMultipart(
        string $contentType,
        string $partBodyRaw,
        string $partId,
        array &$buffers,
        ?string $charsetOverride = null,
    ): bool {
        $isNestedMultipart = (bool) preg_match('/multipart\/[a-z\-]+/i', $contentType);
        $boundary = $this->paramDecoder->extractParameter($contentType, 'boundary');
        if ($isNestedMultipart && $boundary !== null && $boundary !== '') {
            $this->parseMultipart($partBodyRaw, $boundary, $buffers, $partId, $charsetOverride);
            return true;
        }
        return false;
    }

    private function isAttachmentPart(string $disposition, ?string $filename, ?string $contentId): bool
    {
        $hasFilename = $filename !== null && $filename !== '';
        $isExplicitAttachment = str_contains(strtolower($disposition), 'attachment');
        return $isExplicitAttachment || $hasFilename || ($contentId !== null);
    }

    /**
     * @param array<string, string|null> $meta
     * @param MimeParseBuffers           $buffers
     * @param-out MimeParseBuffers       $buffers
     */
    private function processAttachmentPart(array $meta, string $partBodyRaw, array &$buffers): void
    {
        $partId = (string) ($meta['partId'] ?? '');
        $encoding = (string) ($meta['encoding'] ?? '7bit');
        $contentType = (string) ($meta['contentType'] ?? self::MIME_OCTET_STREAM);
        $disposition = (string) ($meta['disposition'] ?? '');
        $filename = isset($meta['filename']) ? (string) $meta['filename'] : null;
        $contentId = isset($meta['contentId']) ? (string) $meta['contentId'] : null;

        $content = $this->decoder->decodeTransferEncoding($partBodyRaw, $encoding);
        $mimeOnly = strtolower(trim(explode(';', $contentType)[0] ?? self::MIME_OCTET_STREAM));
        $isExplicitAttachment = str_contains(strtolower($disposition), 'attachment');
        $isInline = ($contentId !== null)
            || (str_contains(strtolower($disposition), 'inline') && !$isExplicitAttachment);

        $defaultName = $mimeOnly === self::MIME_RFC822 ? 'message_' . $partId . '.eml' : 'attachment_' . $partId;
        $buffers['attachments'][] = new MailAttachmentDto(
            partId: $partId,
            filename: $filename ?? $defaultName,
            mimeType: $mimeOnly,
            size: strlen($content),
            contentId: $contentId,
            isInline: $isInline,
            disposition: $disposition,
            content: $content
        );

        if ($contentId !== null && str_starts_with($mimeOnly, 'image/')) {
            $buffers['cidMap'][$contentId] = sprintf('data:%s;base64,%s', $mimeOnly, base64_encode($content));
        } elseif ($mimeOnly === self::MIME_RFC822 && $content !== '') {
            $override = isset($meta['charsetOverride']) ? (string) $meta['charsetOverride'] : null;
            $buffers['html'] .= $this->renderEmbeddedRfc822Part($content, $override);
        }
    }

    /**
     * @param MimeParseBuffers     $buffers
     * @param-out MimeParseBuffers $buffers
     */
    private function processTextPart(
        string $partBodyRaw,
        string $encoding,
        string $contentType,
        array &$buffers,
        ?string $charsetOverride = null,
    ): void {
        $decoded = $this->decoder->decodeTransferEncoding($partBodyRaw, $encoding);
        $lowerCt = strtolower($contentType);
        if (str_contains($lowerCt, self::MIME_RFC822)) {
            $buffers['html'] .= $this->renderEmbeddedRfc822Part($decoded, $charsetOverride);
            return;
        }
        if (str_contains($lowerCt, 'message/delivery-status')) {
            $buffers['html'] .= $this->textFormatter->formatDeliveryStatusHtml($decoded);
            return;
        }

        $isHtml = str_contains($lowerCt, 'text/html');
        $utf8 = $this->convertPartToUtf8($decoded, $contentType, $isHtml, $charsetOverride);
        $this->assignConvertedTextToBuffers($lowerCt, $isHtml, $utf8, $buffers);
    }

    private function convertPartToUtf8(
        string $decoded,
        string $contentType,
        bool $isHtml,
        ?string $charsetOverride
    ): string {
        if ($charsetOverride !== null && $charsetOverride !== '') {
            return $this->decoder instanceof MimeDecoderService
                ? $this->decoder->convertToUtf8WithOverride($decoded, $charsetOverride, true)
                : $this->charsetConverter->toUtf8($decoded, $charsetOverride, true);
        }

        $declared = $this->extractExplicitCharset($contentType);
        if ($declared === null && $isHtml) {
            $declared = $this->charsetConverter->sniffHtmlMetaCharset($decoded);
        }

        return $this->decoder->convertToUtf8($decoded, $declared ?? 'UTF-8');
    }

    /**
     * @param MimeParseBuffers     $buffers
     * @param-out MimeParseBuffers $buffers
     */
    private function assignConvertedTextToBuffers(
        string $lowerCt,
        bool $isHtml,
        string $utf8,
        array &$buffers
    ): void {
        if ($isHtml && $buffers['html'] === '') {
            $buffers['html'] = $utf8;
            return;
        }
        if (str_contains($lowerCt, 'text/markdown')) {
            $buffers['text'] = $buffers['text'] !== '' ? $buffers['text'] : $utf8;
            $buffers['html'] = $buffers['html'] !== ''
                ? $buffers['html']
                : $this->textFormatter->formatMarkdownToHtml($utf8);
            return;
        }
        if (str_contains($lowerCt, self::MIME_TEXT_PLAIN) && $buffers['text'] === '') {
            if ($this->decoder instanceof MimeDecoderService && str_contains($utf8, 'begin ')) {
                $extracted = $this->decoder->extractInlineUuencodedBlocks($utf8);
                $utf8 = $extracted['cleanText'];
                foreach ($extracted['attachments'] as $idx => $uuAtt) {
                    $buffers['attachments'][] = new MailAttachmentDto(
                        partId: 'uu.' . ($idx + 1),
                        filename: $uuAtt['filename'],
                        mimeType: self::MIME_OCTET_STREAM,
                        size: strlen($uuAtt['content']),
                        contentId: null,
                        isInline: false,
                        disposition: 'attachment',
                        content: $uuAtt['content']
                    );
                }
            }
            $buffers['text'] = $utf8;
        }
    }

    private function renderEmbeddedRfc822Part(string $rawRfc822, ?string $charsetOverride = null): string
    {
        [$hdrRaw] = $this->splitHeaderAndBody($rawRfc822);
        $hdrs = $this->parseHeaders($hdrRaw);
        $subSummary = new MailMessageSummaryDto('0', null, '(Attached Message)', '', '');
        $nested = $this->parseMessage($rawRfc822, $subSummary, $charsetOverride);

        return $this->textFormatter->formatEmbeddedRfc822Html($hdrs, $nested->htmlBody);
    }

    private function extractExplicitCharset(string $contentType): ?string
    {
        $charset = $this->paramDecoder->extractParameter($contentType, 'charset');
        return $charset !== null && trim($charset) !== '' ? trim($charset) : null;
    }
}
