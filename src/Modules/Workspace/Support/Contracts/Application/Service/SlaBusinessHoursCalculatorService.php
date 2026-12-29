<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Support\Contracts\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Modules\Workspace\Support\Contracts\Domain\Service\HolidayCalendarProvider;
use DateTimeImmutable;
use PDO;

/**
 * Calculates SLA target deadlines (`first_response_due`, `resolution_due`) and business-hours state
 * from `#8 settings_parameters` (`RuntimeSettingResolver`) with `config/engine/sla_schedules.php` fallback.
 *
 * @package App\Modules\Workspace\Support\Contracts\Application\Service
 */
final readonly class SlaBusinessHoursCalculatorService
{
    private HolidayCalendarProvider $holidayProvider;
    /** @var array<string, mixed> */
    private array $schedulesConfig;
    private string $defaultSchedule;
    private string $defaultCalendarCode;
    private int $atRiskThresholdSeconds;
    private int $maxScanDays;

    public function __construct(
        ?HolidayCalendarProvider $holidayProvider = null,
        private ?PDO $pdo = null,
        private ?string $tablePrefix = null,
    ) {
        $bootstrap = self::loadBootstrapConfig();
        $baseSchedules = is_array($bootstrap['schedules'] ?? null) ? $bootstrap['schedules'] : [];
        $runtimeSchedules = RuntimeSettingResolver::getJson('sla.schedules_json', $this->pdo, $this->tablePrefix);
        $this->schedulesConfig = $runtimeSchedules !== []
            ? array_replace_recursive($baseSchedules, $runtimeSchedules)
            : $baseSchedules;

        $this->defaultSchedule = RuntimeSettingResolver::getString(
            'sla.default_schedule',
            $this->pdo,
            $this->tablePrefix,
            (string) ($bootstrap['default_schedule'] ?? '')
        );
        $this->defaultCalendarCode = RuntimeSettingResolver::getString(
            'sla.default_holiday_country',
            $this->pdo,
            $this->tablePrefix,
            (string) ($bootstrap['default_holiday_country'] ?? '')
        );
        $this->atRiskThresholdSeconds = RuntimeSettingResolver::getInt(
            'sla_at_risk_threshold_seconds',
            $this->pdo,
            $this->tablePrefix
        );
        $this->maxScanDays = isset($bootstrap['max_scan_days']) && (int) $bootstrap['max_scan_days'] > 0
            ? (int) $bootstrap['max_scan_days']
            : 366;

        $runtimeHolidays = RuntimeSettingResolver::getJson('sla.holidays_json', $this->pdo, $this->tablePrefix);
        $this->holidayProvider = $holidayProvider
            ?? new HolidayCalendarProvider(
                $runtimeHolidays !== [] ? $runtimeHolidays : null,
                $this->defaultCalendarCode
            );
    }

    public function getDefaultSchedule(): string
    {
        return $this->defaultSchedule;
    }

    public function getDefaultCalendarCode(): string
    {
        return $this->defaultCalendarCode;
    }

    /**
     * Evaluates whether a timestamp falls within active business hours and working days.
     */
    public function isWithinBusinessHours(
        ?DateTimeImmutable $at = null,
        ?string $supportSchedule = null,
        ?string $calendarCode = null,
    ): bool {
        $moment = $at ?? new DateTimeImmutable();
        $schedule = ($supportSchedule !== null && trim($supportSchedule) !== '')
            ? trim($supportSchedule)
            : $this->defaultSchedule;
        [$startHour, $endHour, $workingDays, $is24x7] = $this->resolveScheduleWindow($schedule);
        if ($is24x7) {
            return true;
        }
        $cal = ($calendarCode !== null && trim($calendarCode) !== '')
            ? trim($calendarCode)
            : $this->defaultCalendarCode;
        if (!$this->isWorkingDay($moment, $workingDays, $cal, [])) {
            return false;
        }
        $dayStart = $moment->setTime($startHour, 0, 0);
        $dayEnd = $moment->setTime($endHour, 0, 0);

        return $moment >= $dayStart && $moment < $dayEnd;
    }

    /**
     * Adds SLA target minutes to a starting timestamp within the active business schedule.
     *
     * @param array<int, string> $customHolidays
     */
    public function calculateDueDate(
        DateTimeImmutable $startAt,
        int $targetMinutes,
        ?string $supportSchedule = null,
        ?string $calendarCode = null,
        array $customHolidays = [],
    ): DateTimeImmutable {
        if ($targetMinutes <= 0) {
            return $startAt;
        }

        $schedule = ($supportSchedule !== null && trim($supportSchedule) !== '')
            ? trim($supportSchedule)
            : $this->defaultSchedule;
        $cal = ($calendarCode !== null && trim($calendarCode) !== '')
            ? trim($calendarCode)
            : $this->defaultCalendarCode;

        [$windowStartHour, $windowEndHour, $workingDays, $is24x7] = $this->resolveScheduleWindow($schedule);
        if ($is24x7) {
            return $startAt->modify(sprintf('+%d minutes', $targetMinutes));
        }

        return $this->walkScheduleSeconds(
            $startAt,
            $targetMinutes * 60,
            $windowStartHour,
            $windowEndHour,
            $workingDays,
            $cal,
            $customHolidays
        );
    }

    /**
     * @param list<int>          $workingDays
     * @param array<int, string> $customHolidays
     */
    private function walkScheduleSeconds(
        DateTimeImmutable $cursor,
        int $remainingSeconds,
        int $windowStartHour,
        int $windowEndHour,
        array $workingDays,
        string $cal,
        array $customHolidays,
    ): DateTimeImmutable {
        $safetyDays = 0;
        while ($remainingSeconds > 0 && $safetyDays < $this->maxScanDays) {
            $dayEnd = $cursor->setTime($windowEndHour, 0, 0);
            if (!$this->isWorkingDay($cursor, $workingDays, $cal, $customHolidays) || $cursor >= $dayEnd) {
                $cursor = $this->advanceToNextDayWindow($cursor, $windowStartHour);
                $safetyDays++;
                continue;
            }
            $dayStart = $cursor->setTime($windowStartHour, 0, 0);
            $effectiveCursor = $cursor < $dayStart ? $dayStart : $cursor;
            $availableSeconds = $dayEnd->getTimestamp() - $effectiveCursor->getTimestamp();
            if ($remainingSeconds <= $availableSeconds) {
                return $effectiveCursor->modify(sprintf('+%d seconds', $remainingSeconds));
            }
            $remainingSeconds -= $availableSeconds;
            $cursor = $this->advanceToNextDayWindow($effectiveCursor, $windowStartHour);
            $safetyDays++;
        }

        return $cursor;
    }

    /**
     * Measures elapsed business seconds between `$start` and `$end` under the active schedule and holiday calendar.
     *
     * @param array<int, string> $customHolidays
     */
    public function calculateBusinessSecondsBetween(
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        ?string $supportSchedule = null,
        ?string $calendarCode = null,
        array $customHolidays = [],
    ): int {
        $normalizedEnd = $end->setTimezone($start->getTimezone());
        if ($normalizedEnd <= $start) {
            return 0;
        }
        $schedule = $this->resolveNonEmptyOrDefault($supportSchedule, $this->defaultSchedule);
        $cal = $this->resolveNonEmptyOrDefault($calendarCode, $this->defaultCalendarCode);
        [$windowStartHour, $windowEndHour, $workingDays, $is24x7] = $this->resolveScheduleWindow($schedule);
        if ($is24x7) {
            return $normalizedEnd->getTimestamp() - $start->getTimestamp();
        }
        $spanSeconds = $normalizedEnd->getTimestamp() - $start->getTimestamp();
        $maxDays = max($this->maxScanDays, (int) ceil($spanSeconds / 86400) + 2);
        $cursor = $start;
        $totalSeconds = 0;
        for ($scannedDays = 0; $cursor < $normalizedEnd && $scannedDays < $maxDays; $scannedDays++) {
            if ($this->isWorkingDay($cursor, $workingDays, $cal, $customHolidays)) {
                $totalSeconds += $this->overlapSecondsForDay($cursor, $normalizedEnd, $windowStartHour, $windowEndHour);
            }
            $cursor = $this->advanceToNextDayWindow($cursor, $windowStartHour);
        }

        return $totalSeconds;
    }

    private function resolveNonEmptyOrDefault(?string $value, string $fallback): string
    {
        $trimmed = $value !== null ? trim($value) : '';

        return $trimmed !== '' ? $trimmed : $fallback;
    }

    private function overlapSecondsForDay(
        DateTimeImmutable $cursor,
        DateTimeImmutable $end,
        int $windowStartHour,
        int $windowEndHour,
    ): int {
        $dayStart = $cursor->setTime($windowStartHour, 0, 0);
        $dayEnd = $cursor->setTime($windowEndHour, 0, 0);
        $sliceStart = $cursor < $dayStart ? $dayStart : $cursor;
        $sliceEnd = $end < $dayEnd ? $end : $dayEnd;

        return $sliceEnd > $sliceStart ? ($sliceEnd->getTimestamp() - $sliceStart->getTimestamp()) : 0;
    }

    /**
     * Shifts an existing SLA due date forward by the exact duration of a customer-wait pause in seconds.
     *
     * @param array<int, string> $customHolidays
     */
    public function shiftDueDateByPausedSeconds(
        DateTimeImmutable $currentDue,
        int $pausedSeconds,
        ?string $supportSchedule = null,
        ?string $calendarCode = null,
        array $customHolidays = [],
    ): DateTimeImmutable {
        if ($pausedSeconds <= 0) {
            return $currentDue;
        }
        $schedule = $this->resolveNonEmptyOrDefault($supportSchedule, $this->defaultSchedule);
        $cal = $this->resolveNonEmptyOrDefault($calendarCode, $this->defaultCalendarCode);
        [$windowStartHour, $windowEndHour, $workingDays, $is24x7] = $this->resolveScheduleWindow($schedule);
        if ($is24x7) {
            return $currentDue->modify(sprintf('+%d seconds', $pausedSeconds));
        }

        return $this->walkScheduleSeconds(
            $currentDue,
            $pausedSeconds,
            $windowStartHour,
            $windowEndHour,
            $workingDays,
            $cal,
            $customHolidays
        );
    }

    /**
     * Evaluates the SLA compliance status (`within_sla`, `at_risk`, `breached`, `paused`).
     */
    public function evaluateSlaStatus(
        ?string $resolutionDue,
        bool $isPaused = false,
        ?DateTimeImmutable $now = null,
    ): string {
        if ($isPaused) {
            return 'paused';
        }
        if ($resolutionDue === null || trim($resolutionDue) === '') {
            return 'within_sla';
        }

        $current = $now ?? new DateTimeImmutable();
        $due = new DateTimeImmutable($resolutionDue, $current->getTimezone());
        $diffSeconds = $due->getTimestamp() - $current->getTimestamp();

        return match (true) {
            $diffSeconds < 0                              => 'breached',
            $diffSeconds <= $this->atRiskThresholdSeconds => 'at_risk',
            default                                       => 'within_sla',
        };
    }

    /**
     * @return array{0: int, 1: int, 2: list<int>, 3: bool}
     */
    private function resolveScheduleWindow(string $schedule): array
    {
        $def = $this->schedulesConfig[$schedule] ?? ($this->schedulesConfig[$this->defaultSchedule] ?? null);
        if (!is_array($def)) {
            $firstKey = array_key_first($this->schedulesConfig);
            $first = $firstKey !== null ? ($this->schedulesConfig[$firstKey] ?? null) : null;
            $def = is_array($first) ? $first : [];
        }

        $startHour = isset($def['start_hour']) ? max(0, min(23, (int) $def['start_hour'])) : 0;
        $endHour = isset($def['end_hour']) ? max($startHour + 1, min(24, (int) $def['end_hour'])) : 24;
        $rawDays = is_array($def['working_days'] ?? null) ? $def['working_days'] : [];
        $workingDays = [];
        foreach ($rawDays as $d) {
            if (is_numeric($d)) {
                $workingDays[] = (int) $d;
            }
        }
        $is24x7 = !empty($def['is_24_7']);

        return [$startHour, $endHour, $workingDays, $is24x7];
    }

    /**
     * @param list<int>          $workingDays
     * @param array<int, string> $customHolidays
     */
    private function isWorkingDay(
        DateTimeImmutable $date,
        array $workingDays,
        string $calendarCode,
        array $customHolidays,
    ): bool {
        $isoDay = (int) $date->format('N');
        if (!in_array($isoDay, $workingDays, true)) {
            return false;
        }

        return !$this->holidayProvider->isHoliday($date, $calendarCode, $customHolidays);
    }

    private function advanceToNextDayWindow(DateTimeImmutable $date, int $windowStartHour): DateTimeImmutable
    {
        return $date->modify('+1 day')->setTime($windowStartHour, 0, 0);
    }

    /** @return array<string, mixed> */
    private static function loadBootstrapConfig(): array
    {
        $file = dirname(__DIR__, 7) . '/config/engine/sla_schedules.php';
        $loaded = is_file($file) ? require $file : [];

        return is_array($loaded) ? $loaded : [];
    }
}
