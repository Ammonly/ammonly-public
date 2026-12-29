<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Compose\WebmailAttachmentStagingService;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailOutgoingMessageDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Maps sanitized HTMX compose form payloads and attachments into MailOutgoingMessageDto.
 *
 * @package App\Modules\Workspace\Desk\Emails\Presentation\Htmx
 */
final readonly class WebmailOutgoingPayloadMapper
{
    public function __construct(
        private WebmailAttachmentStagingService $stagingService
    ) {
    }

    /**
     * @param array<string, mixed> $body
     */
    public function mapToOutgoingDto(
        int $mailboxId,
        UserMailbox $activeMbox,
        array $body,
        ServerRequestInterface $request,
        bool $keepStagedTokens = false,
        ?int $currentUserId = null,
    ): MailOutgoingMessageDto {
        $toAddresses  = $this->resolveMergedAddresses($body, 'to', 'to_typeahead');
        $ccAddresses  = $this->resolveMergedAddresses($body, 'cc', 'cc_typeahead');
        $bccAddresses = $this->resolveMergedAddresses($body, 'bcc', 'bcc_typeahead');

        $isPlainTextOnly = (string) ($body['editor_format'] ?? 'html') === 'text'
            || !empty($body['is_plain_text']);
        $rawHtmlBody = (string) ($body['body_html'] ?? '');
        $htmlBody = (!$isPlainTextOnly && $rawHtmlBody !== '')
            ? HtmlSanitizerService::sanitizeOutgoingEmail($rawHtmlBody)
            : '';
        $textBody = (string) ($body['body_text'] ?? '');
        if ($textBody === '' && $htmlBody !== '') {
            $textBody = trim(html_entity_decode(strip_tags($htmlBody), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        $inReplyTo = $this->nonEmptyString($body, 'in_reply_to');
        $refsRaw = $this->nonEmptyString($body, 'references');
        $references = $this->splitReferences($refsRaw);

        $priority = isset($body['priority']) ? max(1, min(5, (int) $body['priority'])) : 3;
        $requestReadReceipt = !empty($body['request_read_receipt']);
        $replyToEmail = $this->nonEmptyString($body, 'reply_to_email');
        $existingDraftUid = $this->nonEmptyString($body, 'existing_draft_uid');
        $repliedFolder = $this->nonEmptyString($body, 'replied_folder');
        $repliedUid = $this->nonEmptyString($body, 'replied_uid');
        $smimeSign = array_key_exists('smime_sign_present', $body)
            ? !empty($body['smime_sign'])
            : $activeMbox->smimeSignDefault;
        $smimeEncrypt = !empty($body['smime_encrypt']);

        [$fromEmail, $fromName] = $this->resolveSenderIdentity($activeMbox, (string) ($body['sender_identity'] ?? ''));

        $uploadedAttachments = $this->stagingService->extractUploadedAttachments($request);
        $preloadedAttachments = $keepStagedTokens
            ? $this->stagingService->peekPreloadedAttachments($body, $currentUserId)
            : $this->stagingService->extractPreloadedAttachments($body, $currentUserId);
        $attachments = array_merge($uploadedAttachments, $preloadedAttachments);

        return new MailOutgoingMessageDto(
            mailboxId: $mailboxId,
            fromEmail: $fromEmail,
            fromName: $fromName,
            to: $toAddresses,
            cc: $ccAddresses,
            bcc: $bccAddresses,
            subject: (string) ($body['subject'] ?? ''),
            htmlBody: $htmlBody,
            textBody: $textBody,
            attachments: $attachments,
            replyToMessageId: $inReplyTo,
            existingDraftUid: $existingDraftUid,
            references: $references,
            replyToEmail: $replyToEmail,
            priority: $priority,
            requestReadReceipt: $requestReadReceipt,
            isPlainTextOnly: $isPlainTextOnly,
            repliedMessageFolder: $repliedFolder,
            repliedMessageUid: $repliedUid,
            smimeSign: $smimeSign,
            smimeEncrypt: $smimeEncrypt
        );
    }

    /** @return list<string> */
    private function splitReferences(?string $refsRaw): array
    {
        if ($refsRaw === null) {
            return [];
        }

        return preg_split('/\s+/', $refsRaw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * @param array<string, mixed> $body
     * @return list<string>
     */
    private function resolveMergedAddresses(array $body, string $primaryKey, string $fallbackKey): array
    {
        $combined = array_merge(
            $this->parseAddressCsv((string) ($body[$primaryKey] ?? '')),
            $this->parseAddressCsv((string) ($body[$fallbackKey] ?? ''))
        );
        $seen = [];
        $unique = [];
        foreach ($combined as $entry) {
            $emailKey = preg_match('/<([^>]+)>/', $entry, $m) === 1
                ? strtolower(trim($m[1]))
                : strtolower(trim($entry));
            if ($emailKey !== '' && !isset($seen[$emailKey])) {
                $seen[$emailKey] = true;
                $unique[] = $entry;
            }
        }

        return $unique;
    }

    /**
     * @return list<string>
     */
    private function parseAddressCsv(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }
        $parts = preg_split('/[,;]+(?=(?:[^"]*"[^"]*")*[^"]*$)/', $raw) ?: [];

        return array_values(array_filter(array_map('trim', $parts), static fn(string $v): bool => $v !== ''));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function nonEmptyString(array $body, string $key): ?string
    {
        $val = trim((string) ($body[$key] ?? ''));

        return $val !== '' ? $val : null;
    }

    /**
     * Resolves display name / alias from verified mailbox or configured identities.
     *
     * @return array{0: string, 1: string}
     */
    private function resolveSenderIdentity(UserMailbox $activeMbox, string $rawIdentity): array
    {
        $trimmed = trim($rawIdentity);
        if ($trimmed === '') {
            return [$activeMbox->email, $activeMbox->fromName];
        }

        if (preg_match('/^(.*?)\s*<([^>]+)>$/', $trimmed, $m)) {
            $aliasName = trim($m[1], " \t\"'");
            $aliasEmail = trim($m[2]);
            if (
                filter_var($aliasEmail, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false
                && strcasecmp($aliasEmail, $activeMbox->email) === 0
            ) {
                return [$activeMbox->email, $aliasName !== '' ? $aliasName : $activeMbox->fromName];
            }
        }

        return [$activeMbox->email, $activeMbox->fromName];
    }
}
