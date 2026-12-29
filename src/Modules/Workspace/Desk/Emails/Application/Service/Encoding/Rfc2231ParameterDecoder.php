<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Encoding;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Application\Service\Security\EmailSpoofAndBidiGuard;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MimeDecoderInterface;

/**
 * Decodes RFC 2231 / RFC 5987 MIME parameter continuations (`filename*=UTF-8''...`,
 * `filename*0*=utf-8''...; filename*1*=...`) as well as RFC 2047 quoted parameters,
 * neutralizing Unicode BiDi override tricks on extracted attachment filenames.
 */
final readonly class Rfc2231ParameterDecoder
{
    private const string PARAM_LEADER = '/(?:^|;\s*)';

    private MailCharsetConverter $charsetConverter;
    private EmailSpoofAndBidiGuard $bidiGuard;

    public function __construct(
        private MimeDecoderInterface $mimeDecoder,
        ?MailCharsetConverter $charsetConverter = null,
        ?EmailSpoofAndBidiGuard $bidiGuard = null,
    ) {
        $this->charsetConverter = $charsetConverter ?? new MailCharsetConverter();
        $this->bidiGuard = $bidiGuard ?? new EmailSpoofAndBidiGuard();
    }

    /**
     * Extracts and decodes the attachment filename from `Content-Disposition` or `Content-Type`.
     */
    public function extractFilename(string $dispositionHeader, string $contentTypeHeader): ?string
    {
        $filename = $this->extractParameter($dispositionHeader, 'filename')
            ?? $this->extractParameter($contentTypeHeader, 'name');

        if ($filename === null) {
            return null;
        }

        $sanitized = $this->bidiGuard->stripBidiAndControlChars($filename);
        $sanitized = str_replace(['/', '\\', "\0"], '_', $sanitized);
        $trimmed = trim($sanitized, " .");

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * Extracts a single parameter (supporting RFC 2231 `*` and `*0*`..`*N` continuations) from a MIME header.
     */
    public function extractParameter(string $headerValue, string $paramName): ?string
    {
        if (trim($headerValue) === '') {
            return null;
        }

        $extended = $this->extractRfc2231Single($headerValue, $paramName)
            ?? $this->extractRfc2231Continuations($headerValue, $paramName);
        if ($extended !== null) {
            return $extended;
        }

        $quotedPattern = self::PARAM_LEADER . preg_quote($paramName, '/') . '\s*=\s*(?:"([^"]+)"|([^;\r\n]+))/i';
        $raw = '';
        if (preg_match($quotedPattern, $headerValue, $m) === 1) {
            $raw = ($m[1] ?? '') !== '' ? $m[1] : trim($m[2] ?? '');
        }

        return $raw !== '' ? $this->mimeDecoder->decodeHeader($raw) : null;
    }

    private function extractRfc2231Single(string $headerValue, string $paramName): ?string
    {
        $pattern = self::PARAM_LEADER . preg_quote($paramName, '/') . '\*\s*=\s*(?:"([^"]+)"|([^;\r\n]+))/i';
        if (preg_match($pattern, $headerValue, $m) !== 1) {
            return null;
        }

        $raw = ($m[1] ?? '') !== '' ? $m[1] : trim($m[2] ?? '');
        return $this->decodeExtendedValue($raw, 'UTF-8');
    }

    private function extractRfc2231Continuations(string $headerValue, string $paramName): ?string
    {
        $pattern = self::PARAM_LEADER . preg_quote($paramName, '/') . '\*(\d+)(\*?)\s*=\s*(?:"([^"]*)"|([^;\r\n]*))/i';
        if (preg_match_all($pattern, $headerValue, $matches, PREG_SET_ORDER) < 1) {
            return null;
        }

        $segments = $this->collectSortedSegments($matches);
        [$charset, $rawBytes] = $this->assembleContinuationBytes($segments);
        if ($rawBytes === '') {
            return null;
        }

        $converted = $this->charsetConverter->toUtf8($rawBytes, $charset);
        return str_contains($converted, '=?') ? $this->mimeDecoder->decodeHeader($converted) : $converted;
    }

    /**
     * @param array<int, array<int, string>> $matches
     * @return array<int, array{encoded: bool, value: string}>
     */
    private function collectSortedSegments(array $matches): array
    {
        $segments = [];
        foreach ($matches as $match) {
            $idx = (int) $match[1];
            $val = ($match[3] ?? '') !== '' ? $match[3] : trim($match[4] ?? '');
            $segments[$idx] = ['encoded' => $match[2] === '*', 'value' => $val];
        }
        ksort($segments);

        return $segments;
    }

    /**
     * @param array<int, array{encoded: bool, value: string}> $segments
     * @return array{0: string, 1: string}
     */
    private function assembleContinuationBytes(array $segments): array
    {
        $charset = 'UTF-8';
        $rawBytes = '';
        $first = true;
        foreach ($segments as $seg) {
            $val = $seg['value'];
            if ($seg['encoded']) {
                if ($first && preg_match("/^([^']*)'[^']*'(.*)$/s", $val, $cm) === 1) {
                    $charset = trim($cm[1]) !== '' ? trim($cm[1]) : 'UTF-8';
                    $val = $cm[2];
                }
                $rawBytes .= rawurldecode($val);
            } else {
                $rawBytes .= $val;
            }
            $first = false;
        }

        return [$charset, $rawBytes];
    }

    private function decodeExtendedValue(string $raw, string $defaultCharset): ?string
    {
        if ($raw === '') {
            return null;
        }

        $charset = $defaultCharset;
        $encodedPart = $raw;
        if (preg_match("/^([^']*)'[^']*'(.*)$/s", $raw, $m) === 1) {
            $charset = trim($m[1]) !== '' ? trim($m[1]) : $defaultCharset;
            $encodedPart = $m[2];
        }

        $bytes = rawurldecode($encodedPart);
        return $this->charsetConverter->toUtf8($bytes, $charset);
    }
}
