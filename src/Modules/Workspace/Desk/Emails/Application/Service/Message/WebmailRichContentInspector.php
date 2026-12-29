<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Message;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Model\MailAttachmentDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageDetailDto;

/**
 * Inspects parsed email payloads for MDN read-receipt requests, PGP/S/MIME cryptography,
 * iCalendar (.ics) event invitations, vCard (.vcf) contact cards, and previewable MIME types.
 */
final readonly class WebmailRichContentInspector
{
    private const array PREVIEWABLE_MIMES = [
        'image/png', 'image/jpeg', 'image/jpg', 'image/gif', 'image/webp',
        'application/pdf', 'message/rfc822', 'application/json',
        'text/plain', 'text/csv', 'text/markdown', 'text/calendar', 'text/vcard', 'text/x-vcard',
    ];

    /**
     * @return array{
     *     mdn_address: ?string,
     *     mdn_sent: bool,
     *     crypto: array{type: string, label: string, badge: string, icon: string}|null,
     *     calendar_invites: list<array<string, string>>,
     *     vcard_contacts: list<array<string, string>>,
     *     previewable_parts: array<string, string>,
     *     iframe_css_b64: string,
     *     iframe_style_tag: string
     * }
     */
    public function inspect(MailMessageDetailDto $detail): array
    {
        $mdnSent = in_array('$MDNSent', $detail->summary->keywords, true)
            || in_array('MDNSent', $detail->summary->keywords, true);
        $rawCss = self::loadRawIframeCss();

        return [
            'mdn_address'       => $mdnSent ? null : $this->extractMdnAddress($detail->headers),
            'mdn_sent'          => $mdnSent,
            'crypto'            => $this->detectCryptoStatus($detail),
            'calendar_invites'  => $this->extractCalendarInvites($detail->attachments),
            'vcard_contacts'    => $this->extractVcardContacts($detail->attachments),
            'previewable_parts' => $this->classifyPreviewableParts($detail->attachments),
            'iframe_css_b64'    => base64_encode($rawCss),
            'iframe_style_tag'  => self::buildSafeIframeStyleTag($rawCss),
        ];
    }

    public static function resolveIframeCssBase64(): string
    {
        return base64_encode(self::loadRawIframeCss());
    }

    public static function resolveIframeStyleTag(): string
    {
        return self::buildSafeIframeStyleTag(self::loadRawIframeCss());
    }

    private static function loadRawIframeCss(): string
    {
        $cssPath = dirname(__DIR__, 8) . '/public/assets/css/webmail-iframe.css';
        $rawCss = is_file($cssPath) ? (string) file_get_contents($cssPath) : '';
        if ($rawCss === '') {
            $rawCss = 'body{background:#fff;color:#202124;margin:0;padding:8px 12px 16px}'
                . 'body>:first-child{margin-top:0}'
                . '[data-theme="dark"] body{background:#1a2234;color:#e2e8f0}'
                . '[data-collapse-quotes="1"] blockquote{max-height:28px;overflow:hidden}';
        }

        return $rawCss;
    }

    private static function buildSafeIframeStyleTag(string $rawCss): string
    {
        $safeCss = (string) preg_replace('/<\s*\/?\s*style\b/i', '', $rawCss);

        return '<style id="ammonly-reader-styles">' . $safeCss . '</style>';
    }

    /** @return array<string, string>|null */
    public function parseSingleVcard(string $rawVcard, string $partId = ''): ?array
    {
        $softJoined = (string) preg_replace('/=\r?\n/', '', $rawVcard);
        $unfolded = (string) preg_replace("/\r?\n[ \t]/", '', $softJoined);
        if (!str_contains(strtoupper($unfolded), 'BEGIN:VCARD')) {
            return null;
        }

        $fn = $this->extractVcardProp($unfolded, 'FN');
        $nParts = explode(';', $this->extractVcardProp($unfolded, 'N'));
        $lastName = trim($nParts[0] ?? '');
        $firstName = trim($nParts[1] ?? '');

        if ($fn === '' && ($firstName !== '' || $lastName !== '')) {
            $fn = trim($firstName . ' ' . $lastName);
        } elseif ($firstName === '' && $lastName === '' && $fn !== '') {
            $spaceParts = preg_split('/\s+/', $fn, 2) ?: [];
            $firstName = $spaceParts[0] ?? $fn;
            $lastName = $spaceParts[1] ?? '';
        }

        $email = $this->extractVcardProp($unfolded, 'EMAIL');
        if ($fn === '' && $email === '') {
            return null;
        }

        $resolvedFirst = $firstName;
        if ($resolvedFirst === '') {
            $resolvedFirst = $fn !== '' ? $fn : 'Contact';
        }
        return [
            'full_name'  => $fn !== '' ? $fn : $email,
            'first_name' => $resolvedFirst,
            'last_name'  => $lastName,
            'email'      => $email,
            'phone'      => $this->extractVcardProp($unfolded, 'TEL'),
            'org'        => trim(str_replace(';', ' ', $this->extractVcardProp($unfolded, 'ORG'))),
            'title'      => $this->extractVcardProp($unfolded, 'TITLE'),
            'part_id'    => $partId,
        ];
    }

    /** Classifies preview capability ('image', 'pdf', 'eml', 'text', or null). */
    public function resolvePreviewKind(string $mimeType, string $filename): ?string
    {
        $mime = strtolower(trim(explode(';', $mimeType)[0] ?? ''));
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $kind = null;

        if (str_starts_with($mime, 'image/') && $mime !== 'image/svg+xml') {
            $kind = 'image';
        } elseif ($mime === 'application/pdf' || $ext === 'pdf') {
            $kind = 'pdf';
        } elseif ($mime === 'message/rfc822' || $ext === 'eml') {
            $kind = 'eml';
        } elseif (
            in_array($mime, self::PREVIEWABLE_MIMES, true)
            || str_starts_with($mime, 'text/')
            || in_array($ext, ['txt', 'csv', 'log', 'md', 'json', 'ics', 'vcf'], true)
        ) {
            $kind = 'text';
        }

        return $kind;
    }

    /** @param array<string, mixed> $headers */
    private function extractMdnAddress(array $headers): ?string
    {
        $raw = trim((string) ($headers['disposition-notification-to'] ?? $headers['return-receipt-to'] ?? ''));
        if ($raw === '') {
            return null;
        }
        if (preg_match('/<([^<>\s]+@[^<>\s]+)>/', $raw, $m) && filter_var($m[1], FILTER_VALIDATE_EMAIL) !== false) {
            return $m[1];
        }

        return filter_var($raw, FILTER_VALIDATE_EMAIL) !== false ? $raw : null;
    }

    /** @return array{type: string, label: string, badge: string, icon: string}|null */
    private function detectCryptoStatus(MailMessageDetailDto $detail): ?array
    {
        $ct = strtolower((string) ($detail->headers['content-type'] ?? ''));
        $bodySample = $detail->textBody . "\n" . $detail->htmlBody;

        return $this->detectPgpCrypto($ct, $bodySample)
            ?? $this->detectVerifiedSmimeVerdict($detail)
            ?? $this->detectSmimeCrypto($ct)
            ?? $this->detectAttachedPgpKey($detail->attachments);
    }

    /** @return array{type: string, label: string, badge: string, icon: string}|null */
    private function detectVerifiedSmimeVerdict(MailMessageDetailDto $detail): ?array
    {
        $status = strtolower(trim((string) ($detail->smimeStatus ?? '')));
        if ($status === '') {
            return null;
        }
        $customLabel = trim((string) ($detail->smimeLabel ?? ''));

        return match ($status) {
            'verified' => [
                'type' => 'smime_verified', 'badge' => 'success', 'icon' => 'bi-shield-fill-check',
                'label' => $customLabel !== '' ? $customLabel : 'S/MIME Verified Digital Signature',
            ],
            'valid_untrusted' => [
                'type' => 'smime_signed', 'badge' => 'info', 'icon' => 'bi-shield-check',
                'label' => $customLabel !== '' ? $customLabel : 'S/MIME Valid Signature (Untrusted / Corporate CA)',
            ],
            'email_mismatch' => [
                'type' => 'smime_mismatch', 'badge' => 'warning', 'icon' => 'bi-shield-exclamation',
                'label' => $customLabel !== '' ? $customLabel : 'S/MIME Signer Address Mismatch',
            ],
            'decrypted_ok' => [
                'type' => 'smime_decrypted', 'badge' => 'success', 'icon' => 'bi-shield-lock-fill',
                'label' => $customLabel !== '' ? $customLabel : 'S/MIME Decrypted Message',
            ],
            'invalid', 'decrypt_failed' => [
                'type' => 'smime_invalid', 'badge' => 'danger', 'icon' => 'bi-shield-fill-exclamation',
                'label' => $customLabel !== '' ? $customLabel : 'S/MIME Invalid or Tampered Digital Signature',
            ],
            default => null,
        };
    }

    /** @return array{type: string, label: string, badge: string, icon: string}|null */
    private function detectPgpCrypto(string $ct, string $bodySample): ?array
    {
        if (str_contains($ct, 'pgp-encrypted') || str_contains($bodySample, '-----BEGIN PGP MESSAGE-----')) {
            return [
                'type' => 'pgp_encrypted', 'label' => 'OpenPGP Encrypted Message',
                'badge' => 'warning', 'icon' => 'bi-file-earmark-lock2-fill',
            ];
        }
        if (str_contains($ct, 'pgp-signature') || str_contains($bodySample, '-----BEGIN PGP SIGNED MESSAGE-----')) {
            return [
                'type' => 'pgp_signed', 'label' => 'OpenPGP Digitally Signed Message',
                'badge' => 'info', 'icon' => 'bi-patch-check-fill',
            ];
        }

        return null;
    }

    /** @return array{type: string, label: string, badge: string, icon: string}|null */
    private function detectSmimeCrypto(string $ct): ?array
    {
        if (str_contains($ct, 'pkcs7-mime') || str_contains($ct, 'x-pkcs7-mime')) {
            $isSigned = str_contains($ct, 'signed-data');
            return [
                'type'  => $isSigned ? 'smime_signed' : 'smime_encrypted',
                'label' => $isSigned ? 'S/MIME Digitally Signed Message' : 'S/MIME Encrypted Message',
                'badge' => $isSigned ? 'info' : 'warning',
                'icon'  => $isSigned ? 'bi-shield-check' : 'bi-shield-lock-fill',
            ];
        }
        if (str_contains($ct, 'pkcs7-signature') || str_contains($ct, 'x-pkcs7-signature')) {
            return [
                'type' => 'smime_signed', 'label' => 'S/MIME Digitally Signed Message',
                'badge' => 'info', 'icon' => 'bi-shield-check',
            ];
        }

        return null;
    }

    /**
     * @param array<MailAttachmentDto> $attachments
     * @return array{type: string, label: string, badge: string, icon: string}|null
     */
    private function detectAttachedPgpKey(array $attachments): ?array
    {
        foreach ($attachments as $att) {
            $ext = strtolower(pathinfo($att->filename, PATHINFO_EXTENSION));
            if (strtolower($att->mimeType) === 'application/pgp-keys' || $ext === 'asc') {
                return [
                    'type' => 'pgp_key', 'label' => 'OpenPGP Public Key Attached',
                    'badge' => 'secondary', 'icon' => 'bi-key-fill',
                ];
            }
        }

        return null;
    }

    /**
     * @param array<MailAttachmentDto> $attachments
     * @return list<array<string, string>>
     */
    private function extractCalendarInvites(array $attachments): array
    {
        $invites = [];
        foreach ($attachments as $att) {
            $ext = strtolower(pathinfo($att->filename, PATHINFO_EXTENSION));
            if ($att->content === null || (strtolower($att->mimeType) !== 'text/calendar' && $ext !== 'ics')) {
                continue;
            }
            $parsed = $this->parseIcsEvent($att->content, $att->partId);
            if ($parsed !== null) {
                $invites[] = $parsed;
            }
        }

        return $invites;
    }

    /** @return array<string, string>|null */
    private function parseIcsEvent(string $rawIcs, string $partId): ?array
    {
        $unfolded = (string) preg_replace("/\r?\n[ \t]/", '', $rawIcs);
        if (!str_contains(strtoupper($unfolded), 'BEGIN:VEVENT')) {
            return null;
        }

        return [
            'summary'   => $this->extractIcsProp($unfolded, 'SUMMARY') ?: 'Calendar Event',
            'dtstart'   => $this->formatIcsTimestamp($this->extractIcsProp($unfolded, 'DTSTART')),
            'dtend'     => $this->formatIcsTimestamp($this->extractIcsProp($unfolded, 'DTEND')),
            'location'  => $this->extractIcsProp($unfolded, 'LOCATION'),
            'organizer' => str_ireplace('mailto:', '', $this->extractIcsProp($unfolded, 'ORGANIZER')),
            'method'    => strtoupper($this->extractIcsProp($unfolded, 'METHOD') ?: 'REQUEST'),
            'part_id'   => $partId,
        ];
    }

    private function extractIcsProp(string $unfolded, string $prop): string
    {
        $pattern = '/^' . preg_quote($prop, '/') . '(?:;[^:\r\n]*)?:([^\r\n]+)/im';
        if (preg_match($pattern, $unfolded, $m)) {
            return str_replace(['\\n', '\\,', '\\;'], [' ', ',', ';'], trim($m[1]));
        }

        return '';
    }

    private function formatIcsTimestamp(string $raw): string
    {
        if (preg_match('/^(\d{4})(\d{2})(\d{2})(?:T(\d{2})(\d{2}))?/', trim($raw), $m)) {
            $date = sprintf('%s-%s-%s', $m[1], $m[2], $m[3]);
            return isset($m[4], $m[5]) && $m[4] !== '' ? sprintf('%s %s:%s', $date, $m[4], $m[5]) : $date;
        }

        return trim($raw);
    }

    /**
     * @param array<MailAttachmentDto> $attachments
     * @return list<array<string, string>>
     */
    private function extractVcardContacts(array $attachments): array
    {
        $contacts = [];
        foreach ($attachments as $att) {
            $mime = strtolower($att->mimeType);
            $ext = strtolower(pathinfo($att->filename, PATHINFO_EXTENSION));
            if ($att->content === null || (!in_array($mime, ['text/vcard', 'text/x-vcard'], true) && $ext !== 'vcf')) {
                continue;
            }
            $parsed = $this->parseSingleVcard($att->content, $att->partId);
            if ($parsed !== null) {
                $contacts[] = $parsed;
            }
        }

        return $contacts;
    }

    private function extractVcardProp(string $unfolded, string $prop): string
    {
        $pattern = '/^(?:item\d+\.)?' . preg_quote($prop, '/') . '(;[^:\r\n]*)?:([^\r\n]+)/im';
        if (!preg_match($pattern, $unfolded, $m)) {
            return '';
        }
        $params = strtoupper($m[1] ?? '');
        $value = trim($m[2]);
        if (str_contains($params, 'ENCODING=QUOTED-PRINTABLE')) {
            $value = quoted_printable_decode($value);
        } elseif (str_contains($params, 'ENCODING=BASE64') || preg_match('/;ENCODING=B(?:;|$)/', $params) === 1) {
            $decoded = base64_decode($value, true);
            $value = $decoded !== false ? $decoded : $value;
        }
        if (preg_match('/CHARSET=([A-Z0-9_-]+)/', $params, $cs) && $cs[1] !== 'UTF-8') {
            $converted = @iconv($cs[1], 'UTF-8//IGNORE', $value);
            if ($converted !== false) {
                $value = $converted;
            }
        }

        return str_replace(['\\n', '\\,', '\\;'], [' ', ',', ';'], trim($value));
    }

    /**
     * @param array<MailAttachmentDto> $attachments
     * @return array<string, string>
     */
    private function classifyPreviewableParts(array $attachments): array
    {
        $map = [];
        foreach ($attachments as $att) {
            $kind = $this->resolvePreviewKind($att->mimeType, $att->filename);
            if ($kind !== null) {
                $map[$att->partId] = $kind;
            }
        }

        return $map;
    }
}
