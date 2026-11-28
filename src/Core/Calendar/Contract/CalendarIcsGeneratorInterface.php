<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Calendar\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Universal iCalendar (.ics) Generator Contract complying with RFC 5545 and RFC 6047 (iTIP).
 *
 * @package App\Core\Calendar\Contract
 */
interface CalendarIcsGeneratorInterface
{
    /**
     * Generates an iTIP METHOD:REQUEST iCalendar invitation for an event.
     *
     * @param array<string, mixed> $record Event attributes.
     * @param list<array{name?: string, email: string, status?: string}> $attendees List of attendees.
     * @param array{name?: string, email: string} $organizer Organizer details.
     * @param string|null $targetEmail Specific attendee receiving the invite.
     * @return string Serialized VCALENDAR payload string.
     */
    public function generateRequest(
        array $record,
        array $attendees,
        array $organizer,
        ?string $targetEmail = null
    ): string;

    /**
     * Generates an iTIP METHOD:CANCEL cancellation payload for an event.
     *
     * @param array<string, mixed> $record Event attributes.
     * @param list<array{name?: string, email: string, status?: string}> $attendees List of attendees.
     * @param array{name?: string, email: string} $organizer Organizer details.
     * @return string Serialized VCALENDAR cancellation payload string.
     */
    public function generateCancel(
        array $record,
        array $attendees,
        array $organizer
    ): string;
}
