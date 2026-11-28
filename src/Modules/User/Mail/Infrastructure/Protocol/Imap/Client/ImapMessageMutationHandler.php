<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Infrastructure\Protocol\Imap\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Mail\Application\Service\Message\WebmailMimeMessageBuilder;
use App\Modules\Mail\Domain\Model\UserMailbox;
use App\Modules\Mail\Domain\Model\MailOutgoingMessageDto;
use App\Modules\Mail\Domain\Model\MailSendResultDto;
use Exception;

/**
 * Handles IMAP message state mutations: flag setting, copying, moving, draft saving, and deleting.
 *
 * @package App\Modules\Mail\Infrastructure\Protocol\Imap\Client
 */
final class ImapMessageMutationHandler
{
    private const string REGEX_APPEND_UID = '/\[APPENDUID\s+\d+\s+(\d+)\]/i';
    private const string REGEX_VALID_FLAG = '/^[\\\\$]?[A-Za-z0-9_.-]+$/';

    /**
     * Stores or removes IMAP message flags.
     *
     * @param list<string> $messageUids
     * @param list<string> $flags
     */
    public function setFlags(
        ImapSocketClient $client,
        ImapSearchResolver $searchResolver,
        array $messageUids,
        array $flags,
        bool $add = true
    ): void {
        $validUids = $searchResolver->sanitizeUids($messageUids);
        $validFlags = $this->sanitizeFlags($flags);
        if ($validUids === [] || $validFlags === []) {
            return;
        }

        $op = $add ? '+FLAGS' : '-FLAGS';
        $cmd = sprintf(
            'UID STORE %s %s (%s)',
            implode(',', $validUids),
            $op,
            implode(' ', $validFlags)
        );
        $client->executeCommand($cmd);
    }

    /**
     * Moves messages using UID MOVE or copy+delete fallback.
     *
     * @param list<string> $messageUids
     */
    public function moveMessages(
        ImapSocketClient $client,
        ImapSearchResolver $searchResolver,
        string $sourceFolder,
        string $targetFolder,
        array $messageUids
    ): void {
        $validUids = $searchResolver->sanitizeUids($messageUids);
        if ($sourceFolder === $targetFolder || $validUids === []) {
            return;
        }

        try {
            $escapedTarget = addcslashes($targetFolder, '"\\');
            $cmd = sprintf('UID MOVE %s "%s"', implode(',', $validUids), $escapedTarget);
            $client->executeCommand($cmd);
        } catch (Exception $e) {
            error_log('[ImapMessageMutationHandler] UID MOVE fallback to copy+delete: ' . $e->getMessage());
            $this->copyMessages($client, $searchResolver, $targetFolder, $validUids);
            $this->deleteMessages($client, $searchResolver, $validUids, true);
        }
    }

    /**
     * Copies messages to another folder.
     *
     * @param list<string> $messageUids
     */
    public function copyMessages(
        ImapSocketClient $client,
        ImapSearchResolver $searchResolver,
        string $targetFolder,
        array $messageUids
    ): void {
        $validUids = $searchResolver->sanitizeUids($messageUids);
        if ($validUids === []) {
            return;
        }

        $cmd = sprintf('UID COPY %s "%s"', implode(',', $validUids), addcslashes($targetFolder, '"\\'));
        $client->executeCommand($cmd);
    }

    /**
     * Marks messages as \Deleted and optionally expunges.
     *
     * @param list<string> $messageUids
     */
    public function deleteMessages(
        ImapSocketClient $client,
        ImapSearchResolver $searchResolver,
        array $messageUids,
        bool $expunge = true
    ): void {
        $validUids = $searchResolver->sanitizeUids($messageUids);
        if ($validUids === []) {
            return;
        }

        $this->setFlags($client, $searchResolver, $validUids, ['\\Deleted'], true);
        if ($expunge) {
            $client->executeCommand('EXPUNGE');
        }
    }

