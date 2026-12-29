<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageDetailDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMessageSummaryDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailMimePartDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailSearchCriteriaDto;

/**
 * Webmail Message Service Contract.
 *
 * Coordinates message listing, server-side filtering, isolated HTML sanitization,
 * flag toggling, and multi-message batch operations.
 *
 * @package App\Modules\Workspace\Desk\Emails\Domain\Contract
 */
interface WebmailMessageServiceInterface
{
    /**
     * Fetches paginated message list for a specific mailbox folder.
     *
     * @param int                   $mailboxId Mailbox primary key.
     * @param int                   $userId    Current user ID.
     * @param MailSearchCriteriaDto $criteria  Search and sort parameters.
     * @param int                   $page      Page index (1-based).
     * @param int                   $perPage   Items per page.
     * @return array{messages: array<MailMessageSummaryDto>, total: int}
     */
    public function fetchMessages(
        int $mailboxId,
        int $userId,
        MailSearchCriteriaDto $criteria,
        int $page = 1,
        int $perPage = 25
    ): array;

    /**
     * Retrieves sanitized message details.
     *
     * @param int    $mailboxId         Mailbox primary key.
     * @param int    $userId            Current user ID.
     * @param string $folder            IMAP folder name.
     * @param string $messageUid        Message UID string.
     * @param bool   $markAsSeen        Whether to flag message as seen.
     * @param bool   $allowRemoteImages Whether to allow remote external images.
     * @return MailMessageDetailDto Sanitized message detail.
     */
    public function getMessageDetail(
        int $mailboxId,
        int $userId,
        string $folder,
        string $messageUid,
        bool $markAsSeen = true,
        bool $allowRemoteImages = false
    ): MailMessageDetailDto;

    /**
     * Streams binary payload of a single MIME attachment part.
     */
    public function getMimePart(
        int $mailboxId,
        int $userId,
        string $folder,
        string $messageUid,
        string $partId
    ): MailMimePartDto;

    /**
     * Retrieves full raw RFC 822 / EML message source string.
     */
    public function getRawMessageSource(
        int $mailboxId,
        int $userId,
        string $folder,
        string $messageUid
    ): string;

    /**
     * Toggles flags (\Seen, \Flagged) for given messages.
     *
     * @param int           $mailboxId Mailbox primary key.
     * @param int           $userId    Current user ID.
     * @param string        $folder    Mailbox folder path.
     * @param array<string> $uids      Target message UIDs.
     * @param array<string> $flags     Flag names.
     * @param bool          $add       True to set, false to unset.
     */
    public function setFlags(
        int $mailboxId,
        int $userId,
        string $folder,
        array $uids,
        array $flags,
        bool $add = true
    ): void;

    /**
     * Toggles an RFC 5788 keyword/label on specified messages.
     *
     * @param int           $mailboxId Mailbox ID.
     * @param int           $userId    User ID.
     * @param string        $folder    Folder path.
     * @param array<string> $uids      Message UIDs.
     * @param string        $keyword   Keyword flag (e.g. $Important, $Work).
     * @param bool          $add       True to add, false to remove.
     */
    public function toggleKeyword(
        int $mailboxId,
        int $userId,
        string $folder,
        array $uids,
        string $keyword,
        bool $add = true
    ): void;

    /**
     * Moves messages from source folder to target folder.
     *
     * @param int           $mailboxId    Mailbox ID.
     * @param int           $userId       User ID.
     * @param string        $sourceFolder Source folder.
     * @param string        $targetFolder Target folder.
     * @param array<string> $uids         Message UIDs.
     */
    public function moveMessages(
        int $mailboxId,
        int $userId,
        string $sourceFolder,
        string $targetFolder,
        array $uids
    ): void;
}
