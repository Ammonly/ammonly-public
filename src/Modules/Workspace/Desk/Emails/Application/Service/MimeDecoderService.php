<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Application\Service\Encoding\MailCharsetConverter;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\EmailSpoofAndBidiGuard;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MimeDecoderInterface;

/**
 * Universal MIME and Character Set Decoder Service.
 *
 * Implements RFC 2047 encoded-word decoding (coalescing adjacent same-charset words
 * before multi-byte transcoding so split UTF-8/CJK codepoints never corrupt), 85+ WHATWG
 * charset conversions, Unicode BiDi override stripping, lenient Base64, and `uuencode`.
 */
final readonly class MimeDecoderService implements MimeDecoderInterface
{
    private MailCharsetConverter $charsetConverter;
    private EmailSpoofAndBidiGuard $bidiGuard;

    public function __construct(
        ?MailCharsetConverter $charsetConverter = null,
        ?EmailSpoofAndBidiGuard $bidiGuard = null,
    ) {
        $this->charsetConverter = $charsetConverter ?? new MailCharsetConverter();
        $this->bidiGuard = $bidiGuard ?? new EmailSpoofAndBidiGuard();
    }

    /** {@inheritdoc} */
    public function decodeHeader(string $rawHeader): string
    {
        if ($rawHeader === '') {
            return '';
        }

        if (!str_contains($rawHeader, '=?')) {
            return $this->bidiGuard->stripBidiAndControlChars(
                $this->charsetConverter->toUtf8($rawHeader, 'UTF-8')
            );
        }

        $decoded = $this->decodeRfc2047Coalesced($rawHeader);
        return $this->bidiGuard->stripBidiAndControlChars($decoded);
    }

    /** {@inheritdoc} */
    public function convertToUtf8(string $content, string $charset): string
    {
        return $this->charsetConverter->toUtf8($content, $charset);
    }

    /**
     * Converts content to UTF-8 honoring an explicit manual user charset override when provided.
     */
    public function convertToUtf8WithOverride(string $content, string $charset, bool $forceOverride): string
    {
        return $this->charsetConverter->toUtf8($content, $charset, $forceOverride);
    }

    /** {@inheritdoc} */
    public function decodeTransferEncoding(string $content, string $transferEncoding): string
    {
        return match (strtolower(trim($transferEncoding))) {
            'base64'                         => $this->decodeLenientBase64($content),
            'quoted-printable'               => quoted_printable_decode($content),
            'uuencode', 'x-uuencode', 'x-uue' => $this->decodeUuencode($content),
            default                          => $content,
        };
    }

    /**
     * Decodes RFC 2047 encoded-words while coalescing adjacent tokens of the same charset
     * separated only by linear whitespace (RFC 2047 §6.2) BEFORE multi-byte conversion.
     */
    private function decodeRfc2047Coalesced(string $input): string
    {
        $tokenRegex = '/=\?([^?\s]+)\?([bBqQ])\?([^?]*)\?=/';
        if (preg_match_all($tokenRegex, $input, $matches, PREG_OFFSET_CAPTURE) < 1) {
            return $this->charsetConverter->toUtf8($input, 'UTF-8');
        }

        $output = '';
        $cursor = 0;
        $bufCharset = null;
        $bufBytes = '';
        $count = count($matches[0]);

        for ($i = 0; $i < $count; $i++) {
            $fullMatch = $matches[0][$i][0];
            $offset = (int) $matches[0][$i][1];
            $between = substr($input, $cursor, $offset - $cursor);
            $this->flushCoalescedGap($between, $bufCharset, $bufBytes, $output);

            $charset = strtoupper(explode('*', trim($matches[1][$i][0]), 2)[0]);
            $chunkBytes = $this->decodeEncodedWordBytes($matches[2][$i][0], $matches[3][$i][0]);
            if ($bufCharset !== null && $bufCharset !== $charset) {
                $output .= $this->charsetConverter->toUtf8($bufBytes, $bufCharset);
                $bufBytes = '';
            }
            $bufCharset = $charset;
            $bufBytes .= $chunkBytes;
            $cursor = $offset + strlen($fullMatch);
        }

        if ($bufCharset !== null) {
            $output .= $this->charsetConverter->toUtf8($bufBytes, $bufCharset);
        }

        $tail = substr($input, $cursor);
        if ($tail !== '') {
            $output .= $this->charsetConverter->toUtf8($tail, 'UTF-8');
        }

        return $output;
    }

    private function flushCoalescedGap(
        string $between,
        ?string &$bufCharset,
        string &$bufBytes,
        string &$output
    ): void {
        if ($between === '') {
            return;
        }
        if ($bufCharset === null) {
            $output .= $this->charsetConverter->toUtf8($between, 'UTF-8');
            return;
        }
        if (preg_match('/^[ \t\r\n]+$/', $between) !== 1) {
            $output .= $this->charsetConverter->toUtf8($bufBytes, $bufCharset);
            $output .= $this->charsetConverter->toUtf8($between, 'UTF-8');
            $bufCharset = null;
            $bufBytes = '';
        }
    }

    private function decodeEncodedWordBytes(string $rawMode, string $payload): string
    {
        return strtoupper($rawMode) === 'B'
            ? $this->decodeLenientBase64($payload)
            : quoted_printable_decode(str_replace('_', ' ', $payload));
    }

    /**
     * Tolerates stray non-Base64 characters or broken padding appended by intermediate MTAs
     * so an entire message body or attachment is never wiped to `''` by strict mode.
     */
    private function decodeLenientBase64(string $raw): string
    {
        $cleaned = (string) preg_replace('/[^A-Za-z0-9+\/=]+/', '', $raw);
        if ($cleaned === '') {
            return '';
        }

        $decoded = base64_decode($cleaned, false);
        return is_string($decoded) ? $decoded : '';
    }

    private function decodeUuencode(string $raw): string
    {
        if ($raw === '' || !function_exists('convert_uudecode')) {
            return $raw;
        }

        if (preg_match('/(?:^|\r?\n)begin\s+[0-7]{3,4}\s+[^\r\n]+\r?\n([\s\S]*?)\r?\nend\b/i', $raw, $m) === 1) {
            $body = $m[1];
        } else {
            $body = (string) preg_replace('/^begin\s+[0-7]{3,4}\s+[^\r\n]*\r?\n/i', '', trim($raw));
            $body = (string) preg_replace('/\r?\nend\s*$/i', '', $body);
        }
        $decoded = @convert_uudecode($body);

        return is_string($decoded) ? $decoded : '';
    }

    /**
     * Extracts inline `begin <mode> <filename> ... end` uuencoded blocks embedded inside `text/plain`.
     *
     * @return array{cleanText: string, attachments: list<array{filename: string, content: string}>}
     */
    public function extractInlineUuencodedBlocks(string $plainText): array
    {
        if (!str_contains($plainText, 'begin ') || !function_exists('convert_uudecode')) {
            return ['cleanText' => $plainText, 'attachments' => []];
        }
        $attachments = [];
        $regex = '/(?:^|\r?\n)begin\s+[0-7]{3,4}\s+([^\r\n]+)\r?\n([\s\S]*?)\r?\nend(?=\r?\n|$)/i';
        $cleanText = (string) preg_replace_callback(
            $regex,
            static function (array $m) use (&$attachments): string {
                $decoded = @convert_uudecode($m[2]);
                if (!is_string($decoded) || $decoded === '') {
                    return $m[0];
                }
                $safeName = basename(str_replace('\\', '/', trim($m[1])));
                $attachments[] = [
                    'filename' => $safeName !== '' ? $safeName : 'uuencoded.bin',
                    'content'  => $decoded,
                ];
                return '';
            },
            $plainText
        );

        return ['cleanText' => trim($cleanText), 'attachments' => $attachments];
    }
}