    /**
     * Saves draft message into mailbox Drafts folder.
     */
    public function saveDraft(
        ImapSocketClient $client,
        ?UserMailbox $activeMailbox,
        MailOutgoingMessageDto $message,
        ?string $existingDraftUid = null,
        ?callable $deleteDraftCallback = null
    ): string {
        $draftFolder = $activeMailbox !== null
            ? ($activeMailbox->folderDrafts ?? 'Drafts')
            : 'Drafts';

        if ($existingDraftUid !== null && (!ctype_digit($existingDraftUid) || (int) $existingDraftUid <= 0)) {
            throw new \InvalidArgumentException('Invalid IMAP draft UID.');
        }

        $mimeBuilder = new WebmailMimeMessageBuilder();
        $payload = $mimeBuilder->buildEmail(
            $message,
            $activeMailbox?->smtpReplyToEmail,
            allowEmptyRecipientsForDraft: true
        )->toString();

        $res = $client->appendMessage($draftFolder, '\\Draft \\Seen', $payload);
        $newUid = preg_match(self::REGEX_APPEND_UID, $res, $m) ? $m[1] : (string) time();

        if ($existingDraftUid !== null && $deleteDraftCallback !== null) {
            try {
                $deleteDraftCallback($draftFolder, [$existingDraftUid]);
            } catch (Exception $e) {
                error_log('[ImapMessageMutationHandler] Failed to delete previous draft: ' . $e->getMessage());
            }
        }

        return $newUid;
    }

    /**
     * Appends message to Sent folder after transmission.
     */
    public function recordSentMessage(
        ImapSocketClient $client,
        ?UserMailbox $activeMailbox,
        MailOutgoingMessageDto $message
    ): MailSendResultDto {
        $sentFolder = $activeMailbox !== null
            ? ($activeMailbox->folderSent ?? 'Sent')
            : 'Sent';

        $mimeBuilder = new WebmailMimeMessageBuilder();
        $payload = $mimeBuilder->buildEmail(
            $message,
            $activeMailbox?->smtpReplyToEmail,
            allowEmptyRecipientsForDraft: true
        )->toString();

        $res = $client->appendMessage($sentFolder, '\\Seen', $payload);
        $sentUid = preg_match(self::REGEX_APPEND_UID, $res, $m) ? $m[1] : null;

        return MailSendResultDto::success(sprintf('<%s@ammonly>', bin2hex(random_bytes(16))), $sentUid);
    }

    /**
     * Retrieves storage quota using GETQUOTAROOT.
     *
     * @return array{used_kb: int, total_kb: int, percent: float}|null
     */
    public function getQuota(ImapSocketClient $client): ?array
    {
        try {
            $lines = $client->executeCommand('GETQUOTAROOT INBOX');
            foreach ($lines as $line) {
                if (preg_match('/\* QUOTA\s+\S+\s+\(STORAGE\s+(\d+)\s+(\d+)\)/i', $line, $matches)) {
                    $usedKb  = (int) $matches[1];
                    $totalKb = (int) $matches[2];
                    $percent = $totalKb > 0 ? round(($usedKb / $totalKb) * 100, 2) : 0.0;
                    return [
                        'used_kb'  => $usedKb,
                        'total_kb' => $totalKb,
                        'percent'  => $percent,
                    ];
                }
            }
        } catch (Exception $e) {
            error_log('[ImapMessageMutationHandler] GETQUOTAROOT query failed: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * Appends raw message payload to folder.
     *
     * @param list<string> $flags
     */
    public function appendRawMessage(
        ImapSocketClient $client,
        string $folderPath,
        string $rawPayload,
        array $flags = []
    ): string {
        $flagStr = implode(' ', $this->sanitizeFlags($flags));
        $res = $client->appendMessage($folderPath, $flagStr, $rawPayload);
        return preg_match(self::REGEX_APPEND_UID, $res, $m) ? $m[1] : (string) time();
    }

    /**
     * @param list<string> $flags
     * @return list<string>
     */
    private function sanitizeFlags(array $flags): array
    {
        $sanitized = [];
        foreach ($flags as $flag) {
            $trimmed = trim((string) $flag);
            if ($trimmed === '') {
                continue;
            }
            if (preg_match(self::REGEX_VALID_FLAG, $trimmed) !== 1) {
                throw new \InvalidArgumentException('Invalid IMAP flag atom.');
            }
            $sanitized[] = $trimmed;
        }

        return array_values(array_unique($sanitized));
    }
}
