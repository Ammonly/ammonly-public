<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Infrastructure\Converter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;
use Sabre\VObject\Component\VEvent;

/**
 * Extracts and normalizes structured properties from RFC 5545 iCalendar VEVENT components.
 *
 * @package App\Modules\Workspace\Desk\Dav\Infrastructure\Converter
 */
final readonly class ICalendarPropertyExtractor
{
    private const string ONE_HOUR_OFFSET = '+1 hour';

    /**
     * Extracts dates and all day indicator from VEVENT.
     *
     * @param VEvent $event Source VEVENT.
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable, 2: int} [start, end, isAllDay]
     */
    public function extractEventDates(VEvent $event): array
    {
        $startProp = $event->DTSTART ?? null;
        $endProp = $event->DTEND ?? null;

        $isAllDay = 0;
        if ($startProp !== null && isset($startProp['VALUE']) && strtoupper((string) $startProp['VALUE']) === 'DATE') {
            $isAllDay = 1;
        }

        $dtStart = $startProp?->getDateTime() ?? new DateTimeImmutable('now');
        $dtEnd = $endProp?->getDateTime() ?? $dtStart->modify(self::ONE_HOUR_OFFSET);

        return [
            DateTimeImmutable::createFromInterface($dtStart),
            DateTimeImmutable::createFromInterface($dtEnd),
            $isAllDay,
        ];
    }

    /**
     * Extracts meeting URL from URL or X-CONFERENCE-URL property.
     */
    public function extractMeetingUrl(VEvent $event): string
    {
        if (isset($event->URL)) {
            return (string) $event->URL;
        }
        $conf = $event->select('X-CONFERENCE-URL')[0] ?? null;
        return $conf !== null ? (string) $conf : '';
    }

    /**
     * Extracts reminder minutes from VALARM component.
     */
    public function extractReminderMinutes(VEvent $event): int
    {
        if (!isset($event->VALARM)) {
            return 15;
        }
        $alarm = $event->VALARM;
        $trigger = isset($alarm->TRIGGER) ? (string) $alarm->TRIGGER : '';
        if (preg_match('/-?P(?:T(?:(\d+)H)?(?:(\d+)M)?)?/i', $trigger, $matches)) {
            $hours = (int) ($matches[1] ?? 0);
            $mins = (int) ($matches[2] ?? 0);
            $total = ($hours * 60) + $mins;
            if ($total > 0) {
                return $total;
            }
        }
        return 15;
    }

    /**
     * Extracts CRM priority from RFC 5545 PRIORITY property.
     */
    public function extractPriority(VEvent $event): string
    {
        if (!isset($event->PRIORITY)) {
            return 'normal';
        }
        $val = (int) ((string) $event->PRIORITY);
        return match (true) {
            $val >= 1 && $val <= 4 => 'high',
            $val >= 6 => 'low',
            default => 'normal',
        };
    }

    /**
     * Extracts attendees list as JSON encoded string.
     */
    public function extractAttendeesJson(VEvent $event): string
    {
        $attendeesList = [];
        if (isset($event->ATTENDEE)) {
            foreach ($event->ATTENDEE as $att) {
                $email = str_ireplace('mailto:', '', (string) $att);
                $name = (string) ($att['CN'] ?? $email);
                $attendeesList[] = ['name' => $name, 'email' => $email];
            }
        }
        return (string) json_encode($attendeesList, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Maps RFC 5545 iCalendar status and optional X-AMMONLY-STATUS to CRM status.
     *
     * @param string $icsStatus RFC 5545 status (CONFIRMED, TENTATIVE, CANCELLED).
     * @param string $customStatus X-AMMONLY-STATUS property value if present.
     * @param string $startDateStr Event start date string.
     * @param string $endDateStr Event end date string.
     * @return string Valid CRM calendar status.
     */
    public function mapIcsToStatus(
        string $icsStatus,
        string $customStatus,
        string $startDateStr,
        string $endDateStr
    ): string {
        $allowedStatuses = ['planned', 'in_progress', 'overdue', 'completed', 'cancelled', 'postponed'];
        $cleanCustom = strtolower(trim($customStatus));
        if (in_array($cleanCustom, $allowedStatuses, true)) {
            return $cleanCustom;
        }

        if ($icsStatus === 'CANCELLED') {
            return 'cancelled';
        }

        return $this->resolveStatusByDates($startDateStr, $endDateStr);
    }

    /**
     * Resolves status based on chronological comparison with start and end dates.
     *
     * @param string $startDateStr Event start date string.
     * @param string $endDateStr Event end date string.
     * @return string Inferred status.
     */
    public function resolveStatusByDates(string $startDateStr, string $endDateStr): string
    {
        $now = time();
        $startTs = strtotime($startDateStr) ?: $now;
        $endTs = strtotime($endDateStr) ?: ($startTs + 3600);

        if ($now < $startTs) {
            return 'planned';
        }

        return ($now < $endTs) ? 'in_progress' : 'overdue';
    }
}
