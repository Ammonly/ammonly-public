<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Message;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Application\Service\Security\EmailSpoofAndBidiGuard;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailOutgoingMessageDto;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Builds RFC 5322 / RFC 2047 / RFC 6531 compliant Symfony MIME Email objects for SMTP delivery and IMAP Drafts.
 *
 * Populates In-Reply-To, References, Reply-To, X-Priority / Importance, MDN Disposition-Notification-To,
 * IDN/EAI recipient normalization, plain-text vs HTML body alternatives, and calendar/binary attachments.
 */
final readonly class WebmailMimeMessageBuilder
{
    private EmailSpoofAndBidiGuard $addressGuard;

    public function __construct(?EmailSpoofAndBidiGuard $addressGuard = null)
    {
        $this->addressGuard = $addressGuard ?? new EmailSpoofAndBidiGuard();
    }

    public function buildEmail(
        MailOutgoingMessageDto $message,
        ?string $fallbackReplyToEmail = null,
        bool $allowEmptyRecipientsForDraft = false
    ): Email {
        $email = new Email();
        $fromAddr = $this->normalizeEmail($message->fromEmail);
        if ($fromAddr !== '' && $this->isValidEmail($fromAddr)) {
            $email->from(new Address($fromAddr, $this->sanitizeHeaderText($message->fromName)));
        }

        $this->addRecipients($email, $message, $allowEmptyRecipientsForDraft);
        $this->applyReplyToAndReceiptHeaders($email, $message, $fallbackReplyToEmail);
        $this->applyThreadingAndPriorityHeaders($email, $message);
        $this->applySubjectAndBody($email, $message);
        $this->attachFiles($email, $message->attachments);

        return $email;
    }

    private function addRecipients(
        Email $email,
        MailOutgoingMessageDto $message,
        bool $allowEmptyRecipientsForDraft
    ): void {
        $addedCount = 0;
        foreach ($message->to as $toAddr) {
            $parsed = $this->parseAddress($toAddr);
            if ($parsed !== null) {
                $email->addTo($parsed);
                $addedCount++;
            }
        }

        foreach ($message->cc as $ccAddr) {
            $parsed = $this->parseAddress($ccAddr);
            if ($parsed !== null) {
                $email->addCc($parsed);
                $addedCount++;
            }
        }

        foreach ($message->bcc as $bccAddr) {
            $parsed = $this->parseAddress($bccAddr);
            if ($parsed !== null) {
                $email->addBcc($parsed);
                $addedCount++;
            }
        }

        if (
            $addedCount === 0
            && $allowEmptyRecipientsForDraft
            && $this->isValidEmail($this->normalizeEmail($message->fromEmail))
        ) {
            $email->addTo(new Address(
                $this->normalizeEmail($message->fromEmail),
                $this->sanitizeHeaderText($message->fromName)
            ));
        }
    }

    private function applyReplyToAndReceiptHeaders(
        Email $email,
        MailOutgoingMessageDto $message,
        ?string $fallbackReplyToEmail
    ): void {
        $effectiveReplyTo = trim((string) ($message->replyToEmail ?? $fallbackReplyToEmail ?? ''));
        if ($effectiveReplyTo !== '') {
            $parsedReplyTo = $this->parseAddress($effectiveReplyTo);
            if ($parsedReplyTo !== null) {
                $email->replyTo($parsedReplyTo);
            }
        }

        $normalizedFrom = $this->normalizeEmail($message->fromEmail);
        if ($message->requestReadReceipt && $this->isValidEmail($normalizedFrom)) {
            $cleanName = $this->sanitizeHeaderText($message->fromName);
            if ($cleanName !== '' && preg_match('/[^\x20-\x7E]/', $cleanName) === 1) {
                $encodedName = mb_encode_mimeheader($cleanName, 'UTF-8', 'B', '');
                $dispositionTarget = sprintf('%s <%s>', $encodedName, $normalizedFrom);
            } elseif ($cleanName !== '') {
                $dispositionTarget = sprintf('"%s" <%s>', addcslashes($cleanName, '"\\'), $normalizedFrom);
            } else {
                $dispositionTarget = sprintf('<%s>', $normalizedFrom);
            }
            $email->getHeaders()->addTextHeader('Disposition-Notification-To', $dispositionTarget);
        }
    }

    private function applyThreadingAndPriorityHeaders(Email $email, MailOutgoingMessageDto $message): void
    {
        $headers = $email->getHeaders();
        $inReplyTo = $this->normalizeMessageId($message->replyToMessageId);
        if ($inReplyTo !== null) {
            $headers->addTextHeader('In-Reply-To', $inReplyTo);
        }

        $refs = [];
        foreach ($message->references as $ref) {
            $norm = $this->normalizeMessageId((string) $ref);
            if ($norm !== null) {
                $refs[] = $norm;
            }
        }
        if ($inReplyTo !== null && !in_array($inReplyTo, $refs, true)) {
            $refs[] = $inReplyTo;
        }
        if ($refs !== []) {
            $headers->addTextHeader('References', implode(' ', array_values(array_unique($refs))));
        }

        $priority = max(1, min(5, $message->priority));
        if ($priority !== 3) {
            $email->priority($priority);
            $importance = $priority <= 2 ? 'High' : 'Low';
            $headers->addTextHeader('Importance', $importance);
        }
    }

    private function applySubjectAndBody(Email $email, MailOutgoingMessageDto $message): void
    {
        $email->subject($this->sanitizeHeaderText($message->subject));

        if ($message->isPlainTextOnly) {
            $plain = $message->textBody !== ''
                ? $message->textBody
                : trim(html_entity_decode(strip_tags($message->htmlBody), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $email->text($plain !== '' ? $plain : ' ');
            return;
        }

        if ($message->htmlBody !== '') {
            $email->html($this->embedInlineDataImages($email, $message->htmlBody));
        }
        if ($message->textBody !== '') {
            $email->text($message->textBody);
        } elseif ($message->htmlBody === '') {
            $email->text(' ');
        }
    }

    /**
     * Converts inline `data:image/(png|jpeg|gif|webp);base64,...` sources into `multipart/related`
     * `cid:` embedded parts so Gmail Web, Apple Mail, and Outlook render pasted images cleanly.
     */
    private function embedInlineDataImages(Email $email, string $htmlBody): string
    {
        if (!str_contains($htmlBody, 'data:image/')) {
            return $htmlBody;
        }

        $counter = 0;
        return (string) preg_replace_callback(
            '/\bsrc\s*=\s*(["\'])data:(image\/(?:png|jpeg|gif|webp));base64,([a-z0-9+\/=\s]+)\1/i',
            static function (array $m) use ($email, &$counter): string {
                $binary = base64_decode((string) preg_replace('/\s+/', '', $m[3]), true);
                if (!is_string($binary) || $binary === '') {
                    return $m[0];
                }
                $counter++;
                $ext = strtolower(substr($m[2], 6));
                $cidName = sprintf('inline_%d_%s.%s', $counter, bin2hex(random_bytes(4)), $ext);
                $email->embed($binary, $cidName, strtolower($m[2]));

                return sprintf('src=%scid:%s%s', $m[1], $cidName, $m[1]);
            },
            $htmlBody
        );
    }

    /**
     * @param array<int, array<string, mixed>> $attachments
     */
    private function attachFiles(Email $email, array $attachments): void
    {
        $hasCalendar = false;
        foreach ($attachments as $att) {
            if (!isset($att['content'], $att['filename'])) {
                continue;
            }
            $filename = $this->sanitizeHeaderText((string) $att['filename']);
            $rawMime = $this->sanitizeHeaderText(trim((string) ($att['mimeType'] ?? '')));
            $baseMime = strtolower(trim(explode(';', $rawMime)[0] ?? ''));
            $mimeType = preg_match('/^[a-z0-9!#$&^_.+-]+\/[a-z0-9!#$&^_.+-]+$/', $baseMime) === 1
                ? $rawMime
                : 'application/octet-stream';
            if (str_ends_with(strtolower($filename), '.ics')) {
                $hasCalendar = true;
                if (!str_contains($mimeType, 'method=')) {
                    $method = str_contains(strtolower($filename), 'reply') ? 'REPLY' : 'REQUEST';
                    $mimeType = sprintf('text/calendar; charset=UTF-8; method=%s', $method);
                }
            }
            $email->attach((string) $att['content'], $filename, $mimeType);
        }

        if ($hasCalendar) {
            $email->getHeaders()->addTextHeader('Content-Class', 'urn:content-classes:calendarmessage');
        }
    }

    private function parseAddress(string $raw): ?Address
    {
        $clean = $this->sanitizeHeaderText(trim($raw));
        if ($clean === '') {
            return null;
        }

        if (preg_match('/^(.*?)\s*<([^>]+)>$/', $clean, $m)) {
            $name = trim($m[1], " \t\"'");
            $addr = $this->normalizeEmail($m[2]);
            return $this->isValidEmail($addr) ? new Address($addr, $name) : null;
        }

        $normalized = $this->normalizeEmail($clean);
        return $this->isValidEmail($normalized) ? new Address($normalized) : null;
    }

    private function normalizeEmail(string $email): string
    {
        return $this->addressGuard->normalizeAddressForTransport($this->sanitizeHeaderText($email));
    }

    private function isValidEmail(string $email): bool
    {
        return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false;
    }

    private function normalizeMessageId(?string $raw): ?string
    {
        $clean = $this->sanitizeHeaderText(trim((string) $raw));
        if ($clean === '') {
            return null;
        }
        $normalized = null;
        if (preg_match('/<([^<>\s]+@[^<>\s]+)>/', $clean, $m) === 1) {
            $normalized = '<' . $m[1] . '>';
        } elseif (preg_match('/^[^<>\s]+@[^<>\s]+$/', $clean) === 1) {
            $normalized = '<' . $clean . '>';
        }

        return $normalized;
    }

    private function sanitizeHeaderText(string $value): string
    {
        return str_replace(["\r", "\n", "\0"], '', $value);
    }
}
