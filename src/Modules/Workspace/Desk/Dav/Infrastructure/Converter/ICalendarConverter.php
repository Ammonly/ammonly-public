<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Infrastructure\Converter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Reader;

/**
 * iCalendar RFC 5545 Domain Model Converter.
 *
 * Bi-directionally maps CRM calendar records to standard iCalendar (.ics) VEVENT components.
 * Delegates VEVENT property extraction to ICalendarPropertyExtractor.
 *
 * @package App\Modules\Workspace\Desk\Dav\Infrastructure\Converter
 */
final class ICalendarConverter
{
    private const string PRODID = '-//Ammonly//Ammonly CRM Groupware 1.0//EN';
    private const string DEFAULT_TIMEZONE = 'UTC';
    private const string ONE_HOUR_OFFSET = '+1 hour';
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';
    private const string DEFAULT_SUMMARY = 'Untitled Event';

    private ICalendarPropertyExtractor $propertyExtractor;

    /**
     * ICalendarConverter constructor.
     *
     * @param ICalendarPropertyExtractor|null $propertyExtractor Optional extractor helper.
     */
    public function __construct(?ICalendarPropertyExtractor $propertyExtractor = null)
    {
        $this->propertyExtractor = $propertyExtractor ?? new ICalendarPropertyExtractor();
    }

    /**
     * Converts an Ammonly CRM calendar database record into an RFC 5545 iCalendar string.
     *
     * @param array<string, mixed> $record Calendar record database attributes.
     * @return string Serialized VCALENDAR (.ics) content.
     */
    public function toIcs(array $record): string
    {
        $vcal = new VCalendar([
            'PRODID' => self::PRODID,
            'VERSION' => '2.0',
            'CALSCALE' => 'GREGORIAN',
        ]);

        $uid = (string) ($record['c_uid'] ?? '');
        if ($uid === '') {
            $uid = sprintf('%s@ammonly.local', bin2hex(random_bytes(16)));
        }

        $summary = (string) ($record['subject'] ?? self::DEFAULT_SUMMARY);
        $isOpaque = ((int) ($record['c_isopaque'] ?? 1)) === 1;
        $sequence = (int) ($record['sequence'] ?? 0);
        $rawStatus = (string) ($record['status'] ?? 'planned');
        $isAllDay = ((int) ($record['is_all_day'] ?? 0)) === 1;

        $tz = new DateTimeZone(self::DEFAULT_TIMEZONE);
        $dtStart = $this->parseDateTime((string) ($record['start_date'] ?? 'now'), $tz);
        $dtEnd = $this->parseDateTime((string) ($record['end_date'] ?? self::ONE_HOUR_OFFSET), $tz);

        /** @var VEvent $event */
        $event = $vcal->add('VEVENT', [
            'UID' => $uid,
            'SEQUENCE' => $sequence,
            'SUMMARY' => $summary,
            'TRANSP' => $isOpaque ? 'OPAQUE' : 'TRANSPARENT',
            'STATUS' => $this->mapStatusToIcs($rawStatus),
            'DTSTAMP' => new DateTimeImmutable('now', new DateTimeZone('UTC')),
        ]);

        $this->appendEventTiming($event, $dtStart, $dtEnd, $isAllDay);
        $this->appendEventDetails($event, $record, $summary);
        $this->appendAttendees($event, $record['attendees'] ?? null);
        $event->add('X-AMMONLY-STATUS', $rawStatus);

        return $vcal->serialize();
    }

    /**
     * Converts raw RFC 5545 iCalendar content into an Ammonly CRM record array.
     *
     * @param string $icsContent Raw iCalendar string.
     * @param string $defaultEtag Optional ETag to assign to the record.
     * @return array<string, mixed> Mapped calendar database columns.
     */
    public function toRecord(string $icsContent, string $defaultEtag = ''): array
    {
        $vcal = Reader::read($icsContent);
        if (!($vcal instanceof VCalendar)) {
            return [];
        }
        /** @var VEvent|null $event */
        $event = $vcal->VEVENT ?? null;
        if (!($event instanceof VEvent)) {
            return [];
        }

        $uid = (string) ($event->UID ?? '');
        $rawSummary = trim(strip_tags((string) ($event->SUMMARY ?? self::DEFAULT_SUMMARY)));
        $summary = $rawSummary !== '' ? $rawSummary : self::DEFAULT_SUMMARY;
        $description = \App\Core\Security\Sanitizer\HtmlSanitizerService::sanitize(
            (string) ($event->DESCRIPTION ?? '')
        );
        $location = trim(strip_tags((string) ($event->LOCATION ?? '')));
        $transp = strtoupper((string) ($event->TRANSP ?? 'OPAQUE'));
        $sequence = (int) ((string) ($event->SEQUENCE ?? '0'));

        [$dtStart, $dtEnd, $isAllDay] = $this->propertyExtractor->extractEventDates($event);
        $startDateStr = $dtStart->format(self::DATETIME_FORMAT);
        $endDateStr = $dtEnd->format(self::DATETIME_FORMAT);

        $rawMeetingUrl = trim($this->propertyExtractor->extractMeetingUrl($event));
        $meetingUrl = (bool) preg_match('/^https?:\/\//i', $rawMeetingUrl) ? $rawMeetingUrl : '';
        $reminderMinutes = $this->propertyExtractor->extractReminderMinutes($event);
        $priority = $this->propertyExtractor->extractPriority($event);
        $eventType = isset($event->CATEGORIES) ? strtolower((string) $event->CATEGORIES) : 'meeting';

        $customStatus = (string) ($event->select('X-AMMONLY-STATUS')[0] ?? '');
        $icsStatus = strtoupper((string) ($event->STATUS ?? 'CONFIRMED'));
        $status = $this->propertyExtractor->mapIcsToStatus($icsStatus, $customStatus, $startDateStr, $endDateStr);

        return [
            'c_uid' => $uid,
            'c_etag' => $defaultEtag,
            'sequence' => $sequence,
            'c_isopaque' => ($transp === 'TRANSPARENT') ? 0 : 1,
            'is_all_day' => $isAllDay,
            'subject' => $summary,
            'status' => $status,
            'event_type' => $eventType,
            'priority' => $priority,
            'meeting_url' => $meetingUrl,
            'reminder_minutes' => $reminderMinutes,
            'description' => $description,
            'location' => $location,
            'start_date' => $startDateStr,
            'end_date' => $endDateStr,
            'attendees' => $this->propertyExtractor->extractAttendeesJson($event),
        ];
    }

