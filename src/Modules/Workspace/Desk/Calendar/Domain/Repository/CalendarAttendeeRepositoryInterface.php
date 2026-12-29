<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Calendar\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for active calendar event records, attendees, organizer contacts, and locales.
 *
 * @package App\Modules\Workspace\Desk\Calendar\Domain\Repository
 */
interface CalendarAttendeeRepositoryInterface
{
    /**
     * Resolves an active (`special_access = 1`) calendar event record by primary ID.
     *
     * @return array<string, mixed>|null
     */
    public function findActiveCalendarRecord(int $calendarId): ?array;

    /**
     * Resolves an active (`special_access = 1`) calendar event ID by CalDAV/iTIP UID.
     */
    public function findActiveEventIdByUid(string $uid): ?int;

    /**
     * Resolves the most recent active (`special_access = 1`) calendar event matching subject and attendee email.
     *
     * @return array<string, mixed>|null
     */
    public function findActiveEventBySubjectAndAttendee(string $subject, string $attendeeEmail): ?array;

    /**
     * Executes an atomic read-modify-write mutation on an active calendar record's attendees JSON column.
     *
     * The mutator receives the raw `attendees` JSON string (or null) and returns:
     * - `matched`: whether the target attendee exists on the event,
     * - `encoded`: new encoded JSON payload to persist, or null when no write is required.
     *
     * @param callable(?string): array{matched: bool, encoded: ?string} $mutator
     */
    public function updateAttendeesAtomically(int $calendarId, callable $mutator): bool;

    /**
     * Resolves a user's display name and email address by user ID.
     *
     * @return array{name: string, email: string}|null
     */
    public function findUserContactById(int $userId): ?array;

    /**
     * Resolves an attendee's preferred 2-letter locale code by email across contacts and user records.
     */
    public function findLocaleByEmail(string $email): ?string;
}
