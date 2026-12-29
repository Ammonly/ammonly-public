<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain persistence contract for owner-isolated CardDAV contact record synchronization.
 */
interface DavContactRecordRepositoryInterface
{
    /**
     * Verifies whether the persisted contact record is owned by the given user ID.
     */
    public function isContactOwnedByUser(int $contactId, int $userId): bool;

    /**
     * Fetches an active owner-scoped contact record row for outbound CardDAV push.
     *
     * @return array<string, mixed>|null
     */
    public function findOwnedContactRecord(int $contactId, int $userId): ?array;

    /**
     * Persists updated CardDAV UID (`c_name`) and ETag (`c_etag`) metadata on an owned contact.
     */
    public function updateContactSyncMetadata(int $contactId, int $userId, string $uid, string $etag): void;

    /**
     * Finds an active owner-scoped contact row matching a CardDAV UID (`c_name`).
     *
     * @return array<string, mixed>|null
     */
    public function findExistingContactByUid(string $uid, int $userId): ?array;

    /**
     * Finds an active owner-scoped contact row matching a validated primary email address.
     *
     * @return array<string, mixed>|null
     */
    public function findExistingContactByEmail(string $email, int $userId): ?array;

    /**
     * Updates an existing owner-scoped contact record from inbound CardDAV vCard fields.
     *
     * @param array<string, mixed> $data
     */
    public function updateContactFromRemote(int $contactId, int $userId, array $data): void;

    /**
     * Inserts a new owner-scoped contact record from inbound CardDAV vCard fields.
     *
     * @param array<string, mixed> $data
     */
    public function insertContactFromRemote(int $userId, array $data): void;
}
