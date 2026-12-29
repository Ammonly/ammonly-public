<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Encoding;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use UConverter;
use ValueError;

/**
 * Enterprise Mail Character Set & Modified UTF-7 (`UTF7-IMAP`) Converter.
 *
 * Implements 85+ WHATWG & legacy email charset aliases (inspired by Roundcube `rcube_charset`),
 * UTF-8 mislabeling protection, HTML `<meta charset>` sniffing, cascading `UConverter` /
 * `mbstring` / `iconv` transcoding, and RFC 3501 §5.1.3 `UTF7-IMAP` mailbox path encoding.
 */
final readonly class MailCharsetConverter
{
    /** @var array<string, string> Normalized uppercase alias => canonical converter target. */
    private const array CHARSET_ALIASES = [
        'ASCII'             => 'Windows-1252',
        'US-ASCII'          => 'Windows-1252',
        'USASCII'           => 'Windows-1252',
        'ANSI_X3.4-1968'    => 'Windows-1252',
        'ANSIX341968'       => 'Windows-1252',
        'ANSI_X3.110-1983'  => 'Windows-1252',
        'ISO-8859-1'        => 'Windows-1252',
        'ISO8859-1'         => 'Windows-1252',
        'ISO88591'          => 'Windows-1252',
        'ISO_8859-1'        => 'Windows-1252',
        'ISO_8859-1:1987'   => 'Windows-1252',
        'LATIN1'            => 'Windows-1252',
        'L1'                => 'Windows-1252',
        'CP819'             => 'Windows-1252',
        'IBM819'            => 'Windows-1252',
        'CP1252'            => 'Windows-1252',
        'WINDOWS1252'       => 'Windows-1252',
        'WIN-1252'          => 'Windows-1252',
        'WIN1252'           => 'Windows-1252',
        'X-ANSI'            => 'Windows-1252',
        'UNKNOWN-8BIT'      => 'Windows-1252',
        'UNKNOWN8BIT'       => 'Windows-1252',
        'X-UNKNOWN'         => 'Windows-1252',
        'UNKNOWN'           => 'Windows-1252',
        'USER-DEFINED'      => 'Windows-1252',
        'CP1250'            => 'Windows-1250',
        'WINDOWS1250'       => 'Windows-1250',
        'WIN-1250'          => 'Windows-1250',
        'WIN1250'           => 'Windows-1250',
        'X-CP1250'          => 'Windows-1250',
        'CP1251'            => 'Windows-1251',
        'WINDOWS1251'       => 'Windows-1251',
        'WIN-1251'          => 'Windows-1251',
        'WIN1251'           => 'Windows-1251',
        'X-CP1251'          => 'Windows-1251',
        'CP1253'            => 'Windows-1253',
        'WINDOWS1253'       => 'Windows-1253',
        'CP1254'            => 'Windows-1254',
        'WINDOWS1254'       => 'Windows-1254',
        'ISO-8859-9'        => 'Windows-1254',
        'LATIN5'            => 'Windows-1254',
        'CP1255'            => 'Windows-1255',
        'WINDOWS1255'       => 'Windows-1255',
        'CP1256'            => 'Windows-1256',
        'WINDOWS1256'       => 'Windows-1256',
        'CP1257'            => 'Windows-1257',
        'WINDOWS1257'       => 'Windows-1257',
        'CP1258'            => 'Windows-1258',
        'WINDOWS1258'       => 'Windows-1258',
        'ISO8859-2'         => 'ISO-8859-2',
        'ISO88592'          => 'ISO-8859-2',
        'ISO_8859-2'        => 'ISO-8859-2',
        'LATIN2'            => 'ISO-8859-2',
        'L2'                => 'ISO-8859-2',
        'ISO8859-3'         => 'ISO-8859-3',
        'ISO8859-4'         => 'ISO-8859-4',
        'ISO8859-5'         => 'ISO-8859-5',
        'CYRILLIC'          => 'ISO-8859-5',
        'ISO8859-6'         => 'ISO-8859-6',
        'ARABIC'            => 'ISO-8859-6',
        'ISO8859-7'         => 'ISO-8859-7',
        'GREEK'             => 'ISO-8859-7',
        'ISO8859-8'         => 'ISO-8859-8',
        'ISO-8859-8-I'      => 'ISO-8859-8',
        'HEBREW'            => 'ISO-8859-8',
        'ISO8859-13'        => 'ISO-8859-13',
        'ISO8859-15'        => 'ISO-8859-15',
        'ISO885915'         => 'ISO-8859-15',
        'LATIN9'            => 'ISO-8859-15',
        'ISO8859-16'        => 'ISO-8859-16',
        'KOI8R'             => 'KOI8-R',
        'CSKOI8R'           => 'KOI8-R',
        'KOI8U'             => 'KOI8-U',
        'GB2312'            => 'GB18030',
        'GB_2312'           => 'GB18030',
        'GB_2312-80'        => 'GB18030',
        'GBK'               => 'GB18030',
        'CP936'             => 'GB18030',
        'MS936'             => 'GB18030',
        'WINDOWS-936'       => 'GB18030',
        'CHINESE'           => 'GB18030',
        'CN-GB'             => 'GB18030',
        'CSGB2312'          => 'GB18030',
        'BIG-5'             => 'BIG5',
        'CN-BIG5'           => 'BIG5',
        'CP950'             => 'BIG5',
        'SHIFT_JIS'         => 'CP932',
        'SHIFT-JIS'         => 'CP932',
        'SJIS'              => 'CP932',
        'X-SJIS'            => 'CP932',
        'MS_KANJI'          => 'CP932',
        'WINDOWS-31J'       => 'CP932',
        'ISO-2022-JP'       => 'ISO-2022-JP-MS',
        'CSISO2022JP'       => 'ISO-2022-JP-MS',
        'EUCJP'             => 'eucJP-win',
        'EUC-JP'            => 'eucJP-win',
        'KS_C_5601-1987'    => 'EUC-KR',
        'KSC5601'           => 'EUC-KR',
        'KSC_5601'          => 'EUC-KR',
        'KS-C-5601'         => 'EUC-KR',
        'CP949'             => 'UHC',
        'WINDOWS-949'       => 'UHC',
        'TIS-620'           => 'Windows-874',
        'ISO-8859-11'       => 'Windows-874',
        'WINDOWS-874'       => 'Windows-874',
        'MAC'               => 'macintosh',
        'MACROMAN'          => 'macintosh',
        'MACINTOSH'         => 'macintosh',
        'UTF8'              => 'UTF-8',
        'UNICODE-1-1-UTF-8' => 'UTF-8',
        'UNICODE-1-1-UTF-7' => 'UTF-7',
        'UTF7'              => 'UTF-7',
    ];

    /** @var list<string> User-selectable manual charset overrides in Webmail message preview. */
    public const array SUPPORTED_OVERRIDE_CHARSETS = [
        'UTF-8', 'Windows-1250', 'ISO-8859-2', 'Windows-1252', 'ISO-8859-15', 'Windows-1251',
        'KOI8-R', 'GB18030', 'BIG5', 'ISO-2022-JP', 'Shift_JIS', 'EUC-KR',
    ];

    /** Resolves legacy MIME/IANA charset labels to their canonical encoding name. */
    public function resolveCanonicalCharset(string $rawCharset): string
    {
        $clean = strtoupper(trim($rawCharset, " \t\n\r\0\x0B\"';"));
        return self::CHARSET_ALIASES[$clean] ?? $clean;
    }

    /** Validates a user-supplied charset override parameter against the safe allowlist. */
    public function normalizeOverrideCharset(?string $rawCharset): ?string
    {
        $trimmed = trim((string) $rawCharset);
        if ($trimmed === '' || strcasecmp($trimmed, 'auto') === 0) {
            return null;
        }

        $direct = array_find(
            self::SUPPORTED_OVERRIDE_CHARSETS,
            static fn(string $allowed): bool => strcasecmp($trimmed, $allowed) === 0
        );
        if ($direct !== null) {
            return $direct;
        }

        $canonical = match ($this->resolveCanonicalCharset($trimmed)) {
            'ISO-2022-JP-MS' => 'ISO-2022-JP',
            'CP932'          => 'Shift_JIS',
            default          => $this->resolveCanonicalCharset($trimmed),
        };

        return array_find(
            self::SUPPORTED_OVERRIDE_CHARSETS,
            static fn(string $allowed): bool => strcasecmp($canonical, $allowed) === 0
        );
    }

    /** Encodes a folder path for IMAP wire transmission unless RFC 6855 `UTF8=ACCEPT` is active. */
    public function encodeImapPathForWire(string $folderPath, bool $utf8AcceptEnabled = false): string
    {
        if ($folderPath === '' || $utf8AcceptEnabled) {
            return $folderPath;
        }
        if (preg_match('/[^\x20-\x7E]/', $folderPath) === 1) {
            return $this->encodeUtf7Imap($folderPath);
        }

        $isPlainOrEncoded = !str_contains($folderPath, '&')
            || preg_match('/&(?:[A-Za-z0-9+,]{3,})?-/', $folderPath) === 1;

        return $isPlainOrEncoded ? $folderPath : str_replace('&', '&-', $folderPath);
    }

    /** Converts arbitrary byte stream to clean UTF-8 while protecting mislabeled UTF-8 payloads. */
    public function toUtf8(string $content, string $declaredCharset, bool $forceOverride = false): string
    {
        if ($content === '') {
            return '';
        }

        $cleanCharset = strtoupper(trim($declaredCharset, " \t\n\r\0\x0B\"';"));
        if ($cleanCharset === 'UTF7-IMAP' || $cleanCharset === 'UTF-7-IMAP') {
            return $this->decodeUtf7Imap($content);
        }

        $mapped = self::CHARSET_ALIASES[$cleanCharset] ?? $cleanCharset;
        $preserveUtf8 = $mapped === ''
            || $mapped === 'UTF-8'
            || $this->isMislabeledUtf8($content, $cleanCharset, $forceOverride);

        return $this->scrubUtf8($preserveUtf8 ? $content : $this->transcodeCascade($content, $mapped));
    }

    private function isMislabeledUtf8(string $content, string $cleanCharset, bool $forceOverride): bool
    {
        return !$forceOverride
            && in_array($cleanCharset, ['ISO-8859-1', 'ISO8859-1', 'US-ASCII', 'ASCII', 'LATIN1'], true)
            && preg_match('/[\xC2-\xF4][\x80-\xBF]/', $content) === 1
            && mb_check_encoding($content, 'UTF-8');
    }

    /**
     * Sniffs `<meta charset="...">` or `<meta http-equiv="Content-Type" content="...charset=...">`
     * from raw HTML bytes when the outer MIME `Content-Type` omits `charset`.
     */
    public function sniffHtmlMetaCharset(string $rawHtml): ?string
    {
        $headSlice = substr($rawHtml, 0, 4096);
        if ($headSlice === '') {
            return null;
        }

        $detected = null;
        if (preg_match('/<meta\b[^>]*?\bcharset\s*=\s*["\']?\s*([a-z0-9._\-]+)/i', $headSlice, $m) === 1) {
            $detected = trim($m[1]);
        } elseif (
            preg_match('/<meta\b[^>]*?\bhttp-equiv\s*=\s*["\']?content-type["\']?[^>]*>/i', $headSlice, $tagMatch) === 1
            && preg_match('/\bcharset\s*=\s*([a-z0-9._\-]+)/i', $tagMatch[0], $m2) === 1
        ) {
            $detected = trim($m2[1]);
        }

        return $detected;
    }

    /**
     * Decodes RFC 3501 §5.1.3 Modified UTF-7 (`UTF7-IMAP`) mailbox names to UTF-8.
     */
    public function decodeUtf7Imap(string $imapString): string
    {
        if ($imapString === '' || !str_contains($imapString, '&')) {
            return $this->scrubUtf8($imapString);
        }

        $decoded = preg_replace_callback(
            '/&([A-Za-z0-9+,]*)-/',
            static function (array $m): string {
                if ($m[1] === '') {
                    return '&';
                }
                $b64 = str_replace(',', '/', $m[1]);
                $pad = strlen($b64) % 4;
                if ($pad > 0) {
                    $b64 .= str_repeat('=', 4 - $pad);
                }
                $utf16be = base64_decode($b64, true);
                if (!is_string($utf16be) || $utf16be === '') {
                    return $m[0];
                }
                $utf8 = mb_convert_encoding($utf16be, 'UTF-8', 'UTF-16BE');
                return is_string($utf8) ? $utf8 : $m[0];
            },
            $imapString
        );

        return $this->scrubUtf8((string) $decoded);
    }

    /**
     * Encodes a UTF-8 mailbox name into RFC 3501 §5.1.3 Modified UTF-7 (`UTF7-IMAP`).
     */
    public function encodeUtf7Imap(string $utf8String): string
    {
        if ($utf8String === '') {
            return '';
        }

        $out = '';
        $nonAsciiBuffer = '';
        $len = strlen($utf8String);
        $i = 0;

        while ($i < $len) {
            $byte = ord($utf8String[$i]);
            if ($byte >= 0x20 && $byte <= 0x7E) {
                if ($nonAsciiBuffer !== '') {
                    $out .= $this->flushUtf7ImapChunk($nonAsciiBuffer);
                    $nonAsciiBuffer = '';
                }
                $out .= $byte === 0x26 ? '&-' : $utf8String[$i];
                $i++;
                continue;
            }

            $charLen = match (true) {
                $byte >= 0xF0 => 4,
                $byte >= 0xE0 => 3,
                $byte >= 0xC0 => 2,
                default       => 1,
            };
            $nonAsciiBuffer .= substr($utf8String, $i, $charLen);
            $i += $charLen;
        }

        if ($nonAsciiBuffer !== '') {
            $out .= $this->flushUtf7ImapChunk($nonAsciiBuffer);
        }

        return $out;
    }

    private function flushUtf7ImapChunk(string $utf8Chunk): string
    {
        $utf16be = mb_convert_encoding($utf8Chunk, 'UTF-16BE', 'UTF-8');
        $b64 = rtrim(base64_encode((string) $utf16be), '=');

        return '&' . str_replace('/', ',', $b64) . '-';
    }

    private function transcodeCascade(string $content, string $sourceCharset): string
    {
        $mbName = match ($sourceCharset) {
            'Windows-1250' => 'CP1250',
            'Windows-1251' => 'CP1251',
            'Windows-1252' => 'CP1252',
            'Windows-1254' => 'CP1254',
            default        => $sourceCharset,
        };

        return $this->tryIntlConvert($content, $sourceCharset)
            ?? $this->tryMbstringConvert($content, $mbName)
            ?? $this->tryIconvConvert($content, $sourceCharset)
            ?? $content;
    }

    private function tryMbstringConvert(string $content, string $mbName): ?string
    {
        if (!function_exists('mb_convert_encoding')) {
            return null;
        }
        try {
            $res = @mb_convert_encoding($content, 'UTF-8', $mbName);
            return (is_string($res) && $res !== '' && mb_check_encoding($res, 'UTF-8')) ? $res : null;
        } catch (ValueError $e) {
            // Unsupported mbstring charset alias falls back to iconv / Latin-1 decoder
            unset($e);
            return null;
        }
    }

    private function tryIntlConvert(string $content, string $sourceCharset): ?string
    {
        if (!class_exists(UConverter::class)) {
            return null;
        }
        $uRes = @UConverter::transcode($content, 'UTF-8', $sourceCharset, ['to_subst' => "\u{FFFD}"]);
        return (is_string($uRes) && $uRes !== '' && mb_check_encoding($uRes, 'UTF-8')) ? $uRes : null;
    }

    private function tryIconvConvert(string $content, string $sourceCharset): ?string
    {
        if (!function_exists('iconv')) {
            return null;
        }
        $iconvCharset = $sourceCharset === 'ISO-2022-JP-MS' ? 'ISO-2022-JP' : $sourceCharset;
        $iRes = @iconv($iconvCharset, 'UTF-8//IGNORE', $content);
        return (is_string($iRes) && $iRes !== '') ? $iRes : null;
    }

    private function scrubUtf8(string $value): string
    {
        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }
        if (function_exists('mb_scrub')) {
            return mb_scrub($value, 'UTF-8');
        }

        return (string) @iconv('UTF-8', 'UTF-8//IGNORE', $value);
    }
}
