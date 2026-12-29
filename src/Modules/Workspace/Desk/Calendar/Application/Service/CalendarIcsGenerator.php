<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Calendar\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Calendar\Contract\CalendarIcsGeneratorInterface;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;

/**
 * Generates RFC 5545 and RFC 6047 (iTIP) iCalendar (.ics) payloads for event invitations.
 *
 * Produces METHOD:REQUEST, METHOD:REPLY, and METHOD:CANCEL iCalendar documents compatible with
 * Google Calendar, Microsoft Outlook, Apple Mail, and standard CalDAV/iTIP servers.
 *
 * @package App\Modules\Workspace\Desk\Calendar\Application\Service
 */
final readonly class CalendarIcsGenerator implements CalendarIcsGeneratorInterface
{
    private const string PRODID = '-//Ammonly//Ammonly Calendar 1.0//EN';
    private const string DEFAULT_TIMEZONE = 'UTC';
    private const string DEFAULT_UID_HOST = 'calendar.invalid';
    private const string MAILTO_PREFIX = 'mailto:';
    private const string METHOD_REQUEST = 'REQUEST';
    private const string METHOD_REPLY = 'REPLY';
    private const string METHOD_CANCEL = 'CANCEL';
    private const string STATUS_CONFIRMED = 'CONFIRMED';
    private const string STATUS_CANCELLED = 'CANCELLED';

    public function __construct(
        private ?TrustedDomainService $trustedDomainService = null
    ) {
    }
    private const string PARTSTAT_NEEDS_ACTION = 'NEEDS-ACTION';
    private const string PARTSTAT_ACCEPTED = 'ACCEPTED';
    private const string PARTSTAT_DECLINED = 'DECLINED';
    private const string PARTSTAT_TENTATIVE = 'TENTATIVE';

    /**
     * Generates an iTIP METHOD:REQUEST iCalendar invitation for an event.
     *
     * @param array<string, mixed>                     $record         Event attributes.
     * @param list<array{name?: string, email: string, status?: string}> $attendees List of attendees.
     * @param array{name?: string, email: string}      $organizer      Organizer details.
     * @param string|null                              $targetEmail    Specific attendee receiving the invite.
     * @return string Serialized VCALENDAR payload.
     */
    public function generateRequest(
        array $record,
        array $attendees,
        array $organizer,
        ?string $targetEmail = null
    ): string {
        $vcal = $this->createBaseCalendar(self::METHOD_REQUEST);
        $this->appendTimezone($vcal, self::DEFAULT_TIMEZONE);

        $event = $this->createEventComponent($vcal, $record, self::STATUS_CONFIRMED);
        $this->appendOrganizer($event, $organizer);
        $this->appendRequestAttendees($event, $attendees, $organizer, $targetEmail);
        $this->appendDetails($event, $record);

        return $vcal->serialize();
    }

    /**
     * Generates an iTIP METHOD:CANCEL iCalendar notification for a cancelled event.
     *
     * @param array<string, mixed>                     $record    Event attributes.
     * @param list<array{name?: string, email: string, status?: string}> $attendees List of attendees.
     * @param array{name?: string, email: string}      $organizer Organizer details.
     * @return string Serialized VCALENDAR payload.
     */
    public function generateCancel(
        array $record,
        array $attendees,
        array $organizer
    ): string {
        $vcal = $this->createBaseCalendar(self::METHOD_CANCEL);
        $this->appendTimezone($vcal, self::DEFAULT_TIMEZONE);

        $event = $this->createEventComponent($vcal, $record, self::STATUS_CANCELLED);
        $this->appendOrganizer($event, $organizer);
        $this->appendRequestAttendees($event, $attendees, $organizer, null);
        $this->appendDetails($event, $record);

        return $vcal->serialize();
    }

    /**
     * Generates an iTIP METHOD:REPLY iCalendar response sent to the organizer.
     *
     * @param array<string, mixed>                $record        Event attributes.
     * @param array{name?: string, email: string} $organizer     Organizer details.
     * @param string                              $attendeeEmail Responding attendee email.
     * @param string                              $attendeeName  Responding attendee display name.
     * @param string                              $partStat      ACCEPTED, DECLINED, or TENTATIVE.
     * @return string Serialized VCALENDAR payload.
     */
    public function generateReply(
        array $record,
        array $organizer,
        string $attendeeEmail,
        string $attendeeName,
        string $partStat
    ): string {
        $vcal = $this->createBaseCalendar(self::METHOD_REPLY);
        $this->appendTimezone($vcal, self::DEFAULT_TIMEZONE);

        $normalizedPartStat = match (strtoupper($partStat)) {
            'DECLINED', 'NO', 'DECLINE' => self::PARTSTAT_DECLINED,
            'TENTATIVE', 'MAYBE' => self::PARTSTAT_TENTATIVE,
            default => self::PARTSTAT_ACCEPTED,
        };

        $event = $this->createEventComponent($vcal, $record, self::STATUS_CONFIRMED);
        $this->appendOrganizer($event, $organizer);

        $displayName = $attendeeName !== '' ? $attendeeName : $attendeeEmail;
        $event->add('ATTENDEE', self::MAILTO_PREFIX . $attendeeEmail, [
            'CUTYPE'   => 'INDIVIDUAL',
            'ROLE'     => 'REQ-PARTICIPANT',
            'PARTSTAT' => $normalizedPartStat,
            'CN'       => $displayName,
        ]);

        return $vcal->serialize();
    }

    /**
     * Initializes base VCalendar component with required header properties.
     */
    private function createBaseCalendar(string $method): VCalendar
    {
        return new VCalendar([
            'PRODID'   => self::PRODID,
            'VERSION'  => '2.0',
            'CALSCALE' => 'GREGORIAN',
            'METHOD'   => $method,
        ]);
    }

    /**
     * Appends standard European timezone definition to the calendar.
     */
    private function appendTimezone(VCalendar $vcal, string $tzid): void
    {
        $vtz = $vcal->add('VTIMEZONE', [
            'TZID'            => $tzid,
            'X-LIC-LOCATION'  => $tzid,
        ]);
        assert($vtz instanceof Component);

        $vtz->add('DAYLIGHT', [
            'TZOFFSETFROM' => '+0100',
            'TZOFFSETTO'   => '+0200',
            'TZNAME'       => 'CEST',
            'DTSTART'      => '19700329T020000',
            'RRULE'        => 'FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU',
        ]);

        $vtz->add('STANDARD', [
            'TZOFFSETFROM' => '+0200',
            'TZOFFSETTO'   => '+0100',
            'TZNAME'       => 'CET',
            'DTSTART'      => '19701025T030000',
            'RRULE'        => 'FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU',
        ]);
    }

    /**
     * Creates and populates core VEVENT component.
     *
     * @param VCalendar            $vcal   Parent calendar.
     * @param array<string, mixed> $record Event data.
     * @param string               $status Event status (CONFIRMED or CANCELLED).
     * @return VEvent Populated VEVENT component.
     */
    private function createEventComponent(VCalendar $vcal, array $record, string $status): VEvent
    {
        $uid = (string) ($record['c_uid'] ?? '');
        if ($uid === '') {
            $recordId = (int) ($record['id'] ?? 0);
            $uid = sprintf('cal-event-%d-%s@%s', $recordId, bin2hex(random_bytes(8)), $this->resolveUidHost());
        }

        $summary = (string) ($record['subject'] ?? 'Calendar Event');
        $sequence = (int) ($record['sequence'] ?? 0);
        $isAllDay = ((int) ($record['is_all_day'] ?? 0)) === 1;

        $tz = new DateTimeZone(self::DEFAULT_TIMEZONE);
        $startStr = (string) ($record['start_date'] ?? 'now');
        $endStr = (string) ($record['end_date'] ?? '+1 hour');

        $dtStart = $this->parseDate($startStr, $tz);
        $dtEnd = $this->parseDate($endStr, $tz);

        /** @var VEvent $event */
        $event = $vcal->add('VEVENT', [
            'UID'      => $uid,
            'SEQUENCE' => $sequence,
            'SUMMARY'  => $summary,
            'STATUS'   => $status,
            'TRANSP'   => ((int) ($record['c_isopaque'] ?? 1)) === 1 ? 'OPAQUE' : 'TRANSPARENT',
            'DTSTAMP'  => new DateTimeImmutable('now', new DateTimeZone('UTC')),
        ]);

        if ($isAllDay) {
            $event->add('DTSTART', $dtStart->format('Ymd'), ['VALUE' => 'DATE']);
            $event->add('DTEND', $dtEnd->format('Ymd'), ['VALUE' => 'DATE']);
        } else {
            $event->add('DTSTART', $dtStart);
            $event->add('DTEND', $dtEnd);
        }

        return $event;
    }

    /**
     * Appends ORGANIZER property to VEVENT.
     *
     * @param VEvent                              $event     Target event.
     * @param array{name?: string, email: string} $organizer Organizer attributes.
     */
    private function appendOrganizer(VEvent $event, array $organizer): void
    {
        $orgEmail = trim($organizer['email'] ?? '');
        if ($orgEmail === '') {
            return;
        }

        $orgName = trim($organizer['name'] ?? $orgEmail);
        $event->add('ORGANIZER', self::MAILTO_PREFIX . $orgEmail, [
            'CN' => $orgName,
        ]);
    }

    /**
     * Appends attendee components with RSVP and role flags.
     *
     * @param VEvent                                                   $event       Target event.
     * @param list<array{name?: string, email: string, status?: string}> $attendees   Attendees.
     * @param array{name?: string, email: string}                      $organizer   Organizer.
     * @param string|null                                              $targetEmail Target recipient email.
     */
    private function appendRequestAttendees(
        VEvent $event,
        array $attendees,
        array $organizer,
        ?string $targetEmail
    ): void {
        $orgEmail = strtolower(trim($organizer['email'] ?? ''));

        foreach ($attendees as $att) {
            $email = trim($att['email'] ?? '');
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            $name = trim($att['name'] ?? $email);
            $rawStatus = strtoupper(trim((string) ($att['status'] ?? self::PARTSTAT_NEEDS_ACTION)));
            $isTarget = $targetEmail !== null && strtolower($email) === strtolower($targetEmail);

            $partStat = match ($rawStatus) {
                'ACCEPTED' => self::PARTSTAT_ACCEPTED,
                'DECLINED' => self::PARTSTAT_DECLINED,
                'TENTATIVE' => self::PARTSTAT_TENTATIVE,
                default => self::PARTSTAT_NEEDS_ACTION,
            };

            $params = [
                'CUTYPE'   => 'INDIVIDUAL',
                'ROLE'     => 'REQ-PARTICIPANT',
                'PARTSTAT' => $partStat,
                'RSVP'     => ($isTarget || $partStat === self::PARTSTAT_NEEDS_ACTION) ? 'TRUE' : 'FALSE',
                'CN'       => $name,
            ];

            if ($orgEmail !== '' && strtolower($email) === $orgEmail) {
                $params['ROLE'] = 'CHAIR';
                $params['PARTSTAT'] = self::PARTSTAT_ACCEPTED;
                $params['RSVP'] = 'FALSE';
            }

            $event->add('ATTENDEE', self::MAILTO_PREFIX . $email, $params);
        }
    }

    /**
     * Appends additional metadata (description, location, meeting URL, priority, alarms).
     *
     * @param VEvent               $event  Target event.
     * @param array<string, mixed> $record Calendar record.
     */
    private function appendDetails(VEvent $event, array $record): void
    {
        $description = (string) ($record['description'] ?? '');
        if ($description !== '') {
            $event->add('DESCRIPTION', $description);
        }

        $location = (string) ($record['location'] ?? '');
        if ($location !== '') {
            $event->add('LOCATION', $location);
        }

        $meetingUrl = (string) ($record['meeting_url'] ?? '');
        if ($meetingUrl !== '') {
            $event->add('URL', $meetingUrl);
            $event->add('X-GOOGLE-CONFERENCE', $meetingUrl);
            $event->add('X-CONFERENCE-URL', $meetingUrl);
        }

        $reminderMinutes = (int) ($record['reminder_minutes'] ?? 0);
        if ($reminderMinutes > 0) {
            $event->add('VALARM', [
                'ACTION'      => 'DISPLAY',
                'TRIGGER'     => sprintf('-PT%dM', $reminderMinutes),
                'DESCRIPTION' => (string) ($record['subject'] ?? 'Event Reminder'),
            ]);
        }
    }

    /**
     * Safely parses date string into DateTimeImmutable with given timezone.
     */
    private function parseDate(string $dateStr, DateTimeZone $tz): DateTimeImmutable
    {
        try {
            return new DateTimeImmutable($dateStr, $tz);
        } catch (Exception) {
            return new DateTimeImmutable('now', $tz);
        }
    }

    private function resolveUidHost(): string
    {
        $domains = ($this->trustedDomainService ?? new TrustedDomainService())->getAllowedDomains();
        foreach ($domains as $domain) {
            $clean = trim($domain);
            if ($clean !== '' && !str_starts_with($clean, '*.')) {
                return $clean;
            }
        }

        return self::DEFAULT_UID_HOST;
    }
}
