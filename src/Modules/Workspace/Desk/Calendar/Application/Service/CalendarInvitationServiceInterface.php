<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Calendar\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for dispatching calendar invitations and updating RSVP response statuses.
 *
 * @package App\Modules\Workspace\Desk\Calendar\Application\Service
 */
interface CalendarInvitationServiceInterface
{
    /**
     * Sends calendar invitation or cancellation emails to all attendees of an event.
     *
     * @param array<string, mixed> $record Calendar record data.
     * @param string               $action 'create', 'update', or 'cancel'.
     * @return int Number of invitations enqueued.
     */
    public function sendEventInvitations(array $record, string $action = 'create'): int;

    /**
     * Sends an iTIP METHOD:REPLY notification email to the organizer when an attendee RSVPs.
     *
     * @param array<string, mixed> $record        Calendar event record.
     * @param string               $attendeeEmail Responding attendee email.
     * @param string               $response      'accepted', 'declined', or 'tentative'.
     * @return bool True if enqueued.
     */
    public function sendOrganizerRsvpNotification(array $record, string $attendeeEmail, string $response): bool;

    /**
     * Updates an attendee's RSVP status in the database JSON column.
     *
     * @param int    $calendarId    Event ID.
     * @param string $attendeeEmail Attendee email.
     * @param string $newStatus     'accepted', 'declined', or 'tentative'.
     * @return bool True if updated successfully.
     */
    public function updateAttendeeStatus(int $calendarId, string $attendeeEmail, string $newStatus): bool;

    /**
     * Resolves organizer details from event record owner or fallback.
     *
     * @param array<string, mixed> $record Event data.
     * @return array{name: string, email: string}
     */
    public function resolveOrganizer(array $record): array;

    /**
     * Resolves event record by ID.
     *
     * @param int $calendarId Event ID.
     * @return array<string, mixed>|null Event row or null.
     */
    public function findCalendarRecord(int $calendarId): ?array;

    /**
     * Normalizes attendees data into a clean array.
     *
     * @param mixed $raw Raw attendees data from DB.
     * @return list<array{name: string, email: string, status: string}>
     */
    public function extractAttendees(mixed $raw): array;

    /**
     * Formats start and end dates into localized human-readable string.
     *
     * @param string $startDate ISO datetime string.
     * @param string $endDate   ISO datetime string.
     * @param bool   $isAllDay  Whether event is all-day.
     * @param string $lang      Language code ('pl' or 'en').
     * @return string Human-readable formatted range.
     */
    public function formatEventDate(
        string $startDate,
        string $endDate,
        bool $isAllDay,
        string $lang = 'pl'
    ): string;
}
