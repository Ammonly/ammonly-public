<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Value object resolving honest Mon-Fri configured-timezone same-day shipping cut-off telemetry.
 */
final readonly class StorefrontShippingCutoffPolicy
{
    private const string DEFAULT_TIMEZONE = 'Europe/Warsaw';

    /**
     * @return array{
     *     cutoff_hour: int,
     *     timezone: string,
     *     same_day_eligible: bool,
     *     next_dispatch_day: string,
     *     remaining_hours: int,
     *     remaining_minutes: int
     * }
     */
    public static function resolve(
        int $cutoffHour,
        ?DateTimeImmutable $now = null,
        string $timezone = self::DEFAULT_TIMEZONE
    ): array {
        $hour = ($cutoffHour >= 6 && $cutoffHour <= 20) ? $cutoffHour : 14;
        $tz = self::resolveSafeTimezone($timezone);
        $current = ($now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz);
        $isoDay = (int) $current->format('N');
        $cutoffToday = $current->setTime($hour, 0, 0);

        if ($isoDay <= 5 && $current < $cutoffToday) {
            $diffSec = max(0, $cutoffToday->getTimestamp() - $current->getTimestamp());

            return [
                'cutoff_hour'       => $hour,
                'timezone'          => $tz->getName(),
                'same_day_eligible' => true,
                'next_dispatch_day' => 'today',
                'remaining_hours'   => intdiv($diffSec, 3600),
                'remaining_minutes' => intdiv($diffSec % 3600, 60),
            ];
        }

        return [
            'cutoff_hour'       => $hour,
            'timezone'          => $tz->getName(),
            'same_day_eligible' => false,
            'next_dispatch_day' => $isoDay >= 5 ? 'monday' : 'tomorrow',
            'remaining_hours'   => 0,
            'remaining_minutes' => 0,
        ];
    }

    private static function resolveSafeTimezone(string $timezone): DateTimeZone
    {
        $clean = trim($timezone);
        if ($clean === '') {
            return new DateTimeZone(self::DEFAULT_TIMEZONE);
        }

        try {
            return new DateTimeZone($clean);
        } catch (Exception) {
            return new DateTimeZone(self::DEFAULT_TIMEZONE);
        }
    }
}
