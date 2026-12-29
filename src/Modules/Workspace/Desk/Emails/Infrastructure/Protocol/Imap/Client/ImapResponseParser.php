<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Application\Service\Encoding\MailCharsetConverter;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MimeDecoderInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderStatusDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageSummaryDto;

/**
 * IMAP Protocol Response and S-Expression Parser.
 *
 * Parses RFC 3501 LIST responses, STATUS snapshots, and FLAGS into domain DTOs.
 * Delegates ENVELOPE structure decoding to ImapEnvelopeParser.
 *
 * @package App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\Client
 */
final readonly class ImapResponseParser
{
    private ImapEnvelopeParser $envelopeParser;
    private MailCharsetConverter $charsetConverter;

    public function __construct(
        private MimeDecoderInterface $decoder,
        ?ImapEnvelopeParser $envelopeParser = null
    ) {
        $this->envelopeParser = $envelopeParser ?? new ImapEnvelopeParser();
        $this->charsetConverter = new MailCharsetConverter();
    }

    /**
     * Parses RFC 3501 LIST response lines into list of MailFolderDto, decoding `UTF7-IMAP`
     * mailbox paths and attaching inline RFC 5819 `LIST-STATUS` counters when present.
     *
     * @param array<string> $lines Raw response lines.
     * @return array<MailFolderDto> Parsed folders.
     */
    public function parseListResponse(array $lines): array
    {
        $folders = [];
        $statusMap = $this->extractInlineStatusMap($lines);
        $pattern = '/^\*\s+LIST\s+\(([^)]*)\)\s+("[^"]*"|NIL)\s+("([^"]*)"|(\S+))/i';

        foreach ($lines as $line) {
            if (preg_match($pattern, trim($line), $m) === 1) {
                $folders[] = $this->buildFolderFromListMatch($m, $statusMap);
            }
        }

        return $folders;
    }

    /**
     * @param array<int, string>              $m
     * @param array<string, MailFolderStatusDto> $statusMap
     */
    private function buildFolderFromListMatch(array $m, array $statusMap): MailFolderDto
    {
        $attrs = array_values(array_filter(array_map('trim', explode(' ', trim($m[1])))));
        $rawDelim = trim($m[2], '"');
        $delimiter = ($rawDelim === 'NIL' || $rawDelim === '') ? '/' : $rawDelim;
        $rawPath = ($m[4] ?? '') !== '' ? $m[4] : ($m[5] ?? '');
        $wirePath = trim($rawPath, '"');
        $path = $this->charsetConverter->decodeUtf7Imap($wirePath);
        $parts = explode($delimiter, $path);
        $name = $this->decoder->decodeHeader((string) array_last($parts));
        $status = $statusMap[$path] ?? $statusMap[$wirePath] ?? null;

        return new MailFolderDto(
            id: base64_encode($path),
            name: $name,
            path: $path,
            delimiter: $delimiter,
            attributes: $attrs,
            specialUse: $this->detectSpecialUse($attrs, $path),
            totalMessages: $status !== null ? $status->totalMessages : 0,
            unseenMessages: $status !== null ? $status->unseenMessages : 0,
            uidNext: $status?->uidNext,
            uidValidity: $status?->uidValidity,
            highestModseq: $status?->highestModseq
        );
    }

    /**
     * Extracts inline `* STATUS "Mailbox" (...)` lines emitted during RFC 5819 `LIST-STATUS`.
     *
     * @param array<string> $lines
     * @return array<string, MailFolderStatusDto>
     */
    private function extractInlineStatusMap(array $lines): array
    {
        $map = [];
        $pattern = '/^\*\s+STATUS\s+(?:"([^"]+)"|(\S+))\s+\(([^)]*)\)/i';
        foreach ($lines as $line) {
            if (preg_match($pattern, trim($line), $m) === 1) {
                $wireFolder = $m[1] !== '' ? stripcslashes($m[1]) : $m[2];
                $utf8Folder = $this->charsetConverter->decodeUtf7Imap($wireFolder);
                $map[$utf8Folder] = $this->parseStatusResponse($utf8Folder, $line);
            }
        }

        return $map;
    }

    /**
     * Parses RFC 3501 STATUS response into MailFolderStatusDto.
     *
     * @param string $folderPath Folder path.
     * @param string $line       Status line (e.g. * STATUS "INBOX" (MESSAGES 12 UNSEEN 2 UIDNEXT 40)).
     * @return MailFolderStatusDto Populated status.
     */
    public function parseStatusResponse(string $folderPath, string $line): MailFolderStatusDto
    {
        $total    = 0;
        $unseen   = 0;
        $uidNext  = null;
        $validity = null;
        $modseq   = null;

        if (preg_match('/MESSAGES\s+(\d+)/i', $line, $m)) {
            $total = (int) $m[1];
        }
        if (preg_match('/UNSEEN\s+(\d+)/i', $line, $m)) {
            $unseen = (int) $m[1];
        }
        if (preg_match('/UIDNEXT\s+(\d+)/i', $line, $m)) {
            $uidNext = (int) $m[1];
        }
        if (preg_match('/UIDVALIDITY\s+(\d+)/i', $line, $m)) {
            $validity = (int) $m[1];
        }
        if (preg_match('/HIGHESTMODSEQ\s+(\d+)/i', $line, $m)) {
            $modseq = (int) $m[1];
        }

        return new MailFolderStatusDto(
            folderPath: $folderPath,
            totalMessages: $total,
            unseenMessages: $unseen,
            uidNext: $uidNext,
            uidValidity: $validity,
            highestModseq: $modseq
        );
    }

    /**
     * Parses RFC 3501 / RFC 7162 `SELECT` untagged lines into `[?int $exists, MailFolderStatusDto]`.
     *
     * Note: RFC 3501 `[UNSEEN <n>]` inside `SELECT` is the first-unseen sequence number, NOT an unseen count.
     *
     * @param array<string> $lines
     * @return array{0: ?int, 1: MailFolderStatusDto}
     */
    public static function parseSelectSnapshot(string $folderPath, array $lines): array
    {
        $exists = null;
        $uidValidity = null;
        $uidNext = null;
        $highestModseq = null;
        foreach ($lines as $line) {
            if (preg_match('/^\*\s+(\d+)\s+EXISTS\b/i', $line, $m) === 1) {
                $exists = (int) $m[1];
            }
            if (preg_match('/\[UIDVALIDITY\s+(\d+)\]/i', $line, $m) === 1) {
                $uidValidity = (int) $m[1];
            }
            if (preg_match('/\[UIDNEXT\s+(\d+)\]/i', $line, $m) === 1) {
                $uidNext = (int) $m[1];
            }
            if (preg_match('/\[HIGHESTMODSEQ\s+(\d+)\]/i', $line, $m) === 1) {
                $highestModseq = (int) $m[1];
            }
        }

        return [
            $exists,
            new MailFolderStatusDto(
                folderPath: $folderPath,
                totalMessages: $exists ?? 0,
                unseenMessages: 0,
                uidNext: $uidNext,
                uidValidity: $uidValidity,
                highestModseq: $highestModseq
            ),
        ];
    }

    /**
     * Parses UID FETCH response items into MailMessageSummaryDto.
     *
     * @param string $folder Mailbox folder path.
     * @param string $block  FETCH data block.
     * @return MailMessageSummaryDto|null Populated summary or null if invalid.
     */
    public function parseFetchSummary(string $folder, string $block): ?MailMessageSummaryDto
    {
        if (!preg_match('/\bUID\s+(\d+)/i', $block, $uidM)) {
            return null;
        }
        $uid = $uidM[1];

        $size = 0;
        if (preg_match('/RFC822\.SIZE\s+(\d+)/i', $block, $sizeM)) {
            $size = (int) $sizeM[1];
        }

        [$flags, $keywords] = $this->parseFlagsAndKeywords($block);
        $isSeen     = in_array('\\seen', $flags, true);
        $isFlagged  = in_array('\\flagged', $flags, true);
        $isAnswered = in_array('\\answered', $flags, true);
        $isDraft    = in_array('\\draft', $flags, true);

        [$dateStr, $timestamp] = $this->parseDateAndTimestamp($block);

        $subject   = '(No Subject)';
        $fromName  = '';
        $fromEmail = '';
        $to        = [];
        $messageId = null;
        $inReplyTo = null;

        if (preg_match('/ENVELOPE\s*\(/i', $block)) {
            $envData   = $this->envelopeParser->extractEnvelope($block);
            $subject   = $this->decoder->decodeHeader($envData['subject'] ?? '(No Subject)');
            $fromName  = $this->decoder->decodeHeader($envData['from_name'] ?? '');
            $fromEmail = $envData['from_email'] ?? '';
            $to        = $envData['to'] ?? [];
            $messageId = $envData['message_id'] ?? null;
            $inReplyTo = $envData['in_reply_to'] ?? null;
        }

        $hasAttachments = $this->detectHasAttachments($block);

        return new MailMessageSummaryDto(
            uid: $uid,
            messageId: $messageId,
            subject: $subject,
            fromName: $fromName !== '' ? $fromName : $fromEmail,
            fromEmail: $fromEmail,
            to: $to,
            date: $dateStr,
            dateTimestamp: $timestamp,
            size: $size,
            isSeen: $isSeen,
            isFlagged: $isFlagged,
            isAnswered: $isAnswered,
            isDraft: $isDraft,
            hasAttachments: $hasAttachments,
            folder: $folder,
            keywords: $keywords,
            inReplyTo: $inReplyTo
        );
    }

    /**
     * Parses flags and user keywords from FETCH block.
     *
     * @param string $block FETCH block.
     * @return array{0: array<string>, 1: array<string>} System flags and user keywords.
     */
    private function parseFlagsAndKeywords(string $block): array
    {
        $flags = [];
        $keywords = [];
        if (preg_match('/FLAGS\s+\(([^)]*)\)/i', $block, $flagsM)) {
            $rawFlags = explode(' ', trim($flagsM[1]));
            foreach ($rawFlags as $f) {
                $trimmed = trim($f);
                if ($trimmed === '') {
                    continue;
                }
                if (str_starts_with($trimmed, '\\')) {
                    $flags[] = strtolower($trimmed);
                } else {
                    $keywords[] = $trimmed;
                }
            }
        }
        return [$flags, $keywords];
    }

    /**
     * Parses INTERNALDATE string and returns date string and timestamp.
     *
     * @param string $block FETCH block.
     * @return array{0: string, 1: int} Date string and timestamp.
     */
    private function parseDateAndTimestamp(string $block): array
    {
        if (preg_match('/INTERNALDATE\s+"([^"]+)"/i', $block, $dateM)) {
            return [$dateM[1], (int) strtotime($dateM[1])];
        }
        return ['', 0];
    }

    /**
     * Checks if FETCH block indicates attachments in BODYSTRUCTURE.
     *
     * @param string $block FETCH block.
     * @return bool True if message has attachments.
     */
    private function detectHasAttachments(string $block): bool
    {
        if (preg_match('/BODYSTRUCTURE\s*\((.+)\)/is', $block, $bsM)) {
            return (bool) (preg_match('/\(["\']attachment["\']/i', $bsM[1])
                || preg_match('/\)\s*["\']mixed["\']/i', $bsM[1]));
        }
        return (bool) preg_match('/\(["\']attachment["\']/i', $block);
    }

    /**
     * Detects special use category from IMAP attributes or folder name.
     */
    private function detectSpecialUse(array $attrs, string $path): ?string
    {
        $attrMap = [
            '\\sent'    => 'sent',
            '\\drafts'  => 'drafts',
            '\\trash'   => 'trash',
            '\\junk'    => 'spam',
            '\\archive' => 'archive',
        ];

        $normalizedAttrs = array_map('strtolower', $attrs);
        $matchedSpecialUse = array_find(
            $attrMap,
            static fn(string $specialUse, string $attr): bool => in_array($attr, $normalizedAttrs, true)
        );

        return $matchedSpecialUse ?? $this->detectSpecialUseFromPath($path);
    }

    /**
     * Detects special use category from folder path name.
     */
    private function detectSpecialUseFromPath(string $path): ?string
    {
        $cleanPath = preg_replace('/^inbox[\/\.]/i', '', $path) ?? $path;
        if (str_contains($cleanPath, '/') || str_contains($cleanPath, '.')) {
            return null;
        }

        $lowerPath = strtolower($cleanPath);
        $aliasToRole = [
            'inbox'         => 'inbox',
            ''              => 'inbox',
            'sent'          => 'sent',
            'sent items'    => 'sent',
            'sent messages' => 'sent',
            'drafts'        => 'drafts',
            'draft'         => 'drafts',
            'trash'         => 'trash',
            'deleted'       => 'trash',
            'deleted items' => 'trash',
            'bin'           => 'trash',
            'spam'          => 'spam',
            'junk'          => 'spam',
            'junk email'    => 'spam',
            'junk mail'     => 'spam',
            'archive'       => 'archive',
            'archives'      => 'archive',
        ];

        return $aliasToRole[$lowerPath] ?? null;
    }
}
