<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for reading and mutating cached IMAP folder hierarchies,
 * special-use folder mappings, and custom folder ordering on user mailboxes.
 */
interface WebmailFolderCacheRepositoryInterface
{
    /**
     * Reads serialized `cached_folders` JSON column for a mailbox, or null when unpopulated/unavailable.
     */
    public function readCachedFoldersJson(int $mailboxId): ?string;

    /**
     * Writes or clears (`null`) serialized `cached_folders` JSON column on a mailbox row.
     */
    public function writeCachedFoldersJson(int $mailboxId, ?string $json): void;

    /**
     * Updates special-use folder path columns (`folder_inbox`, `folder_sent`, `folder_drafts`, etc.).
     *
     * @param array<string, ?string> $mapping
     */
    public function updateSpecialFoldersMapping(int $mailboxId, array $mapping): void;

    /**
     * Persists JSON-encoded custom folder ordering list onto `folder_order`.
     */
    public function updateFolderOrderJson(int $mailboxId, string $orderJson): void;
}