    /**
     * Appends DTSTART and DTEND taking all-day into consideration.
     *
     * @param VEvent $event Target VEVENT.
     * @param DateTimeImmutable $dtStart Event start.
     * @param DateTimeImmutable $dtEnd Event end.
     * @param bool $isAllDay All day event flag.
     */
    private function appendEventTiming(
        VEvent $event,
        DateTimeImmutable $dtStart,
        DateTimeImmutable $dtEnd,
        bool $isAllDay
    ): void {
        if ($isAllDay) {
            $event->add('DTSTART', $dtStart->format('Ymd'), ['VALUE' => 'DATE']);
            $event->add('DTEND', $dtEnd->format('Ymd'), ['VALUE' => 'DATE']);
            return;
        }

        $event->add('DTSTART', $dtStart);
        $event->add('DTEND', $dtEnd);
    }

    /**
     * Appends description, location, meeting URL, priority, alarm, and categories.
     *
     * @param VEvent $event Target VEVENT.
     * @param array<string, mixed> $record Source calendar record.
     * @param string $summary Event subject.
     */
    private function appendEventDetails(VEvent $event, array $record, string $summary): void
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
            $event->add('X-CONFERENCE-URL', $meetingUrl);
        }

        $reminderMinutes = (int) ($record['reminder_minutes'] ?? 0);
        if ($reminderMinutes > 0) {
            $event->add('VALARM', [
                'ACTION' => 'DISPLAY',
                'TRIGGER' => sprintf('-PT%dM', $reminderMinutes),
                'DESCRIPTION' => $summary,
            ]);
        }

        $priority = (string) ($record['priority'] ?? 'normal');
        $event->add('PRIORITY', match (strtolower($priority)) {
            'high' => 1,
            'low' => 9,
            default => 5,
        });

        $eventType = (string) ($record['event_type'] ?? 'meeting');
        $event->add('CATEGORIES', strtoupper($eventType));
    }

    /**
     * Appends attendee components to the VEVENT from JSON or array metadata.
     *
     * @param VEvent $event Sabre VObject VEVENT component.
     * @param mixed $rawAttendees JSON string or array of attendees.
     * @return void
     */
    private function appendAttendees(VEvent $event, mixed $rawAttendees): void
    {
        if (is_string($rawAttendees) && trim($rawAttendees) !== '') {
            $rawAttendees = json_decode($rawAttendees, true);
        }
        if (!is_array($rawAttendees)) {
            return;
        }

        foreach ($rawAttendees as $att) {
            $email = $att['email'] ?? '';
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $cn = $att['name'] ?? $email;
            $event->add('ATTENDEE', 'mailto:' . $email, ['CN' => $cn, 'PARTSTAT' => 'ACCEPTED']);
        }
    }

    /**
     * Maps local CRM status to RFC 5545 iCalendar STATUS.
     *
     * In RFC 5545 VEVENT STATUS property allows only: TENTATIVE, CONFIRMED, CANCELLED.
     *
     * @param string $status Local CRM calendar status.
     * @return string Standard iCalendar status string.
     */
    private function mapStatusToIcs(string $status): string
    {
        return match (strtolower($status)) {
            'cancelled', 'postponed' => 'CANCELLED',
            default => 'CONFIRMED',
        };
    }

    /**
     * Parses a date string safely into DateTimeImmutable.
     *
     * @param string $dateStr Date string representation.
     * @param DateTimeZone $timezone Target timezone.
     * @return DateTimeImmutable Parsed datetime object.
     */
    private function parseDateTime(string $dateStr, DateTimeZone $timezone): DateTimeImmutable
    {
        try {
            return new DateTimeImmutable($dateStr, $timezone);
        } catch (Exception) {
            return new DateTimeImmutable('now', $timezone);
        }
    }
}
