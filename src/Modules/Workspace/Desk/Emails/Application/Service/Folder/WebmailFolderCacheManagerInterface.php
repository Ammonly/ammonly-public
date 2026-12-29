<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Folder;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderDto;

/**
 * Interface contract for Webmail folder caching and persistence management.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service\Folder
 */
interface WebmailFolderCacheManagerInterface
{
    /**
     * Saves folder tree hierarchy into database row and cache backend.
     *
     * @param int                  $mailboxId Mailbox primary key.
     * @param array<MailFolderDto> $folders   Folder hierarchy.
     */
    public function saveCachedAccountFolders(int $mailboxId, array $folders): void;

    /**
     * Retrieves cached folder hierarchy from memory cache or database.
     *
     * @param int $mailboxId Mailbox primary key.
     * @return array<MailFolderDto>|null Cached folder tree or null if none.
     */
    public function getCachedAccountFolders(int $mailboxId): ?array;

    /**
     * Updates configurable special folders mapping for a specific mailbox.
     *
     * @param int                    $mailboxId Mailbox primary key.
     * @param array<string, ?string> $mapping   Folder mappings ['sent' => '...', 'trash' => '...'].
     */
    public function updateSpecialFoldersMapping(int $mailboxId, array $mapping): void;

    /**
     * Updates folder order array in database.
     *
     * @param int           $mailboxId   Mailbox primary key.
     * @param array<string> $folderOrder Ordered folder paths.
     */
    public function updateFolderOrder(int $mailboxId, array $folderOrder): void;

    /**
     * Updates the cached unseen message counter for a specific folder path in memory and database.
     */
    public function setFolderUnseenCount(int $mailboxId, string $folderPath, int $unseenCount): void;

    /**
     * Increments or decrements the cached unseen message counter for a folder path (clamped to `>= 0`).
     */
    public function adjustFolderUnseenDelta(int $mailboxId, string $folderPath, int $delta): void;

    /**
     * Invalidates cached folder hierarchy for a mailbox in memory and database.
     */
    public function invalidateCachedAccountFolders(int $mailboxId): void;
}
