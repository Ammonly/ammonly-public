<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Compose\WebmailAttachmentStagingService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailMessageService;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageDetailDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use Exception;

/**
 * Resolves subject, recipients, sender mailbox identity, threading headers, attachments, and quoted body
 * for Reply, Reply All, Forward, Forward as .eml, Edit as New, and Draft resume.
 */
final readonly class WebmailComposePrefillResolver
{
    private const string HTML_EMPTY_LINE = '<p><br></p>';

    public function __construct(
        private WebmailMessageService $messageService,
        private ?WebmailAttachmentStagingService $stagingService = null,
    ) {
    }

    /** @param array<int, UserMailbox> $mailboxes */
    public function resolveDefaultMailboxId(array $mailboxes): int
    {
        $def = array_find($mailboxes, static fn(UserMailbox $m): bool => $m->isDefault);

        return $def !== null ? $def->id : ($mailboxes[0]->id ?? 0);
    }

    /**
     * @param array<int, UserMailbox> $mailboxes
     * @param array<string, mixed>    $params
     * @return array{0: string, 1: string, 2: string, 3: string, 4: string, 5: ?string}
     */
    public function resolveComposePrefillData(array $mailboxes, int $mailboxId, int $userId, array $params): array
    {
        $ctx = $this->resolveComposePrefillContext($mailboxes, $mailboxId, $userId, $params);
        return [$ctx['subject'], $ctx['to'], $ctx['cc'], $ctx['bcc'], $ctx['body'], $ctx['in_reply_to']];
    }

    /**
     * @param array<int, UserMailbox> $mailboxes
     * @param array<string, mixed>    $params
     * @return array<string, mixed>
     */
    public function resolveComposePrefillContext(array $mailboxes, int $mailboxId, int $userId, array $params): array
    {
        $signature = $this->resolveSignaturePrefill($mailboxes, $mailboxId);
        $ownEmail = $this->resolveMailboxEmail($mailboxes, $mailboxId);
        if ($mailboxId > 0) {
            $modeResult = $this->tryResolveMessageActionMode(
                $mailboxes, $mailboxId, $userId, $params, $signature, $ownEmail
            );
            if ($modeResult !== null) {
                return $modeResult;
            }
        }
        return $this->buildContextRow([
            'subject'     => (string) ($params['subject'] ?? ''),
            'to'          => (string) ($params['to'] ?? ''),
            'cc'          => (string) ($params['cc'] ?? ''),
            'bcc'         => (string) ($params['bcc'] ?? ''),
            'body'        => $this->formatInitialCustomBody((string) ($params['body'] ?? ''), $signature),
            'in_reply_to' => !empty($params['in_reply_to']) ? (string) $params['in_reply_to'] : null,
        ]);
    }

    private function formatInitialCustomBody(string $customBody, string $signature): string
    {
        if ($customBody !== '') {
            return nl2br(htmlspecialchars($customBody, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . $signature;
        }

        return $signature !== '' ? self::HTML_EMPTY_LINE . $signature : '';
    }

    /**
     * @param array<int, UserMailbox> $mailboxes
     * @param array<string, mixed>    $params
     * @return array<string, mixed>|null
     */
    private function tryResolveMessageActionMode(
        array $mailboxes, int $mailboxId, int $userId, array $params, string $signature, string $ownEmail
    ): ?array {
        $folder = trim((string) ($params['folder'] ?? '')) ?: 'INBOX';
        $resolved = null;
        if (($uid = trim((string) ($params['reply_all_uid'] ?? ''))) !== '') {
            $resolved = $this->buildReplyContext(
                $mailboxes, $mailboxId, $userId, $folder, $uid,
                ['isReplyAll' => true, 'signature' => $signature, 'ownEmail' => $ownEmail]
            );
        } elseif (($uid = trim((string) ($params['reply_uid'] ?? ''))) !== '') {
            $resolved = $this->buildReplyContext(
                $mailboxes, $mailboxId, $userId, $folder, $uid,
                ['isReplyAll' => false, 'signature' => $signature, 'ownEmail' => $ownEmail]
            );
        } elseif (($uid = trim((string) ($params['forward_all_uid'] ?? ''))) !== '') {
            $resolved = $this->buildForwardContext($mailboxId, $userId, $folder, $uid, $signature, true, $ownEmail);
        } elseif (($uid = trim((string) ($params['forward_uid'] ?? ''))) !== '') {
            $resolved = $this->buildForwardContext($mailboxId, $userId, $folder, $uid, $signature);
        } elseif (($uid = trim((string) ($params['forward_attachment_uid'] ?? ''))) !== '') {
            $resolved = $this->buildForwardAsAttachmentContext($mailboxId, $userId, $folder, $uid, $signature);
        } elseif (($uid = trim((string) ($params['edit_as_new_uid'] ?? $params['draft_uid'] ?? ''))) !== '') {
            $resolved = $this->buildEditAsNewContext($mailboxId, $userId, $folder, $uid, !empty($params['draft_uid']));
        }

        return $resolved;
    }

    /**
     * @param array<int, UserMailbox>                                      $mailboxes
     * @param array{isReplyAll: bool, signature: string, ownEmail: string} $opts
     * @return array<string, mixed>
     */
    private function buildReplyContext(
        array $mailboxes, int $mailboxId, int $userId, string $folder, string $uid, array $opts
    ): array {
        $isReplyAll = $opts['isReplyAll'];
        $signature = $opts['signature'];
        $ownEmail = $opts['ownEmail'];
        try {
            $detail = $this->messageService->getMessageDetail($mailboxId, $userId, $folder, $uid, false);
            $matchedMboxId = $this->matchRecipientMailboxId($mailboxes, $detail, $mailboxId);
            if ($matchedMboxId !== $mailboxId) {
                $signature = $this->resolveSignaturePrefill($mailboxes, $matchedMboxId);
                $ownEmail = $this->resolveMailboxEmail($mailboxes, $matchedMboxId);
            }
            $subject = preg_match('/^re\s*:/i', $detail->summary->subject) === 1
                ? $detail->summary->subject
                : 'Re: ' . $detail->summary->subject;
            $primaryTo = $this->extractPrimaryReplyAddress($detail, $ownEmail);
            $refs = $detail->summary->references;
            if (!empty($detail->summary->messageId)) {
                $refs[] = $detail->summary->messageId;
            }
            $esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $body = self::HTML_EMPTY_LINE . $signature
                . sprintf(
                    '<p class="text-muted small">On %s, %s wrote:</p>',
                    $esc($detail->summary->date),
                    $esc($detail->summary->fromName ?: $detail->summary->fromEmail)
                ) . '<blockquote>' . $this->formatQuotedBody($detail) . '</blockquote>';

            return $this->buildContextRow([
                'subject'            => $subject,
                'to'                 => $primaryTo,
                'cc'                 => $isReplyAll ? $this->buildReplyAllCcCsv($detail, $primaryTo, $ownEmail) : '',
                'body'               => $body,
                'in_reply_to'        => $detail->summary->messageId,
                'references'         => implode(' ', array_values(array_unique($refs))),
                'replied_folder'     => $folder,
                'replied_uid'        => $uid,
                'matched_mailbox_id' => $matchedMboxId,
            ]);
        } catch (Exception) {
            return $this->buildContextRow();
        }
    }

    /** @param array<int, UserMailbox> $mailboxes */
    private function matchRecipientMailboxId(array $mailboxes, MailMessageDetailDto $detail, int $fallbackId): int
    {
        if (count($mailboxes) <= 1) {
            return $fallbackId;
        }
        $candidates = [];
        foreach (['delivered-to', 'x-original-to'] as $hdrKey) {
            if (!empty($detail->headers[$hdrKey])) {
                $candidates[] = $this->normalizeAddress((string) $detail->headers[$hdrKey]);
            }
        }
        foreach (array_merge($detail->summary->to, $detail->summary->cc) as $rawRecipient) {
            $candidates[] = $this->normalizeAddress((string) $rawRecipient);
        }
        foreach (array_filter($candidates) as $candidateEmail) {
            $found = array_find(
                $mailboxes,
                static fn(UserMailbox $m): bool => strcasecmp(trim($m->email), $candidateEmail) === 0
            );
            if ($found !== null) {
                return $found->id;
            }
        }

        return $fallbackId;
    }

    /** @return array<string, mixed> */
    private function buildForwardContext(
        int $mboxId, int $userId, string $folder, string $uid, string $sig,
        bool $includeAllRecipients = false, string $ownEmail = '',
    ): array {
        try {
            $detail = $this->messageService->getMessageDetail($mboxId, $userId, $folder, $uid, false);
            $esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $safeTo = $esc(implode(', ', $detail->summary->to));
            $body = self::HTML_EMPTY_LINE . $sig
                . '<hr><p><strong>-------- Forwarded Message --------</strong><br>'
                . '<strong>Subject:</strong> ' . $esc($detail->summary->subject) . '<br>'
                . '<strong>Date:</strong> ' . $esc($detail->summary->date) . '<br>'
                . '<strong>From:</strong> ' . $esc($detail->summary->fromEmail) . '<br>'
                . ($safeTo !== '' ? '<strong>To:</strong> ' . $safeTo . '<br>' : '')
                . '</p>' . $this->formatQuotedBody($detail);
            $primaryTo = $includeAllRecipients ? $this->extractPrimaryReplyAddress($detail, $ownEmail) : '';
            $cc = $includeAllRecipients ? $this->buildReplyAllCcCsv($detail, $primaryTo, $ownEmail) : '';

            return $this->buildContextRow([
                'subject' => $this->prefixForwardSubject($detail->summary->subject),
                'to' => $primaryTo, 'cc' => $cc, 'body' => $body,
                'preloaded_attachments' => $this->stageOriginalAttachments($mboxId, $userId, $folder, $uid, $detail),
            ]);
        } catch (Exception $e) {
            error_log('[WebmailComposePrefillResolver] buildForwardContext failed: ' . $e->getMessage());
            return $this->buildContextRow();
        }
    }

    /** @return array<string, mixed> */
    private function buildForwardAsAttachmentContext(
        int $mboxId, int $userId, string $folder, string $uid, string $sig
    ): array {
        try {
            $detail = $this->messageService->getMessageDetail($mboxId, $userId, $folder, $uid, false);
            $rawEml = $this->messageService->getRawMessageSource($mboxId, $userId, $folder, $uid);
            $staged = [];
            if ($this->stagingService !== null && $rawEml !== '') {
                $safeName = (preg_replace('/[^\w.\- ]/u', '_', $detail->summary->subject) ?: ('message_' . $uid))
                    . '.eml';
                $staged[] = $this->stagingService->stageFile(
                    bin2hex(random_bytes(16)), $safeName, 'message/rfc822', $rawEml, $userId
                );
            }
            return $this->buildContextRow([
                'subject'               => $this->prefixForwardSubject($detail->summary->subject),
                'body'                  => self::HTML_EMPTY_LINE . $sig,
                'preloaded_attachments' => $staged,
            ]);
        } catch (Exception $e) {
            error_log('[WebmailComposePrefillResolver] buildForwardAsAttachmentContext failed: ' . $e->getMessage());
            return $this->buildContextRow();
        }
    }

    private function prefixForwardSubject(string $subject): string
    {
        return preg_match('/^fwd?\s*:/i', $subject) === 1 ? $subject : 'Fwd: ' . $subject;
    }

    /** @return array<string, mixed> */
    private function buildEditAsNewContext(int $mboxId, int $userId, string $folder, string $uid, bool $resume): array
    {
        try {
            $detail = $this->messageService->getMessageDetail($mboxId, $userId, $folder, $uid, false);
            $isDraft = $resume || $detail->summary->isDraft || stripos($folder, 'draft') !== false;
            return $this->buildContextRow([
                'subject'               => $detail->summary->subject,
                'to'                    => implode(', ', $detail->summary->to),
                'cc'                    => implode(', ', $detail->summary->cc),
                'bcc'                   => implode(', ', $detail->bcc),
                'body'                  => $this->formatQuotedBody($detail),
                'in_reply_to'           => $detail->summary->inReplyTo,
                'references'            => implode(' ', $detail->summary->references),
                'existing_draft_uid'    => $isDraft ? $uid : null,
                'reply_to_email'        => $detail->replyTo !== []
                    ? $this->normalizeAddress((string) $detail->replyTo[0])
                    : '',
                'priority'              => $detail->summary->priority,
                'request_read_receipt'  => !empty($detail->headers['disposition-notification-to'])
                    || !empty($detail->headers['return-receipt-to']),
                'preloaded_attachments' => $this->stageOriginalAttachments($mboxId, $userId, $folder, $uid, $detail),
            ]);
        } catch (Exception $e) {
            error_log('[WebmailComposePrefillResolver] buildEditAsNewContext failed: ' . $e->getMessage());
            return $this->buildContextRow();
        }
    }

    private function extractPrimaryReplyAddress(MailMessageDetailDto $detail, string $ownEmail): string
    {
        if ($detail->replyTo !== []) {
            $rt = $this->normalizeAddress((string) $detail->replyTo[0]);
            if ($rt !== '') {
                return $rt;
            }
        }
        $from = $detail->summary->fromEmail;
        if ($ownEmail !== '' && strcasecmp($from, $ownEmail) === 0 && $detail->summary->to !== []) {
            return $this->normalizeAddress((string) $detail->summary->to[0]) ?: $from;
        }
        return $from;
    }

    private function buildReplyAllCcCsv(MailMessageDetailDto $detail, string $primaryTo, string $ownEmail): string
    {
        $excluded = array_filter([strtolower($primaryTo), strtolower($ownEmail)]);
        $filtered = [];
        $seen = [];
        foreach (array_merge($detail->summary->to, $detail->summary->cc) as $addr) {
            $norm = $this->normalizeAddress((string) $addr);
            if ($norm !== '' && !in_array($norm, $excluded, true) && !isset($seen[$norm])) {
                $seen[$norm] = true;
                $filtered[] = $norm;
            }
        }
        return implode(', ', $filtered);
    }

    private function normalizeAddress(string $raw): string
    {
        $trimmed = trim($raw);
        return preg_match('/<([^>]+)>/', $trimmed, $m) === 1
            ? strtolower(trim($m[1]))
            : strtolower(trim($trimmed, "\"' \t\r\n"));
    }

    private function formatQuotedBody(MailMessageDetailDto $detail): string
    {
        return trim($detail->htmlBody) !== ''
            ? HtmlSanitizerService::sanitizeOutgoingEmail($detail->htmlBody)
            : nl2br(htmlspecialchars($detail->textBody, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    /** @return list<array<string, string>> */
    private function stageOriginalAttachments(
        int $mailboxId, int $userId, string $folder, string $uid, MailMessageDetailDto $detail
    ): array {
        if ($this->stagingService === null) {
            return [];
        }
        $staged = [];
        foreach ($detail->getDownloadableAttachments() as $att) {
            $bin = $att->content
                ?? $this->messageService->getMimePart($mailboxId, $userId, $folder, $uid, $att->partId)->content;
            if ($bin !== '') {
                $staged[] = $this->stagingService->stageFile(
                    bin2hex(random_bytes(16)), $att->filename, $att->mimeType, $bin, $userId
                );
            }
        }
        return $staged;
    }

    /** @param array<int, UserMailbox> $mailboxes */
    private function resolveMailboxEmail(array $mailboxes, int $mailboxId): string
    {
        $found = array_find($mailboxes, static fn(UserMailbox $m): bool => $m->id === $mailboxId);
        return $found !== null ? strtolower(trim($found->email)) : '';
    }

    /** @param array<string, mixed> $overrides @return array<string, mixed> */
    private function buildContextRow(array $overrides = []): array
    {
        return array_merge([
            'subject' => '', 'to' => '', 'cc' => '', 'bcc' => '', 'body' => '',
            'in_reply_to' => null, 'references' => '', 'replied_folder' => null,
            'replied_uid' => null, 'existing_draft_uid' => null, 'reply_to_email' => '',
            'priority' => 3, 'request_read_receipt' => false, 'preloaded_attachments' => [],
        ], $overrides);
    }

    /** @param array<int, UserMailbox> $mailboxes */
    public function resolveSignaturePrefill(array $mailboxes, int $mailboxId): string
    {
        $found = array_find($mailboxes, static fn(UserMailbox $m): bool => $m->id === $mailboxId);
        if ($found === null || $found->signatureHtml === null || $found->signatureHtml === '') {
            return '';
        }
        $cleanSig = HtmlSanitizerService::sanitizeOutgoingEmail($found->signatureHtml);
        return '<br><br><div id="compose-active-signature" class="webmail-signature-container">' . $cleanSig . '</div>';
    }
}
