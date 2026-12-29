<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for mailbox display settings, per-user defaults, sort ordering,
 * and CONDSTORE/UIDNEXT synchronization state updates.
 */
interface WebmailMailboxSettingsRepositoryInterface
{
    /**
     * Persists global mailbox configuration, optional S/MIME credentials, and optional MFA unlock toggle.
     *
     * @param array<string, mixed> $baseFields
     * @param array<string, mixed> $smimeFields
     */
    public function updateGlobalMailboxSettings(
        int $mailboxId,
        array $baseFields,
        array $smimeFields = [],
        ?int $requireMfaUnlock = null,
    ): bool;

    /**
     * Clears `is_default = 0` across all mailboxes owned by the specified user.
     */
    public function resetOwnerDefaultMailboxes(int $userId): void;

    /**
     * Updates JSON-encoded `default_for_users` list on a single mailbox row.
     */
    public function updateDefaultForUsers(int $mailboxId, ?string $encodedUserIds): void;

    /**
     * Persists sequential `sort_order` (`10, 20, 30...`) for authorized mailbox primary keys.
     *
     * @param list<int> $orderedMailboxIds
     */
    public function updateMailboxesSortOrder(array $orderedMailboxIds): void;

    /**
     * Persists CONDSTORE `highest_modseq`, `uid_next`, `uid_validity`, and `last_sync_at` checkpoint.
     */
    public function updateMailboxSyncCheckpoint(
        int $mailboxId,
        ?int $highestModseq,
        ?int $uidNext,
        ?int $uidValidity,
    ): void;

    /**
     * Updates `sync_status` (`ok`, `auth_error`, `connection_error`) on a mailbox row.
     */
    public function updateMailboxSyncStatus(int $mailboxId, string $status): void;
}
