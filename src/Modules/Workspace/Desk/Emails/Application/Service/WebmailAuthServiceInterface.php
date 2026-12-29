<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailServer;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;

/**
 * Interface contract for Webmail Authentication and Mailbox Association Service.
 *
 * @package App\Modules\Workspace\Desk\Emails\Application\Service
 */
interface WebmailAuthServiceInterface
{
    /**
     * Finds all active mailboxes accessible by the given user.
     *
     * @param int $userId User ID.
     * @return array<UserMailbox> List of populated client mailboxes.
     */
    public function getUserMailboxes(int $userId): array;

    /**
     * Retrieves specific mailbox for the user or throws exception if unauthorized.
     *
     * @param int $mailboxId Mailbox primary key.
     * @param int $userId    Authenticated user ID.
     * @return UserMailbox Mailbox instance.
     */
    public function getMailboxForUser(int $mailboxId, int $userId): UserMailbox;

    /**
     * Updates mailbox identity, special folders mapping, and signature.
     *
     * @param int                    $mailboxId Mailbox ID.
     * @param int                    $userId    Current user ID for authorization check.
     * @param array<string, mixed>   $data      Settings payload.
     * @param PermissionContext|null $ctx       Optional permission context for shared mailbox CBAC.
     * @return bool True if updated successfully.
     */
    public function updateMailboxSettings(
        int $mailboxId,
        int $userId,
        array $data,
        ?PermissionContext $ctx = null,
    ): bool;

    /**
     * Updates ordering sequences for user mailboxes.
     *
     * @param int        $userId     Authenticated user ID.
     * @param array<int> $mailboxIds Ordered list of mailbox IDs.
     * @return bool True if reorder succeeded.
     */
    public function reorderMailboxes(int $userId, array $mailboxIds): bool;

    /**
     * Shifts a mailbox up or down in sort order.
     *
     * @param int    $userId    Authenticated user ID.
     * @param int    $mailboxId Target mailbox ID.
     * @param string $direction Direction ('up' or 'down').
     * @return bool True if moved.
     */
    public function moveMailbox(int $userId, int $mailboxId, string $direction): bool;

    /**
     * Authenticates user against mail server and links or creates mailbox account.
     *
     * @param int                    $userId              Current user ID.
     * @param string                 $email               Mailbox email address.
     * @param string                 $password            Raw plaintext password.
     * @param int                    $mailServerId        Selected MailServer ID.
     * @param bool                   $rememberCredentials Whether to encrypt and persist credentials.
     * @param PermissionContext|null $ctx                 Optional permission context for non-public server CBAC.
     * @return UserMailbox Populated active mailbox instance.
     */
    public function connectAndLinkMailbox(
        int $userId,
        string $email,
        string $password,
        int $mailServerId,
        bool $rememberCredentials = true,
        ?PermissionContext $ctx = null,
    ): UserMailbox;

    /**
     * Updates expired or changed credentials after successful re-authentication.
     *
     * @param int    $mailboxId           Target mailbox ID.
     * @param int    $userId              Current user ID.
     * @param string $newPassword         New plaintext password.
     * @param bool   $rememberCredentials Whether to persist credentials.
     */
    public function reauthenticateMailbox(
        int $mailboxId,
        int $userId,
        string $newPassword,
        bool $rememberCredentials = true
    ): void;

    /**
     * Unassigns and detaches mailbox access from the specified user.
     *
     * @param int $mailboxId Target mailbox ID.
     * @param int $userId    Target user ID.
     * @return bool True if unassigned successfully.
     */
    public function unassignMailbox(int $mailboxId, int $userId): bool;

    /**
     * @return array<int, MailServer>
     */
    public function findAllActiveServers(): array;

    public function findMailServerById(int $serverId): ?MailServer;

    /**
     * @param array<string, mixed> $data
     */
    public function recordOutboundEmail(array $data): void;
}
