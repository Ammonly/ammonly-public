<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderStatusDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageDetailDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageSummaryDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMimePartDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailOutgoingMessageDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailSearchCriteriaDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailSendResultDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailServer;

/**
 * Universal Mail Protocol Driver Contract.
 *
 * Implements decoupled mail protocol operations (IMAP, JMAP, Exchange/Graph)
 * isolating presentation and business layers from vendor/protocol implementations.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Contract
 */
interface MailProtocolDriverInterface
{
    /**
     * Connects to mail server and authenticates credentials.
     *
     * @param UserMailbox   $mailbox Mailbox account definition.
     * @param MailServer|null $server  Mail server infrastructure node.
     */
    public function connect(UserMailbox $mailbox, ?MailServer $server = null): void;

    /**
     * Pings connection to verify session liveness.
     *
     * @return bool True if active.
     */
    public function ping(): bool;

    /**
     * Closes protocol connection.
     */
    public function disconnect(): void;

    /**
     * Lists mailbox folders with hierarchical children and special-use attributes.
     *
     * @return array<MailFolderDto> Root folder list.
     */
    public function listFolders(): array;

    /**
     * Queries folder status counters (total, unseen, UIDNEXT, HIGHESTMODSEQ).
     *
     * @param string $folderPath Protocol folder path.
     * @return MailFolderStatusDto Folder status.
     */
    public function getFolderStatus(string $folderPath): MailFolderStatusDto;

    /**
     * Creates new mailbox folder.
     *
     * @param string      $folderName   Folder name.
     * @param string|null $parentFolder Optional parent folder path.
     * @return MailFolderDto Created folder DTO.
     */
    public function createFolder(string $folderName, ?string $parentFolder = null): MailFolderDto;

    /**
     * Renames or moves existing folder.
     *
     * @param string $oldPath Source folder path.
     * @param string $newPath Target folder path.
     */
    public function renameFolder(string $oldPath, string $newPath): void;

    /**
     * Deletes mailbox folder.
     *
     * @param string $folderPath Folder path.
     */
    public function deleteFolder(string $folderPath): void;

    /**
     * Fetches paginated message summaries matching filter criteria.
     *
     * @param string                $folderPath Mailbox folder path.
     * @param MailSearchCriteriaDto $criteria   Filter and sort criteria.
     * @param int                   $page       1-based page number.
     * @param int                   $perPage    Number of items per page.
     * @return array{messages: array<MailMessageSummaryDto>, total: int} Paginated result.
     */
    public function fetchMessages(
        string $folderPath,
        MailSearchCriteriaDto $criteria,
        int $page,
        int $perPage
    ): array;

    /**
     * Fetches complete message payload (body, attachments, auth headers).
     *
     * @param string $folderPath Mailbox folder path.
     * @param string $messageUid Message UID.
     * @param bool   $markAsSeen Whether to mark message as seen.
     * @return MailMessageDetailDto Populated message detail.
     */
    public function getMessageDetail(
        string $folderPath,
        string $messageUid,
        bool $markAsSeen = true
    ): MailMessageDetailDto;

    /**
     * Streams raw binary payload of a single MIME part (attachment or inline asset).
     *
     * @param string $folderPath Mailbox folder path.
     * @param string $messageUid Message UID.
     * @param string $partId     MIME part ID.
     * @return MailMimePartDto Populated MIME part DTO.
     */
    public function getMimePartStream(string $folderPath, string $messageUid, string $partId): MailMimePartDto;

    /**
     * Retrieves full raw RFC 822 / EML message source string.
     *
     * @param string $folderPath Mailbox folder path.
     * @param string $messageUid Message UID.
     * @return string Raw EML source.
     */
    public function getRawMessageSource(string $folderPath, string $messageUid): string;

    /**
     * Updates message flags (\Seen, \Flagged, \Answered, \Deleted).
     *
     * @param string        $folderPath  Mailbox folder path.
     * @param array<string> $messageUids Target message UIDs.
     * @param array<string> $flags       Flag strings.
     * @param bool          $add         True to add flags, false to remove.
     */
    public function setFlags(string $folderPath, array $messageUids, array $flags, bool $add = true): void;

    /**
     * Moves messages from source folder to target folder.
     *
     * @param string        $sourceFolder Source folder path.
     * @param string        $targetFolder Target folder path.
     * @param array<string> $messageUids  Message UIDs to move.
     */
    public function moveMessages(string $sourceFolder, string $targetFolder, array $messageUids): void;

    /**
     * Copies messages from source folder to target folder.
     *
     * @param string        $sourceFolder Source folder path.
     * @param string        $targetFolder Target folder path.
     * @param array<string> $messageUids  Message UIDs to copy.
     */
    public function copyMessages(string $sourceFolder, string $targetFolder, array $messageUids): void;

    /**
     * Deletes messages from folder.
     *
     * @param string        $folderPath  Mailbox folder path.
     * @param array<string> $messageUids Target message UIDs.
     * @param bool          $expunge     Whether to permanently expunge immediately.
     */
    public function deleteMessages(string $folderPath, array $messageUids, bool $expunge = true): void;

    /**
     * Stores or updates message draft in Drafts folder.
     *
     * @param MailOutgoingMessageDto $message          Outgoing message payload.
     * @param string|null            $existingDraftUid Optional UID of draft to replace.
     * @return string Stored draft message UID.
     */
    public function saveDraft(MailOutgoingMessageDto $message, ?string $existingDraftUid = null): string;

    /**
     * Sends message via dedicated mailbox transport and appends copy to Sent folder.
     *
     * @param MailOutgoingMessageDto $message Outgoing message payload.
     * @return MailSendResultDto Send outcome.
     */
    public function sendMessage(MailOutgoingMessageDto $message): MailSendResultDto;

    /**
     * Retrieves mailbox storage quota and usage if supported by the protocol.
     *
     * @return array{used_kb: int, total_kb: int, percent: float}|null Quota statistics or null if unsupported.
     */
    public function getQuota(): ?array;

    /**
     * Appends a raw RFC822/MIME message payload to the specified folder with given flags.
     *
     * @param string        $folderPath Target folder path.
     * @param string        $rawPayload Raw RFC822 message payload.
     * @param array<string> $flags      IMAP flags (e.g., '\Seen', '\Flagged').
     * @return string|null Generated or assigned UID if available.
     */
    public function appendRawMessage(string $folderPath, string $rawPayload, array $flags = []): ?string;
}



