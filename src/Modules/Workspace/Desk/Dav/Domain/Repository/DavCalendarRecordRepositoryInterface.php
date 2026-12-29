<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain persistence contract for owner-isolated CalDAV calendar event synchronization.
 */
interface DavCalendarRecordRepositoryInterface
{
    /**
     * Verifies whether the persisted calendar record is owned by the given user ID.
     */
    public function isCalendarOwnedByUser(int $calendarId, int $userId): bool;

    /**
     * Fetches an active owner-scoped calendar record row for outbound CalDAV push.
     *
     * @return array<string, mixed>|null
     */
    public function findOwnedCalendarRecord(int $calendarId, int $userId): ?array;

    /**
     * Persists updated CalDAV UID, ETag, and iCalendar sequence metadata on an owned event.
     */
    public function updateCalendarSyncMetadata(
        int $calendarId,
        int $userId,
        string $uid,
        string $etag,
        int $sequence,
    ): void;

    /**
     * Finds the first matching active calendar row owned by the user for any candidate UID in priority order.
     *
     * @param list<string> $lookupUids
     * @return array<string, mixed>|null
     */
    public function findExistingCalendarByUids(array $lookupUids, int $userId): ?array;

    /**
     * Updates an existing owner-scoped calendar record from inbound CalDAV resource fields.
     *
     * @param array<string, mixed> $data
     */
    public function updateCalendarFromRemote(int $calendarId, int $userId, array $data): void;

    /**
     * Inserts a new owner-scoped calendar record from inbound CalDAV resource fields.
     *
     * @param array<string, mixed> $data
     */
    public function insertCalendarFromRemote(int $userId, array $data): void;
}
