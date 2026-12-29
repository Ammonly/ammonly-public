<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Contract\MimeDecoderInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageSummaryDto;

/**
 * Enriches message summary DTO and parses RFC 2822 email address headers.
 *
 * @package App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client
 */
final readonly class MimeSummaryEnricher
{
    /**
     * @param MimeDecoderInterface $decoder MIME decoder service.
     */
    public function __construct(private MimeDecoderInterface $decoder)
    {
    }

    /**
     * Enriches message summary DTO with accurate values parsed from RFC 822 headers.
     *
     * @param array<string, string> $headers Parsed MIME headers.
     * @param MailMessageSummaryDto $summary Initial summary.
     * @param bool $hasAttachments Whether attachments were found.
     * @return MailMessageSummaryDto Enriched summary DTO.
     */
    public function enrichSummary(
        array $headers,
        MailMessageSummaryDto $summary,
        bool $hasAttachments
    ): MailMessageSummaryDto {
        $rawSubject = (string) ($headers['subject'] ?? '');
        $subject = $rawSubject !== '' ? $this->decoder->decodeHeader($rawSubject) : $summary->subject;
        if ($subject === '') {
            $subject = '(No Subject)';
        }

        $rawFrom = (string) ($headers['from'] ?? '');
        [$parsedFromName, $parsedFromEmail] = $this->parseAddressHeader($rawFrom);
        $fromEmail = $parsedFromEmail !== '' ? $parsedFromEmail : $summary->fromEmail;
        $fromName = $fromEmail;
        if ($parsedFromName !== '') {
            $fromName = $parsedFromName;
        } elseif ($summary->fromName !== '') {
            $fromName = $summary->fromName;
        }

        $rawTo = (string) ($headers['to'] ?? '');
        $parsedTo = $rawTo !== '' ? $this->parseAddressList($rawTo) : [];
        $to = $parsedTo !== [] ? $parsedTo : $summary->to;

        $rawCc = (string) ($headers['cc'] ?? '');
        $parsedCc = $rawCc !== '' ? $this->parseAddressList($rawCc) : [];
        $cc = $parsedCc !== [] ? $parsedCc : $summary->cc;

        $rawDate = (string) ($headers['date'] ?? '');
        $dateStr = $rawDate !== '' ? $rawDate : $summary->date;
        $timestamp = $rawDate !== '' ? (int) strtotime($rawDate) : $summary->dateTimestamp;

        $rawMsgId = isset($headers['message-id']) ? (string) $headers['message-id'] : null;
        $messageId = $rawMsgId !== null ? trim($rawMsgId) : $summary->messageId;
        $inReplyTo = isset($headers['in-reply-to'])
            ? trim((string) $headers['in-reply-to'])
            : $summary->inReplyTo;
        $references = $this->parseReferencesHeader((string) ($headers['references'] ?? ''), $summary->references);
        $priority = $this->parsePriorityHeaders($headers, $summary->priority);

        return new MailMessageSummaryDto(
            uid: $summary->uid,
            messageId: $messageId,
            subject: $subject,
            fromName: $fromName,
            fromEmail: $fromEmail,
            to: $to,
            cc: $cc,
            date: $dateStr,
            dateTimestamp: $timestamp,
            size: $summary->size,
            isSeen: $summary->isSeen,
            isFlagged: $summary->isFlagged,
            isAnswered: $summary->isAnswered,
            isDraft: $summary->isDraft,
            hasAttachments: $hasAttachments || $summary->hasAttachments,
            folder: $summary->folder,
            keywords: $summary->keywords,
            inReplyTo: $inReplyTo,
            references: $references,
            priority: $priority
        );
    }

    /**
     * @param array<string> $fallback
     * @return array<string>
     */
    private function parseReferencesHeader(string $rawRefs, array $fallback): array
    {
        if (trim($rawRefs) === '') {
            return $fallback;
        }
        if (preg_match_all('/<[^<>\s]+@[^<>\s]+>/', $rawRefs, $matches)) {
            return array_values(array_unique($matches[0]));
        }

        return $fallback;
    }

    /**
     * @param array<string, mixed> $headers
     */
    private function parsePriorityHeaders(array $headers, int $fallback): int
    {
        $xPrio = trim((string) ($headers['x-priority'] ?? ''));
        if ($xPrio !== '' && preg_match('/^([1-5])/', $xPrio, $m)) {
            return (int) $m[1];
        }

        $importance = strtolower(trim((string) ($headers['importance'] ?? $headers['priority'] ?? '')));
        return match ($importance) {
            'high', 'urgent'     => 1,
            'low', 'non-urgent'  => 5,
            'normal'             => 3,
            default              => $fallback,
        };
    }

    /**
     * Parses RFC 2822 From / Sender address string into display name and email address.
     *
     * @param string $header Raw address header.
     * @return array{0: string, 1: string} Name and email.
     */
    public function parseAddressHeader(string $header): array
    {
        $header = trim($header);
        if ($header === '') {
            return ['', ''];
        }

        if (preg_match('/^(.*?)\s*<([^>]+)>$/', $header, $m)) {
            $rawName = trim($m[1], " \t\n\r\0\x0B\"'");
            $name = $rawName !== '' ? $this->decoder->decodeHeader($rawName) : '';
            $email = trim($m[2]);
            return [$name !== '' ? $name : $email, $email];
        }

        $isEmail = filter_var($header, FILTER_VALIDATE_EMAIL) !== false;
        return [$header, $isEmail ? $header : ''];
    }

    /**
     * Parses comma-separated list of RFC 2822 recipient addresses.
     *
     * @param string $header Raw To / Cc header.
     * @return array<string> Formatted address strings.
     */
    public function parseAddressList(string $header): array
    {
        $parts = preg_split('/,(?=(?:[^\"]*\"[^\"]*\")*[^\"]*$)/', $header);
        if ($parts === false) {
            return [];
        }

        $result = [];
        foreach ($parts as $part) {
            $trimmed = trim($part);
            if ($trimmed !== '') {
                $result[] = $this->decoder->decodeHeader($trimmed);
            }
        }

        return $result;
    }
}
