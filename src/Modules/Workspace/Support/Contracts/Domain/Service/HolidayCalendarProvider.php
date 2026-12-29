<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Support\Contracts\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;

/**
 * Provides statutory public holiday calendars for SLA business-hours calculations using
 * declarative holiday rules (`config/engine/sla_schedules.php` or runtime overrides) and
 * the pure Gregorian Easter mathematical computus.
 *
 * @package App\Modules\Workspace\Support\Contracts\Domain\Service
 */
final readonly class HolidayCalendarProvider
{
    private const string DEFAULT_CALENDAR_CODE = 'COMMON';

    /** @var array<string, mixed> */
    private array $holidayCalendars;
    private string $defaultCountryCode;

    /**
     * @param array<string, mixed>|null $holidayCalendars Optional runtime calendar definitions.
     * @param string|null               $defaultCountryCode Optional default country code.
     */
    public function __construct(?array $holidayCalendars = null, ?string $defaultCountryCode = null)
    {
        $bootstrap = self::loadBootstrapConfig();
        $baseCalendars = is_array($bootstrap['holiday_calendars'] ?? null) ? $bootstrap['holiday_calendars'] : [];
        $this->holidayCalendars = $holidayCalendars !== null
            ? array_replace_recursive($baseCalendars, $holidayCalendars)
            : $baseCalendars;
        $fallbackCountry = isset($bootstrap['default_holiday_country'])
            && is_string($bootstrap['default_holiday_country'])
            ? $bootstrap['default_holiday_country']
            : self::DEFAULT_CALENDAR_CODE;
        $this->defaultCountryCode = $defaultCountryCode !== null && trim($defaultCountryCode) !== ''
            ? strtoupper(trim($defaultCountryCode))
            : strtoupper(trim($fallbackCountry));
    }

    /**
     * Checks whether a given date falls on a public holiday for the specified calendar code.
     *
     * @param DateTimeImmutable  $date         Date to inspect.
     * @param string|null        $calendarCode Calendar identifier (e.g. `PL`, `EU`, `NONE`).
     * @param array<int, string> $customDates  Optional list of `Y-m-d` custom non-working dates.
     */
    public function isHoliday(
        DateTimeImmutable $date,
        ?string $calendarCode = null,
        array $customDates = [],
    ): bool {
        $ymd = $date->format('Y-m-d');
        if (in_array($ymd, $customDates, true)) {
            return true;
        }

        $effectiveCode = $calendarCode !== null ? strtoupper(trim($calendarCode)) : $this->defaultCountryCode;
        if ($effectiveCode === 'NONE' || $effectiveCode === '') {
            return false;
        }

        $holidays = $this->getHolidaysForYear((int) $date->format('Y'), $effectiveCode);

        return isset($holidays[$ymd]);
    }

    /**
     * Returns an associative map (`Y-m-d => Holiday Name`) of holidays for a given year.
     *
     * @return array<string, string>
     */
    public function getHolidaysForYear(int $year, ?string $calendarCode = null): array
    {
        $normalized = $calendarCode !== null ? strtoupper(trim($calendarCode)) : $this->defaultCountryCode;
        if ($normalized === 'NONE' || $normalized === '') {
            return [];
        }

        $definition = $this->resolveCalendarDefinition($normalized);
        if ($definition === []) {
            return [];
        }

        return $this->buildYearHolidaysFromDefinition($year, $definition);
    }

    /**
     * @param array<string, mixed> $definition
     * @return array<string, string>
     */
    private function buildYearHolidaysFromDefinition(int $year, array $definition): array
    {
        $holidays = $this->collectFixedAndConditionalHolidays($year, $definition);
        $easter = $this->computeEasterSunday($year);
        $offsets = is_array($definition['easter_offsets'] ?? null) ? $definition['easter_offsets'] : [];
        foreach ($offsets as $offsetDays => $label) {
            if (is_numeric($offsetDays) && is_scalar($label)) {
                $days = (int) $offsetDays;
                $target = $days === 0 ? $easter : $easter->modify(sprintf('%+d days', $days));
                $holidays[$target->format('Y-m-d')] = (string) $label;
            }
        }

        return $holidays;
    }

    /**
     * @param array<string, mixed> $definition
     * @return array<string, string>
     */
    private function collectFixedAndConditionalHolidays(int $year, array $definition): array
    {
        $holidays = [];
        $fixed = is_array($definition['fixed'] ?? null) ? $definition['fixed'] : [];
        foreach ($fixed as $mmDd => $label) {
            if (is_string($mmDd) && is_scalar($label)) {
                $holidays[sprintf('%04d-%s', $year, $mmDd)] = (string) $label;
            }
        }
        $conditionals = is_array($definition['conditional_from_year'] ?? null)
            ? $definition['conditional_from_year']
            : [];
        foreach ($conditionals as $rule) {
            if (is_array($rule) && $year >= (int) ($rule['from_year'] ?? 0) && !empty($rule['mm_dd'])) {
                $holidays[sprintf('%04d-%s', $year, (string) $rule['mm_dd'])] = (string) ($rule['name'] ?? 'Holiday');
            }
        }

        return $holidays;
    }

    /**
     * Calculates Easter Sunday for a given Gregorian year using the Anonymous Gregorian algorithm.
     */
    public function computeEasterSunday(int $year): DateTimeImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return new DateTimeImmutable(sprintf('%04d-%02d-%02d 00:00:00', $year, $month, $day));
    }

    /** @return array<string, mixed> */
    private function resolveCalendarDefinition(string $code): array
    {
        $current = $this->holidayCalendars[$code] ?? ($this->holidayCalendars[self::DEFAULT_CALENDAR_CODE] ?? null);
        if (!is_array($current)) {
            return [];
        }

        $parentKey = isset($current['inherits']) && is_string($current['inherits']) ? $current['inherits'] : '';
        $parent = ($parentKey !== '' && isset($this->holidayCalendars[$parentKey])
            && is_array($this->holidayCalendars[$parentKey]))
            ? $this->holidayCalendars[$parentKey]
            : [];

        return [
            'fixed' => array_replace(
                is_array($parent['fixed'] ?? null) ? $parent['fixed'] : [],
                is_array($current['fixed'] ?? null) ? $current['fixed'] : []
            ),
            'easter_offsets' => array_replace(
                is_array($parent['easter_offsets'] ?? null) ? $parent['easter_offsets'] : [],
                is_array($current['easter_offsets'] ?? null) ? $current['easter_offsets'] : []
            ),
            'conditional_from_year' => array_merge(
                is_array($parent['conditional_from_year'] ?? null) ? $parent['conditional_from_year'] : [],
                is_array($current['conditional_from_year'] ?? null) ? $current['conditional_from_year'] : []
            ),
        ];
    }

    /** @return array<string, mixed> */
    private static function loadBootstrapConfig(): array
    {
        $file = dirname(__DIR__, 7) . '/config/engine/sla_schedules.php';
        $loaded = is_file($file) ? require $file : [];

        return is_array($loaded) ? $loaded : [];
    }
}
