<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Domain\Model\MailServer;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;

/**
 * Persistence contract for Webmail mailbox account lookups, account creation,
 * credential/OAuth2 token persistence, ownership reassignment, and inbound polling selection.
 */
interface WebmailMailboxAccountRepositoryInterface
{
    /**
     * Fetches active mailbox rows accessible to `$userId` via ownership, sharing, or co-ownership.
     *
     * @return list<array<string, mixed>>
     */
    public function findAccessibleMailboxRows(int $userId): array;

    /**
     * Fetches a single mailbox row by primary key including available extended schema columns.
     *
     * @return array<string, mixed>|null
     */
    public function findMailboxRowById(int $mailboxId): ?array;

    /**
     * Finds active inbound mailboxes eligible for background IMAP polling.
     *
     * @return array<int, UserMailbox>
     */
    public function findActiveInboundMailboxes(?string $filterEmail = null): array;

    /**
     * Inserts a newly linked IMAP/SMTP user mailbox record and returns its primary key.
     */
    public function createMailboxRecord(
        int $userId,
        string $email,
        string $encryptedPassword,
        MailServer $server,
    ): int;

    /**
     * Updates AAD-encrypted IMAP and matching SMTP password columns and resets `sync_status = 'ok'`.
     */
    public function updateMailboxCredentials(int $mailboxId, string $encryptedPassword): void;

    /**
     * Transfers mailbox ownership to `$newOwnerId`, or marks the mailbox inactive (`owner = 0`) when null.
     */
    public function reassignOrDeactivateMailbox(int $mailboxId, ?int $newOwnerId): void;

    /**
     * Persists AAD-encrypted OAuth 2.0 access/refresh tokens for either PKCE authorization or silent token refresh.
     */
    public function saveOAuthTokens(
        int $mailboxId,
        string $encryptedAccess,
        ?string $encryptedRefresh,
        string $expiresAt,
        ?int $ownerUserId = null,
        ?int $integrationId = null,
    ): bool;
}
