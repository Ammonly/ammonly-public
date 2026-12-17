<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;
use DateTimeZone;

/**
 * Computes compact, structured date/time descriptors for 360° Timeline cards
 * (e.g. "Today from 08:00 to 13:45", "Yesterday, 16:20", "20 Dec, 14:00–15:30")
 * while keeping source code strictly locale-neutral.
 */
final readonly class RelativeTimelineDateFormatter
{
    private const string ISO_MIN_FMT = 'Y-m-d H:i';
    /**
     * @return array{
     *     kind: string,
     *     day: string,
     *     month_idx: int,
     *     year: string,
     *     time_start: string,
     *     time_end: string,
     *     end_day: string,
     *     end_month_idx: int,
     *     end_year: string,
     *     iso_tooltip: string,
     *     is_overdue: bool
     * }
     */
    public function describe(
        string $startRaw,
        string $endRaw = '',
        bool $isAllDay = false,
        ?string $referenceNow = null,
        bool $checkOverdue = false,
    ): array {
        $utc = new DateTimeZone('UTC');
        $now = $this->parseDateTime($referenceNow ?? 'now', $utc) ?? new DateTimeImmutable('now', $utc);
        $start = $this->parseDateTime($startRaw, $utc);
        if ($start === null) {
            return $this->emptyDescriptor($startRaw);
        }
        $end = $endRaw !== '' ? $this->parseDateTime($endRaw, $utc) : null;
        if ($end !== null && $end <= $start) {
            $end = null;
        }

        $startYmd = $start->format('Y-m-d');
        $endYmd = $end !== null ? $end->format('Y-m-d') : $startYmd;
        $todayYmd = $now->format('Y-m-d');
        $yesterdayYmd = $now->modify('-1 day')->format('Y-m-d');
        $tomorrowYmd = $now->modify('+1 day')->format('Y-m-d');
        $sameDay = $startYmd === $endYmd;
        $hasRange = $end !== null && !$isAllDay && ($start->format('H:i') !== $end->format('H:i') || !$sameDay);
        $compareTarget = $end ?? $start;
        $isOverdue = $checkOverdue && $compareTarget < $now;

        $kind = $this->resolveKind(
            [
                'start'     => $startYmd,
                'today'     => $todayYmd,
                'yesterday' => $yesterdayYmd,
                'tomorrow'  => $tomorrowYmd,
            ],
            $start->format('Y') === $now->format('Y'),
            $sameDay,
            $hasRange,
            $isAllDay
        );

        return [
            'kind'          => $kind,
            'day'           => $start->format('j'),
            'month_idx'     => (int) $start->format('n'),
            'year'          => $start->format('Y'),
            'time_start'    => $start->format('H:i'),
            'time_end'      => $end !== null ? $end->format('H:i') : '',
            'end_day'       => $end !== null ? $end->format('j') : '',
            'end_month_idx' => $end !== null ? (int) $end->format('n') : 0,
            'end_year'      => $end !== null ? $end->format('Y') : '',
            'iso_tooltip'   => $this->buildIsoTooltip($start, $end, $sameDay),
            'is_overdue'    => $isOverdue,
        ];
    }

    /**
     * @param array{start: string, today: string, yesterday: string, tomorrow: string} $dates
     */
    private function resolveKind(
        array $dates,
        bool $sameYear,
        bool $sameDay,
        bool $hasRange,
        bool $isAllDay,
    ): string {
        if (!$sameDay) {
            return $sameYear ? 'multi_day_same_year' : 'multi_day_other_year';
        }
        $defaultScope = $sameYear ? 'same_year' : 'other_year';
        $scope = match ($dates['start']) {
            $dates['today']     => 'today',
            $dates['tomorrow']  => 'tomorrow',
            $dates['yesterday'] => 'yesterday',
            default             => $defaultScope,
        };
        if ($isAllDay) {
            return $scope . '_all_day';
        }

        return $scope . ($hasRange ? '_range' : '_time');
    }

    private function buildIsoTooltip(DateTimeImmutable $start, ?DateTimeImmutable $end, bool $sameDay): string
    {
        if ($end === null) {
            return $start->format(self::ISO_MIN_FMT);
        }

        return $sameDay
            ? ($start->format(self::ISO_MIN_FMT) . ' – ' . $end->format('H:i'))
            : ($start->format(self::ISO_MIN_FMT) . ' – ' . $end->format(self::ISO_MIN_FMT));
    }

    private function parseDateTime(string $raw, DateTimeZone $utc): ?DateTimeImmutable
    {
        $clean = trim($raw);
        if ($clean === '') {
            return null;
        }
        $hasTz = preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/i', $clean) === 1;
        $ts = strtotime($hasTz ? $clean : ($clean . ' UTC'));

        return $ts !== false ? (new DateTimeImmutable('@' . $ts))->setTimezone($utc) : null;
    }

    /**
     * @return array{
     *     kind: string, day: string, month_idx: int, year: string, time_start: string,
     *     time_end: string, end_day: string, end_month_idx: int, end_year: string,
     *     iso_tooltip: string, is_overdue: bool
     * }
     */
    private function emptyDescriptor(string $fallback): array
    {
        return [
            'kind'          => 'raw',
            'day'           => '',
            'month_idx'     => 0,
            'year'          => '',
            'time_start'    => substr(trim($fallback), 0, 16),
            'time_end'      => '',
            'end_day'       => '',
            'end_month_idx' => 0,
            'end_year'      => '',
            'iso_tooltip'   => substr(trim($fallback), 0, 16),
            'is_overdue'    => false,
        ];
    }
}
