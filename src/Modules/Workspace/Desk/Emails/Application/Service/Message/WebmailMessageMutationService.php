<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Message;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Repository\RecordCoOwnerRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\Connection\WebmailConnectionManagerInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\Folder\WebmailFolderCacheManagerInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\MailProtocolDriverInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailMessageException;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailSearchCriteriaDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Infrastructure\Protocol\Imap\ImapProtocolDriver;
use InvalidArgumentException;
use App\Modules\Workspace\Desk\Emails\Domain\Service\SpecialFolderPathResolver;

/**
 * Handles message state mutations: flag toggling, moving within or cross-mailbox, and deletion.
 */
final readonly class WebmailMessageMutationService
{
    private const string MODULE_NAME = 'user_mailboxes';
    private const string FLAG_SEEN = '\\Seen';

    public function __construct(
        private WebmailConnectionManagerInterface $connectionManager,
        private WebmailMessageCacheManager $cacheManager,
        private MailRepositoryInterface $mailRepo,
        private RecordCoOwnerRepositoryInterface $coOwnerRepo,
        private ?WebmailFolderCacheManagerInterface $folderCache = null,
    ) {
    }

    public function syncFolderUnseenCount(int $mailboxId, string $folder, int $unseenCount): void
    {
        $this->folderCache?->setFolderUnseenCount($mailboxId, $folder, $unseenCount);
    }

    public function adjustFolderUnseenDelta(int $mailboxId, string $folder, int $delta): void
    {
        $this->folderCache?->adjustFolderUnseenDelta($mailboxId, $folder, $delta);
    }

    public function invalidateFolderCache(int $mailboxId): void
    {
        $this->folderCache?->invalidateCachedAccountFolders($mailboxId);
    }

    /**
     * Toggles flags (\Seen, \Flagged) for given messages.
     *
     * @param array<string> $uids
     * @param array<string> $flags
     */
    public function setFlags(
        int $mailboxId,
        int $userId,
        string $folder,
        array $uids,
        array $flags,
        bool $add = true
    ): void {
        $mailbox = $this->assertMailboxAccess($mailboxId, $userId);
        $driver  = $this->connectionManager->connectDriver($mailbox);

        try {
            $driver->setFlags($folder, $uids, $flags, $add);
            $this->cacheManager->invalidateMailboxMessagesCache($mailboxId);
            if (in_array(self::FLAG_SEEN, $flags, true) && $uids !== []) {
                $this->adjustFolderUnseenDelta($mailboxId, $folder, $add ? -count($uids) : count($uids));
            }
        } finally {
            $driver->disconnect();
        }
    }

    /**
     * Toggles an RFC 5788 keyword/label on specified messages.
     *
     * @param array<string> $uids
     */
    public function toggleKeyword(
        int $mailboxId,
        int $userId,
        string $folder,
        array $uids,
        string $keyword,
        bool $add = true
    ): void {
        $this->setFlags($mailboxId, $userId, $folder, $uids, [$keyword], $add);
    }

    /**
     * Moves messages from source folder to target folder.
     */
    public function moveMessages(
        int $mailboxId,
        int $userId,
        string $sourceFolder,
        string $targetFolder,
        array $uids
    ): void {
        if (trim($targetFolder) === '' || $uids === [] || strcasecmp(trim($sourceFolder), trim($targetFolder)) === 0) {
            return;
        }
        $mailbox = $this->assertMailboxAccess($mailboxId, $userId);
        $driver  = $this->connectionManager->connectDriver($mailbox);

        try {
            $driver->moveMessages($sourceFolder, $targetFolder, $uids);
            $this->cacheManager->invalidateMailboxMessagesCache($mailboxId);
            $this->invalidateFolderCache($mailboxId);
        } finally {
            $driver->disconnect();
        }
    }

    /**
     * Copies messages from source folder to target folder within the same mailbox.
     *
     * @param array<string> $uids
     */
    public function copyMessages(
        int $mailboxId,
        int $userId,
        string $sourceFolder,
        string $targetFolder,
        array $uids
    ): void {
        if ($targetFolder === '' || $uids === []) {
            return;
        }
        $mailbox = $this->assertMailboxAccess($mailboxId, $userId);
        $driver  = $this->connectionManager->connectDriver($mailbox);

        try {
            $driver->copyMessages($sourceFolder, $targetFolder, $uids);
            $this->cacheManager->invalidateMailboxMessagesCache($mailboxId);
        } finally {
            $driver->disconnect();
        }
    }

    /**
     * Marks all unread messages in a folder as \Seen.
     */
    public function markFolderAsRead(int $mailboxId, int $userId, string $folder): int
    {
        $mailbox = $this->assertMailboxAccess($mailboxId, $userId);
        $driver  = $this->connectionManager->connectDriver($mailbox);

        try {
            $criteria = new MailSearchCriteriaDto(folder: $folder, isUnreadOnly: true);
            $res = $driver->fetchMessages($folder, $criteria, 1, 10000);
            $uids = array_map(static fn($m): string => $m->uid, $res['messages']);
            if ($uids !== []) {
                $driver->setFlags($folder, $uids, [self::FLAG_SEEN], true);
                $this->cacheManager->invalidateMailboxMessagesCache($mailboxId);
            }
            $this->syncFolderUnseenCount($mailboxId, $folder, 0);

            return count($uids);
        } finally {
            $driver->disconnect();
        }
    }

    /**
     * Permanently expunges \Deleted messages in a folder (IMAP EXPUNGE).
     */
    public function compactFolder(int $mailboxId, int $userId, string $folder): void
    {
        $mailbox = $this->assertMailboxAccess($mailboxId, $userId);
        $driver  = $this->connectionManager->connectDriver($mailbox);

        try {
            if ($driver instanceof ImapProtocolDriver) {
                $driver->expungeFolder($folder);
            }
            $this->cacheManager->invalidateMailboxMessagesCache($mailboxId);
        } finally {
            $driver->disconnect();
        }
    }

    /** Permanently deletes all messages inside Trash or Spam folder. */
    public function emptyFolder(int $mailboxId, int $userId, string $folder): int
    {
        $mailbox = $this->assertMailboxAccess($mailboxId, $userId);
        $this->assertEmptyFolderAllowed($mailbox, $mailboxId, $userId, $folder);
        $driver  = $this->connectionManager->connectDriver($mailbox);

        try {
            $res = $driver->fetchMessages($folder, new MailSearchCriteriaDto(folder: $folder), 1, 10000);
            $uids = array_map(static fn($m): string => $m->uid, $res['messages']);
            if ($uids !== []) {
                $driver->deleteMessages($folder, $uids, true);
                $this->cacheManager->invalidateMailboxMessagesCache($mailboxId);
            }
            $this->syncFolderUnseenCount($mailboxId, $folder, 0);

            return count($uids);
        } finally {
            $driver->disconnect();
        }
    }

    private function assertEmptyFolderAllowed(UserMailbox $mailbox, int $mailboxId, int $userId, string $folder): void
    {
        if (
            $mailbox->isShared
            && $mailbox->owner !== $userId
            && !$this->coOwnerRepo->isCoOwner(self::MODULE_NAME, $mailboxId, $userId)
        ) {
            throw new WebmailMessageException('Only the mailbox owner or co-owner can empty shared mailbox folders.');
        }

        $trimmed = trim($folder);
        $resolver = new SpecialFolderPathResolver();
        $trash = $resolver->resolveTrash($mailbox);
        $spam = $resolver->resolveSpam($mailbox);
        if ($trimmed === '' || (strcasecmp($trimmed, $trash) !== 0 && strcasecmp($trimmed, $spam) !== 0)) {
            throw new WebmailMessageException('Only Trash or Spam folders can be permanently emptied.');
        }
    }

    /**
     * Appends an imported RFC 822 (.eml) message payload into the target folder.
     *
     * @param array<string> $flags
     */
    public function importRawMessage(
        int $mailboxId,
        int $userId,
        string $folder,
        string $rawEml,
        array $flags = [self::FLAG_SEEN]
    ): ?string {
        $trimmed = ltrim($rawEml);
        $hasValidHeader = preg_match('/^(?:From\s+\S+.*\r?\n)?[A-Za-z0-9\-]{2,64}\s*:\s*\S*/', $trimmed) === 1;
        if (
            $trimmed === ''
            || str_contains($rawEml, "\0")
            || strlen($rawEml) > 31457280
            || (!str_contains($trimmed, "\n") && !str_contains($trimmed, "\r"))
            || !$hasValidHeader
        ) {
            throw new InvalidArgumentException('Invalid RFC 822 (.eml) message content.');
        }

        $mailbox = $this->assertMailboxAccess($mailboxId, $userId);
        $driver  = $this->connectionManager->connectDriver($mailbox);

        try {
            $uid = $driver->appendRawMessage($folder, $rawEml, $flags);
            $this->cacheManager->invalidateMailboxMessagesCache($mailboxId);
            $this->invalidateFolderCache($mailboxId);

            return $uid;
        } finally {
            $driver->disconnect();
        }
    }

    /**
     * Moves messages across two different mailboxes for the authorized user.
     *
     * @param array<string> $uids
     */
    public function moveMessagesCrossMailbox(
        int $sourceMailboxId,
        int $targetMailboxId,
        int $userId,
        string $sourceFolder,
        string $targetFolder,
        array $uids
    ): void {
        if ($sourceMailboxId === $targetMailboxId) {
            $this->moveMessages($sourceMailboxId, $userId, $sourceFolder, $targetFolder, $uids);
            return;
        }

        $sourceMailbox = $this->assertMailboxAccess($sourceMailboxId, $userId);
        $targetMailbox = $this->assertMailboxAccess($targetMailboxId, $userId);

        $sourceDriver = $this->connectionManager->connectDriver($sourceMailbox);
        $targetDriver = $this->connectionManager->connectDriver($targetMailbox);

        try {
            foreach ($uids as $uid) {
                $uidStr = (string) $uid;
                if ($uidStr === '') {
                    continue;
                }

                $flags = $this->resolveMessageFlags($sourceDriver, $sourceFolder, $uidStr);
                $rawSource = $sourceDriver->getRawMessageSource($sourceFolder, $uidStr);
                if (trim($rawSource) === '') {
                    continue;
                }

                $appendedUid = $targetDriver->appendRawMessage($targetFolder, $rawSource, $flags);
                if ($appendedUid !== null && $appendedUid !== '') {
                    $sourceDriver->deleteMessages($sourceFolder, [$uidStr], true);
                }
            }
        } finally {
            $sourceDriver->disconnect();
            $targetDriver->disconnect();
        }

        $this->cacheManager->invalidateMailboxMessagesCache($sourceMailboxId);
        $this->cacheManager->invalidateMailboxMessagesCache($targetMailboxId);
        $this->invalidateFolderCache($sourceMailboxId);
        $this->invalidateFolderCache($targetMailboxId);
    }

    /**
     * Resolves message flags for cross-mailbox append.
     *
     * @return array<string>
     */
    private function resolveMessageFlags(
        MailProtocolDriverInterface $sourceDriver,
        string $sourceFolder,
        string $uidStr
    ): array {
        try {
            $detail = $sourceDriver->getMessageDetail($sourceFolder, $uidStr, false);
            $flags = [];
            if ($detail->summary->isSeen) {
                $flags[] = self::FLAG_SEEN;
            }
            if ($detail->summary->isFlagged) {
                $flags[] = '\\Flagged';
            }
            return $flags;
        } catch (\Exception) {
            return [self::FLAG_SEEN];
        }
    }

    /**
     * Deletes messages (moves to Trash if configured, or permanently deletes).
     */
    public function deleteMessages(int $mailboxId, int $userId, string $folder, array $uids): void
    {
        $mailbox = $this->assertMailboxAccess($mailboxId, $userId);
        $trashFolder = (new SpecialFolderPathResolver())->resolveTrash($mailbox);

        if (strtolower($folder) !== strtolower($trashFolder)) {
            $this->moveMessages($mailboxId, $userId, $folder, $trashFolder, $uids);
            return;
        }

        $driver = $this->connectionManager->connectDriver($mailbox);
        try {
            $driver->deleteMessages($folder, $uids, true);
            $this->cacheManager->invalidateMailboxMessagesCache($mailboxId);
            $this->invalidateFolderCache($mailboxId);
        } finally {
            $driver->disconnect();
        }
    }

    /**
     * Asserts that the current user has access to the mailbox.
     */
    public function assertMailboxAccess(int $mailboxId, int $userId): UserMailbox
    {
        $mailbox = $this->mailRepo->findUserMailboxById($mailboxId);
        if ($mailbox === null) {
            throw new InvalidArgumentException(sprintf('Mailbox %d not found.', $mailboxId));
        }

        $isOwner   = $mailbox->owner === $userId;
        $isCoOwner = $this->coOwnerRepo->isCoOwner(self::MODULE_NAME, $mailboxId, $userId);

        if (!$isOwner && !$isCoOwner && !$mailbox->isShared) {
            throw new WebmailMessageException('Access denied to requested mailbox.');
        }

        return $mailbox;
    }
}
