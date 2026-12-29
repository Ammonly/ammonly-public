<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Application\Service\Encoding\MailCharsetConverter;
use App\Modules\Workspace\Desk\Emails\Application\Service\Encoding\Rfc2231ParameterDecoder;
use App\Modules\Workspace\Desk\Emails\Application\Service\Formatter\PlainTextAndMarkdownMailFormatter;
use App\Modules\Workspace\Desk\Emails\Application\Service\MimeDecoderService;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MimeDecoderInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailAttachmentDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageDetailDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageSummaryDto;

/**
 * RFC 3501 `BODYSTRUCTURE` Navigator & Selective Part Assembler.
 */
final readonly class ImapBodyStructureNavigator
{
    public const int SELECTIVE_FETCH_THRESHOLD_BYTES = 262144;
    private const int MAX_INLINE_IMAGE_PREFETCH_BYTES = 1048576;
    private const string MIME_TEXT_HTML = 'text/html';
    private const array INLINE_TEXT_MIMES = [
        self::MIME_TEXT_HTML, 'text/plain', 'text/markdown', 'message/delivery-status',
    ];

    private MailCharsetConverter $charsetConverter;
    private Rfc2231ParameterDecoder $paramDecoder;
    private PlainTextAndMarkdownMailFormatter $textFormatter;
    private MimeSecurityHeaderResolver $securityResolver;
    private MimeSummaryEnricher $summaryEnricher;
    private ImapSExpressionParser $sExprParser;

    public function __construct(
        private MimeDecoderInterface $decoder,
        ?MimeSecurityHeaderResolver $securityResolver = null,
        ?MimeSummaryEnricher $summaryEnricher = null,
        ?ImapSExpressionParser $sExprParser = null,
    ) {
        $this->charsetConverter = new MailCharsetConverter();
        $this->paramDecoder = new Rfc2231ParameterDecoder($this->decoder, $this->charsetConverter);
        $this->textFormatter = new PlainTextAndMarkdownMailFormatter();
        $this->securityResolver = $securityResolver ?? new MimeSecurityHeaderResolver();
        $this->summaryEnricher = $summaryEnricher ?? new MimeSummaryEnricher($this->decoder);
        $this->sExprParser = $sExprParser ?? new ImapSExpressionParser();
    }

    /** @return list<array<string, mixed>> */
    public function parseLeafPartsFromFetchBlock(string $fetchBlock): array
    {
        $expr = $this->sExprParser->extractNamedExpression($fetchBlock, 'BODYSTRUCTURE');
        $ast = $expr !== null ? $this->sExprParser->parseExpression($expr) : [];
        if ($ast === []) {
            return [];
        }
        $leaves = [];
        $this->collectLeafParts($ast, '', $leaves);
        return $leaves;
    }

    /** @param list<array<string, mixed>> $leaves */
    public function shouldUseSelectiveFetch(int $rfc822Size, array $leaves, string $fetchBlock = ''): bool
    {
        if (
            $leaves === []
            || $rfc822Size < self::SELECTIVE_FETCH_THRESHOLD_BYTES
            || stripos($fetchBlock, 'pkcs7') !== false
            || stripos($fetchBlock, '"signed"') !== false
        ) {
            return false;
        }
        return array_any($leaves, static fn(array $leaf): bool => !($leaf['shouldPrefetch'] ?? true));
    }

    /** @param list<array<string, mixed>> $leaves */
    public function buildSelectiveFetchCommand(string $uid, array $leaves): string
    {
        $items = ['BODY.PEEK[HEADER]'];
        foreach ($leaves as $leaf) {
            if (!empty($leaf['shouldPrefetch'])) {
                $items[] = sprintf('BODY.PEEK[%s]', (string) $leaf['partId']);
            }
        }
        return sprintf('UID FETCH %s (%s)', $uid, implode(' ', $items));
    }

    /**
     * Assembles a `MailMessageDetailDto` from selectively fetched header/body literals and attachment descriptors.
     *
     * @param array<string>              $fetchLines
     * @param list<array<string, mixed>> $leaves
     */
    public function assembleSelectiveDetail(
        array $fetchLines,
        array $leaves,
        MailMessageSummaryDto $summary,
        ?string $charsetOverride = null,
    ): MailMessageDetailDto {
        $partBodies = $this->extractFetchedLiteralsMap($fetchLines);
        $headers = $this->parseRawHeaders($partBodies['HEADER'] ?? '');

        $htmlBody = '';
        $textBody = '';
        $attachments = [];
        $cidMap = [];

        foreach ($leaves as $leaf) {
            $partId = (string) $leaf['partId'];
            $this->applyLeafToMessageBuffers(
                $leaf,
                $partBodies[$partId] ?? null,
                $htmlBody,
                $textBody,
                $attachments,
                $cidMap,
                $charsetOverride
            );
        }

        foreach ($cidMap as $cid => $dataUri) {
            $htmlBody = str_ireplace('cid:' . $cid, $dataUri, $htmlBody);
        }

        $hasDownloadable = array_any($attachments, static fn(MailAttachmentDto $a): bool => !$a->isInline);
        $enrichedSummary = $this->summaryEnricher->enrichSummary($headers, $summary, $hasDownloadable);
        $rawBcc = (string) ($headers['bcc'] ?? '');

        return new MailMessageDetailDto(
            summary: $enrichedSummary,
            htmlBody: $htmlBody !== '' ? $htmlBody : $this->textFormatter->formatPlainTextToHtml($textBody),
            textBody: $textBody,
            attachments: $attachments,
            headers: $headers,
            replyTo: isset($headers['reply-to']) ? [$this->decoder->decodeHeader((string) $headers['reply-to'])] : [],
            bcc: $rawBcc !== '' ? $this->summaryEnricher->parseAddressList($rawBcc) : [],
            spfStatus: $this->securityResolver->resolveSpfStatus($headers),
            dkimStatus: $this->securityResolver->resolveDkimStatus($headers),
            dmarcStatus: $this->securityResolver->resolveDmarcStatus($headers)
        );
    }

    /**
     * @param array<string, mixed>    $leaf
     * @param list<MailAttachmentDto> $attachments
     * @param array<string, string>   $cidMap
     */
    private function applyLeafToMessageBuffers(
        array $leaf,
        ?string $rawPart,
        string &$htmlBody,
        string &$textBody,
        array &$attachments,
        array &$cidMap,
        ?string $charsetOverride,
    ): void {
        $mimeType = (string) $leaf['mimeType'];
        $encoding = (string) $leaf['encoding'];
        $filename = isset($leaf['filename']) && is_string($leaf['filename']) ? $leaf['filename'] : null;
        $contentId = isset($leaf['contentId']) && is_string($leaf['contentId']) ? $leaf['contentId'] : null;
        $disposition = (string) $leaf['disposition'];
        $isInline = (bool) $leaf['isInline'];

        $isTextCandidate = in_array($mimeType, self::INLINE_TEXT_MIMES, true)
            && $filename === null
            && !str_contains($disposition, 'attachment');

        if ($isTextCandidate && $rawPart !== null) {
            $this->decodeAndAssignTextLeaf(
                $mimeType,
                $encoding,
                $leaf['charset'] ?? null,
                $rawPart,
                $htmlBody,
                $textBody,
                $charsetOverride
            );
            return;
        }

        $decodedContent = $rawPart !== null ? $this->decoder->decodeTransferEncoding($rawPart, $encoding) : null;
        $attachments[] = new MailAttachmentDto(
            partId: (string) $leaf['partId'],
            filename: $filename ?? 'attachment_' . $leaf['partId'],
            mimeType: $mimeType,
            size: $decodedContent !== null ? strlen($decodedContent) : (int) $leaf['size'],
            contentId: $contentId,
            isInline: $isInline,
            disposition: $disposition,
            content: $decodedContent
        );

        if ($contentId !== null && $decodedContent !== null && str_starts_with($mimeType, 'image/')) {
            $cidMap[$contentId] = sprintf('data:%s;base64,%s', $mimeType, base64_encode($decodedContent));
        }
    }

    private function decodeAndAssignTextLeaf(
        string $mimeType,
        string $encoding,
        mixed $declaredCharset,
        string $rawPart,
        string &$htmlBody,
        string &$textBody,
        ?string $charsetOverride,
    ): void {
        $decoded = $this->decoder->decodeTransferEncoding($rawPart, $encoding);
        if ($mimeType === 'message/delivery-status') {
            $htmlBody .= $this->textFormatter->formatDeliveryStatusHtml($decoded);
            return;
        }

        $utf8 = $this->convertLeafBytesToUtf8($decoded, $mimeType, $declaredCharset, $charsetOverride);
        if ($mimeType === self::MIME_TEXT_HTML && $htmlBody === '') {
            $htmlBody = $utf8;
        } elseif ($mimeType === 'text/markdown') {
            $textBody = $textBody === '' ? $utf8 : $textBody;
            $htmlBody = $htmlBody === '' ? $this->textFormatter->formatMarkdownToHtml($utf8) : $htmlBody;
        } elseif ($mimeType === 'text/plain' && $textBody === '') {
            $textBody = $utf8;
        }
    }

    private function convertLeafBytesToUtf8(
        string $decoded,
        string $mimeType,
        mixed $declaredCharset,
        ?string $charsetOverride
    ): string {
        if ($charsetOverride !== null && $charsetOverride !== '') {
            return $this->decoder instanceof MimeDecoderService
                ? $this->decoder->convertToUtf8WithOverride($decoded, $charsetOverride, true)
                : $this->charsetConverter->toUtf8($decoded, $charsetOverride, true);
        }
        $charset = is_string($declaredCharset) && $declaredCharset !== '' ? $declaredCharset : null;
        if ($charset === null && $mimeType === self::MIME_TEXT_HTML) {
            $charset = $this->charsetConverter->sniffHtmlMetaCharset($decoded);
        }

        return $this->decoder->convertToUtf8($decoded, $charset ?? 'UTF-8');
    }

    /**
     * @param array<int, mixed>          $node
     * @param list<array<string, mixed>> $leaves
     */
    private function collectLeafParts(array $node, string $prefix, array &$leaves): void
    {
        if ($node === []) {
            return;
        }
        if (is_array($node[0])) {
            $this->collectChildNodes($node, $prefix, $leaves);
            return;
        }

        $leaves[] = $this->buildSingleLeafDescriptor($node, $prefix);
    }

    /**
     * @param array<int, mixed>          $node
     * @param list<array<string, mixed>> $leaves
     */
    private function collectChildNodes(array $node, string $prefix, array &$leaves): void
    {
        $idx = 1;
        foreach ($node as $item) {
            if (!is_array($item)) {
                break;
            }
            $partId = $prefix === '' ? (string) $idx : $prefix . '.' . $idx;
            $this->collectLeafParts($item, $partId, $leaves);
            $idx++;
        }
    }

    /**
     * @param array<int, mixed> $node
     * @return array<string, mixed>
     */
    private function buildSingleLeafDescriptor(array $node, string $prefix): array
    {
        $type = strtolower((string) ($node[0] ?? 'application'));
        $subtype = strtolower((string) ($node[1] ?? 'octet-stream'));
        $mimeType = $type . '/' . $subtype;
        $params = $this->pairListToMap(is_array($node[2] ?? null) ? $node[2] : []);
        $contentId = is_string($node[3] ?? null) && $node[3] !== '' ? trim($node[3], '<>') : null;
        $encoding = is_string($node[5] ?? null) && $node[5] !== '' ? strtolower($node[5]) : '7bit';
        $size = isset($node[6]) && is_numeric($node[6]) ? (int) $node[6] : 0;

        [$disposition, $dispParams] = $this->extractDispositionFromLeafNode($node, $type);
        $filename = $this->resolveLeafFilename($params, $dispParams);
        $isExplicitAtt = $disposition === 'attachment';
        $isInline = ($contentId !== null) || ($disposition === 'inline' && !$isExplicitAtt);
        $isBodyText = in_array($mimeType, self::INLINE_TEXT_MIMES, true) && $filename === null && !$isExplicitAtt;
        $isSmallInline = $isInline
            && str_starts_with($mimeType, 'image/')
            && $size <= self::MAX_INLINE_IMAGE_PREFETCH_BYTES;

        return [
            'partId'         => $prefix !== '' ? $prefix : '1',
            'mimeType'       => $mimeType,
            'charset'        => $params['charset'] ?? null,
            'encoding'       => $encoding,
            'size'           => $size,
            'contentId'      => $contentId,
            'disposition'    => $disposition,
            'filename'       => $filename,
            'isInline'       => $isInline,
            'shouldPrefetch' => $isBodyText || $isSmallInline,
        ];
    }

    /** @return array{0: string, 1: array<string, string>} @param array<int, mixed> $node */
    private function extractDispositionFromLeafNode(array $node, string $type): array
    {
        $dispIdx = ($type === 'text' || $type === 'message') ? 9 : 8;
        $dispNode = $node[$dispIdx] ?? null;
        if (!is_array($dispNode) || !isset($dispNode[0]) || !is_string($dispNode[0])) {
            return ['', []];
        }
        $dispParams = is_array($dispNode[1] ?? null) ? $this->pairListToMap($dispNode[1]) : [];
        return [strtolower($dispNode[0]), $dispParams];
    }

    /** @param array<string, string> $ctParams @param array<string, string> $dispParams */
    private function resolveLeafFilename(array $ctParams, array $dispParams): ?string
    {
        return $this->paramDecoder->extractFilename(
            $this->mapToHeaderParamString($dispParams),
            $this->mapToHeaderParamString($ctParams)
        );
    }

    /** @param array<string, string> $params */
    private function mapToHeaderParamString(array $params): string
    {
        $parts = ['x'];
        foreach ($params as $k => $v) {
            $parts[] = sprintf('%s="%s"', $k, addcslashes($v, '"\\'));
        }
        return implode('; ', $parts);
    }

    /** @param array<int, mixed> $pairList @return array<string, string> */
    private function pairListToMap(array $pairList): array
    {
        $map = [];
        $count = count($pairList);
        for ($i = 0; $i + 1 < $count; $i += 2) {
            if (is_string($pairList[$i]) && is_scalar($pairList[$i + 1])) {
                $map[strtolower($pairList[$i])] = (string) $pairList[$i + 1];
            }
        }
        return $map;
    }

    /** @param array<string> $fetchLines @return array<string, string> */
    private function extractFetchedLiteralsMap(array $fetchLines): array
    {
        $map = [];
        $count = count($fetchLines);
        $idx = 0;
        while ($idx + 1 < $count) {
            if (preg_match('/BODY\[([A-Z0-9.]+)\]\s*\{\d+\}\s*$/i', $fetchLines[$idx], $m) === 1) {
                $map[strtoupper($m[1])] = $fetchLines[$idx + 1];
                $idx += 2;
                continue;
            }
            $idx++;
        }
        return $map;
    }

    /** @return array<string, string> */
    private function parseRawHeaders(string $headerBlock): array
    {
        $headers = [];
        $firstWins = ['authentication-results', 'received-spf', 'arc-authentication-results'];
        $unfolded = (string) preg_replace("/\r?\n[ \t]+/", ' ', $headerBlock);
        foreach (explode("\n", str_replace("\r", '', $unfolded)) as $line) {
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $key = strtolower(trim(substr($line, 0, $colon)));
            if (in_array($key, $firstWins, true) && isset($headers[$key])) {
                continue;
            }
            $headers[$key] = trim(substr($line, $colon + 1));
        }
        return $headers;
    }
}
