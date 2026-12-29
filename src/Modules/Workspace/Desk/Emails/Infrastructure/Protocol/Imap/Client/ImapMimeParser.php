<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Modules\Workspace\Desk\Emails\Application\Service\Encoding\MailCharsetConverter;
use App\Modules\Workspace\Desk\Emails\Application\Service\Encoding\Rfc2231ParameterDecoder;
use App\Modules\Workspace\Desk\Emails\Application\Service\Formatter\PlainTextAndMarkdownMailFormatter;
use App\Modules\Workspace\Desk\Emails\Application\Service\MimeDecoderService;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MimeDecoderInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailAttachmentDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageDetailDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageSummaryDto;

/**
 * @phpstan-type MimeParseBuffers array{
 *     html: string, text: string, attachments: list<MailAttachmentDto>, cidMap: array<string, string>
 * }
 * @phpstan-type MimeBudget array{parts: int, maxDepth: int, maxParts: int}
 */
final readonly class ImapMimeParser
{
    private const string MIME_TEXT_PLAIN = 'text/plain';
    private const string MIME_RFC822 = 'message/rfc822';
    private const string MIME_OCTET_STREAM = 'application/octet-stream';
    private const array FIRST_WINS_HEADERS = [
        'received', 'authentication-results', 'received-spf', 'arc-authentication-results',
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
        ?string $charsetOverride = null,
        int $initialDepth = 0,
    ): MailMessageDetailDto {
        /** @var MimeBudget $budget */
        $budget = [
            'parts'    => 0,
            'maxDepth' => RuntimeSettingResolver::getInt('mail.mime_max_depth', null, null, 16),
            'maxParts' => RuntimeSettingResolver::getInt('mail.mime_max_parts', null, null, 200),
        ];

        return $this->parseMessageWithBudget($rawSource, $summary, $charsetOverride, $initialDepth, $budget);
    }

    /** @param MimeBudget $budget @param-out MimeBudget $budget */
    private function parseMessageWithBudget(
        string $rawSource, MailMessageSummaryDto $summary, ?string $charsetOverride, int $initialDepth, array &$budget,
    ): MailMessageDetailDto {
        [$headerBlock, $bodyBlock] = $this->splitHeaderAndBody($rawSource);
        $headers = $this->parseHeaders($headerBlock);
        $spfStatus   = $this->securityResolver->resolveSpfStatus($headers);
        $dkimStatus  = $this->securityResolver->resolveDkimStatus($headers);
        $dmarcStatus = $this->securityResolver->resolveDmarcStatus($headers);
        $contentType = (string) ($headers['content-type'] ?? self::MIME_TEXT_PLAIN);

        /** @var MimeParseBuffers $buffers */
        $buffers = ['html' => '', 'text' => '', 'attachments' => [], 'cidMap' => []];
        $isMultipart = (bool) preg_match('/multipart\/[a-z\-]+/i', $contentType);
        $boundary = $this->paramDecoder->extractParameter($contentType, 'boundary');
        if ($isMultipart && $boundary !== null && $boundary !== '') {
            $this->parseMultipart($bodyBlock, $boundary, $buffers, '', $charsetOverride, $initialDepth, $budget);
        } else {
            $this->routeLeafPart('1', $headers, $bodyBlock, $buffers, $charsetOverride, $initialDepth, $budget);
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
                ? $buffers['html'] : $this->textFormatter->formatPlainTextToHtml($buffers['text']),
            textBody: $buffers['text'],
            attachments: $buffers['attachments'],
            headers: $headers,
            replyTo: isset($headers['reply-to']) ? [$this->decoder->decodeHeader((string) $headers['reply-to'])] : [],
            bcc: $parsedBcc,
            spfStatus: $spfStatus,
            dkimStatus: $dkimStatus,
            dmarcStatus: $dmarcStatus,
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
                if ($key === '' || str_starts_with($key, 'x-ammonly-')) {
                    continue;
                }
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
     * @param MimeParseBuffers $buffers @param-out MimeParseBuffers $buffers
     * @param MimeBudget       $budget  @param-out MimeBudget       $budget
     */
    private function parseMultipart(
        string $body, string $boundary, array &$buffers, string $partPrefix,
        ?string $charsetOverride, int $baseDepth, array &$budget,
    ): void {
        $depth = $baseDepth + ($partPrefix === '' ? 0 : (substr_count($partPrefix, '.') + 1));
        if ($depth > $budget['maxDepth'] || $budget['parts'] >= $budget['maxParts']) {
            return;
        }
        $sections = explode('--' . $boundary, $body);
        array_shift($sections);
        $partIndex = 1;
        foreach ($sections as $section) {
            if (str_starts_with(ltrim($section), '--') || $budget['parts'] >= $budget['maxParts']) {
                break;
            }
            $trimmed = trim($section);
            if ($trimmed === '') {
                continue;
            }
            $partId = $partPrefix === '' ? (string) $partIndex : sprintf('%s.%d', $partPrefix, $partIndex);
            $partIndex++;
            [$partHeadersRaw, $partBodyRaw] = $this->splitHeaderAndBody($trimmed);
            $partHeaders = $this->parseHeaders($partHeadersRaw);
            $ct = (string) ($partHeaders['content-type'] ?? self::MIME_TEXT_PLAIN);
            $nested = $this->tryParseNestedMultipart(
                $ct, $partBodyRaw, $partId, $buffers, $charsetOverride, $baseDepth, $budget
            );
            if (!$nested) {
                $this->routeLeafPart($partId, $partHeaders, $partBodyRaw, $buffers, $charsetOverride, $depth, $budget);
            }
        }
    }

    /**
     * @param array<string, string> $headers
     * @param MimeParseBuffers      $buffers @param-out MimeParseBuffers $buffers
     * @param MimeBudget            $budget  @param-out MimeBudget       $budget
     */
    private function routeLeafPart(
        string $partId, array $headers, string $bodyRaw, array &$buffers,
        ?string $charsetOverride, int $currentDepth, array &$budget,
    ): void {
        $contentType = (string) ($headers['content-type'] ?? self::MIME_TEXT_PLAIN);
        $encoding    = (string) ($headers['content-transfer-encoding'] ?? '7bit');
        $disposition = (string) ($headers['content-disposition'] ?? '');
        $filename    = $this->paramDecoder->extractFilename($disposition, $contentType);
        $contentId   = isset($headers['content-id']) ? trim($headers['content-id'], '<>') : null;
        if ($this->isAttachmentPart($disposition, $filename, $contentId, $contentType)) {
            $this->processAttachmentPart([
                'partId' => $partId, 'encoding' => $encoding, 'contentType' => $contentType,
                'disposition' => $disposition, 'filename' => $filename, 'contentId' => $contentId,
                'charsetOverride' => $charsetOverride,
            ], $bodyRaw, $buffers, $currentDepth, $budget);
        } else {
            $this->processTextPart(
                $bodyRaw, $encoding, $contentType, $buffers, $charsetOverride, $currentDepth, $budget
            );
        }
    }

    /**
     * @param MimeParseBuffers $buffers @param-out MimeParseBuffers $buffers
     * @param MimeBudget       $budget  @param-out MimeBudget       $budget
     */
    private function tryParseNestedMultipart(
        string $contentType, string $partBodyRaw, string $partId, array &$buffers,
        ?string $charsetOverride, int $baseDepth, array &$budget,
    ): bool {
        $isNestedMultipart = (bool) preg_match('/multipart\/[a-z\-]+/i', $contentType);
        $boundary = $this->paramDecoder->extractParameter($contentType, 'boundary');
        if ($isNestedMultipart && $boundary !== null && $boundary !== '') {
            $this->parseMultipart($partBodyRaw, $boundary, $buffers, $partId, $charsetOverride, $baseDepth, $budget);
            return true;
        }
        return false;
    }

    private function isAttachmentPart(
        string $disposition, ?string $filename, ?string $contentId, string $contentType,
    ): bool {
        $isExplicitAttachment = str_contains(strtolower($disposition), 'attachment');
        $mimeOnly = strtolower(trim(explode(';', $contentType)[0] ?? self::MIME_TEXT_PLAIN));
        $isNonTextBinary = !str_starts_with($mimeOnly, 'text/')
            && $mimeOnly !== self::MIME_RFC822
            && $mimeOnly !== 'message/delivery-status';

        $hasFilename = $filename !== null && $filename !== '';

        return $isExplicitAttachment || $hasFilename || ($contentId !== null) || $isNonTextBinary;
    }

    /**
     * @param array<string, string|null> $meta
     * @param MimeParseBuffers           $buffers @param-out MimeParseBuffers $buffers
     * @param MimeBudget                 $budget  @param-out MimeBudget       $budget
     */
    private function processAttachmentPart(
        array $meta, string $partBodyRaw, array &$buffers, int $currentDepth, array &$budget,
    ): void {
        if ($budget['parts'] >= $budget['maxParts']) {
            return;
        }
        $budget['parts']++;
        $partId = (string) ($meta['partId'] ?? '');
        $contentType = (string) ($meta['contentType'] ?? self::MIME_OCTET_STREAM);
        $disposition = (string) ($meta['disposition'] ?? '');
        $contentId = isset($meta['contentId']) ? (string) $meta['contentId'] : null;
        $content = $this->decoder->decodeTransferEncoding($partBodyRaw, (string) ($meta['encoding'] ?? '7bit'));
        $mimeOnly = strtolower(trim(explode(';', $contentType)[0] ?? self::MIME_OCTET_STREAM));
        $lowerDisp = strtolower($disposition);
        $isInlineDisp = str_contains($lowerDisp, 'inline') && !str_contains($lowerDisp, 'attachment');
        $isInline = ($contentId !== null) || $isInlineDisp;
        $defaultName = $mimeOnly === self::MIME_RFC822 ? 'message_' . $partId . '.eml' : 'attachment_' . $partId;
        $buffers['attachments'][] = new MailAttachmentDto(
            $partId, isset($meta['filename']) ? (string) $meta['filename'] : $defaultName,
            $mimeOnly, strlen($content), $contentId, $isInline, $disposition, $content
        );
        if ($contentId !== null && str_starts_with($mimeOnly, 'image/')) {
            $buffers['cidMap'][$contentId] = sprintf('data:%s;base64,%s', $mimeOnly, base64_encode($content));
        } elseif ($mimeOnly === self::MIME_RFC822 && $content !== '') {
            $override = isset($meta['charsetOverride']) ? (string) $meta['charsetOverride'] : null;
            $buffers['html'] .= $this->renderEmbeddedRfc822Part(
                $content, $override, $currentDepth + 1, $buffers, $budget
            );
        }
    }

    /**
     * @param MimeParseBuffers $buffers @param-out MimeParseBuffers $buffers
     * @param MimeBudget       $budget  @param-out MimeBudget       $budget
     */
    private function processTextPart(
        string $partBodyRaw, string $encoding, string $contentType, array &$buffers,
        ?string $charsetOverride, int $currentDepth, array &$budget,
    ): void {
        if ($budget['parts'] >= $budget['maxParts']) {
            return;
        }
        $budget['parts']++;
        $decoded = $this->decoder->decodeTransferEncoding($partBodyRaw, $encoding);
        $lowerCt = strtolower($contentType);
        if (str_contains($lowerCt, self::MIME_RFC822)) {
            if ($currentDepth + 1 > $budget['maxDepth'] || $budget['parts'] >= $budget['maxParts']) {
                $buffers['attachments'][] = new MailAttachmentDto(
                    'rfc822.' . $budget['parts'], 'embedded_message_' . $budget['parts'] . '.eml',
                    self::MIME_RFC822, strlen($decoded), null, false, 'attachment', $decoded
                );
            } else {
                $buffers['html'] .= $this->renderEmbeddedRfc822Part(
                    $decoded, $charsetOverride, $currentDepth + 1, $buffers, $budget
                );
            }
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

    /** @param MimeParseBuffers $buffers @param-out MimeParseBuffers $buffers */
    private function assignConvertedTextToBuffers(
        string $lowerCt, bool $isHtml, string $utf8, array &$buffers,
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
                        'uu.' . ($idx + 1), $uuAtt['filename'], self::MIME_OCTET_STREAM,
                        strlen($uuAtt['content']), null, false, 'attachment', $uuAtt['content']
                    );
                }
            }
            $buffers['text'] = $utf8;
        }
    }

    /**
     * @param MimeParseBuffers $buffers @param-out MimeParseBuffers $buffers
     * @param MimeBudget       $budget  @param-out MimeBudget       $budget
     */
    private function renderEmbeddedRfc822Part(
        string $rawRfc822, ?string $charsetOverride, int $nextDepth, array &$buffers, array &$budget,
    ): string {
        if ($nextDepth > $budget['maxDepth'] || $budget['parts'] >= $budget['maxParts']) {
            return '';
        }
        [$hdrRaw] = $this->splitHeaderAndBody($rawRfc822);
        $hdrs = $this->parseHeaders($hdrRaw);
        $subSummary = new MailMessageSummaryDto('0', null, '(Attached Message)', '', '');
        $nested = $this->parseMessageWithBudget($rawRfc822, $subSummary, $charsetOverride, $nextDepth, $budget);
        foreach ($nested->attachments as $nestedAtt) {
            $buffers['attachments'][] = $nestedAtt;
        }

        return $this->textFormatter->formatEmbeddedRfc822Html($hdrs, $nested->htmlBody);
    }

    private function extractExplicitCharset(string $contentType): ?string
    {
        $charset = $this->paramDecoder->extractParameter($contentType, 'charset');
        return $charset !== null && trim($charset) !== '' ? trim($charset) : null;
    }
}
