<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;

/**
 * Standard 5-Part Cron Expression Evaluator Domain Service.
 *
 * Strictly validates numeric tokens and bounds for cron expressions (`* * * * *`),
 * normalizes weekday Sunday (`7` -> `0`), and efficiently computes next execution timestamps
 * up to 4 years ahead (supporting monthly, yearly, and leap-day schedules).
 *
 * @package App\Core\Cron\Domain\Service
 */
readonly class CronExpressionEvaluator
{
    private const int MAX_LOOKAHEAD_YEARS = 4;

    /**
     * Evaluates whether cron expression matches given timestamp.
     *
     * @param string   $expression 5-part cron expression string.
     * @param int|null $timestamp  Optional Unix timestamp to test against (defaults to current time).
     * @return bool True if cron expression is valid and matches timestamp.
     */
    public function isDue(string $expression, ?int $timestamp = null): bool
    {
        $parsed = $this->parseExpression($expression);
        if ($parsed === null) {
            return false;
        }

        $time = $timestamp ?? time();

        return isset($parsed['minute'][(int) date('i', $time)])
            && isset($parsed['hour'][(int) date('G', $time)])
            && isset($parsed['dom'][(int) date('j', $time)])
            && isset($parsed['month'][(int) date('n', $time)])
            && isset($parsed['dow'][(int) date('w', $time)]);
    }

    /**
     * Computes the next scheduled execution timestamp based on cron expression.
     *
     * Uses field-jumping across months, days, hours, and minutes up to 4 years ahead.
     *
     * @param string   $expression    5-part cron expression string.
     * @param int|null $fromTimestamp Base timestamp (defaults to current time).
     * @return DateTimeImmutable|null Next run date or null if expression is invalid/unreachable.
     */
    public function computeNextRunAt(string $expression, ?int $fromTimestamp = null): ?DateTimeImmutable
    {
        $parsed = $this->parseExpression($expression);
        if ($parsed === null) {
            return null;
        }

        $base = $fromTimestamp ?? time();
        $startTs = ($base - ($base % 60)) + 60;
        $cursor = (new DateTimeImmutable())->setTimestamp($startTs);
        $maxYear = (int) $cursor->format('Y') + self::MAX_LOOKAHEAD_YEARS;

        $months = array_keys($parsed['month']);
        $hours = array_keys($parsed['hour']);
        $minutes = array_keys($parsed['minute']);

        while ((int) $cursor->format('Y') <= $maxYear) {
            $month = (int) $cursor->format('n');
            if (!isset($parsed['month'][$month])) {
                $cursor = $this->advanceToNextMonth($cursor, $months);
                continue;
            }

            $dom = (int) $cursor->format('j');
            $dow = (int) $cursor->format('w');
            if (!isset($parsed['dom'][$dom]) || !isset($parsed['dow'][$dow])) {
                $cursor = $cursor->modify('+1 day')->setTime(0, 0, 0);
                continue;
            }

            $hour = (int) $cursor->format('G');
            if (!isset($parsed['hour'][$hour])) {
                $cursor = $this->advanceToNextHour($cursor, $hours);
                continue;
            }

            $minute = (int) $cursor->format('i');
            if (!isset($parsed['minute'][$minute])) {
                $cursor = $this->advanceToNextMinute($cursor, $minutes);
                continue;
            }

            return $cursor;
        }

        return null;
    }

    /**
     * Parses a 5-part cron expression into validated lookup maps.
     *
     * @return array{
     *     minute: array<int, true>,
     *     hour: array<int, true>,
     *     dom: array<int, true>,
     *     month: array<int, true>,
     *     dow: array<int, true>
     * }|null
     */
    private function parseExpression(string $expression): ?array
    {
        $trimmed = trim($expression);
        $parts = $trimmed !== '' ? preg_split('/\s+/', $trimmed) : false;
        if (!is_array($parts) || count($parts) !== 5) {
            return null;
        }

        $fields = [
            'minute' => $this->parseField($parts[0], 0, 59, false),
            'hour'   => $this->parseField($parts[1], 0, 23, false),
            'dom'    => $this->parseField($parts[2], 1, 31, false),
            'month'  => $this->parseField($parts[3], 1, 12, false),
            'dow'    => $this->parseField($parts[4], 0, 7, true),
        ];

        return in_array(null, $fields, true) ? null : $fields;
    }

    /**
     * Parses a single cron field into a sorted map of allowed integer values.
     *
     * @return array<int, true>|null
     */
    private function parseField(string $field, int $min, int $max, bool $isDayOfWeek): ?array
    {
        $allowed = [];
        foreach (explode(',', $field) as $segment) {
            $values = $this->parseSegment($segment, $min, $max, $isDayOfWeek);
            if ($values === null) {
                return null;
            }
            foreach ($values as $value) {
                $normalized = ($isDayOfWeek && $value === 7) ? 0 : $value;
                $allowed[$normalized] = true;
            }
        }

        if ($allowed === []) {
            return null;
        }

        ksort($allowed);

        return $allowed;
    }

    /**
     * Parses one comma-separated cron segment (wildcard, step, range, or exact digit).
     *
     * @return list<int>|null
     */
    private function parseSegment(string $segment, int $min, int $max, bool $isDayOfWeek): ?array
    {
        $parsedStep = $this->extractSegmentStep($segment);
        if ($parsedStep === null) {
            return null;
        }

        [$rangePart, $step, $hasSlash] = $parsedStep;
        if ($rangePart === '*') {
            return $this->expandWildcard($min, $max, $step, $isDayOfWeek);
        }

        return str_contains($rangePart, '-')
            ? $this->expandRange($rangePart, $min, $max, $step)
            : $this->parseExactDigit($rangePart, $min, $max, $hasSlash);
    }

    /** @return array{0: string, 1: int, 2: bool}|null */
    private function extractSegmentStep(string $segment): ?array
    {
        if ($segment === '') {
            return null;
        }
        if (!str_contains($segment, '/')) {
            return [$segment, 1, false];
        }

        $slashParts = explode('/', $segment);
        $validStep = count($slashParts) === 2 && ctype_digit($slashParts[1]) && (int) $slashParts[1] >= 1;

        return $validStep ? [$slashParts[0], (int) $slashParts[1], true] : null;
    }

    /** @return list<int>|null */
    private function parseExactDigit(string $token, int $min, int $max, bool $hasSlash): ?array
    {
        if ($hasSlash || !ctype_digit($token)) {
            return null;
        }
        $exact = (int) $token;

        return ($exact >= $min && $exact <= $max) ? [$exact] : null;
    }

    /**
     * @return list<int>
     */
    private function expandWildcard(int $min, int $max, int $step, bool $isDayOfWeek): array
    {
        $upper = $isDayOfWeek ? 6 : $max;
        $values = [];
        for ($v = $min; $v <= $upper; $v++) {
            if (($v - $min) % $step === 0) {
                $values[] = $v;
            }
        }

        return $values;
    }

    /**
     * @return list<int>|null
     */
    private function expandRange(string $rangePart, int $min, int $max, int $step): ?array
    {
        $bounds = explode('-', $rangePart);
        if (count($bounds) !== 2 || !ctype_digit($bounds[0]) || !ctype_digit($bounds[1])) {
            return null;
        }
        $start = (int) $bounds[0];
        $end = (int) $bounds[1];
        if ($start < $min || $end > $max || $start > $end) {
            return null;
        }

        $values = [];
        for ($v = $start; $v <= $end; $v += $step) {
            $values[] = $v;
        }

        return $values;
    }

    /** @param list<int> $months */
    private function advanceToNextMonth(DateTimeImmutable $cursor, array $months): DateTimeImmutable
    {
        $currentMonth = (int) $cursor->format('n');
        $year = (int) $cursor->format('Y');
        foreach ($months as $candidate) {
            if ($candidate > $currentMonth) {
                return $cursor->setDate($year, $candidate, 1)->setTime(0, 0, 0);
            }
        }

        return $cursor->setDate($year + 1, $months[0], 1)->setTime(0, 0, 0);
    }

    /** @param list<int> $hours */
    private function advanceToNextHour(DateTimeImmutable $cursor, array $hours): DateTimeImmutable
    {
        $currentHour = (int) $cursor->format('G');
        foreach ($hours as $candidate) {
            if ($candidate > $currentHour) {
                return $cursor->setTime($candidate, 0, 0);
            }
        }

        return $cursor->modify('+1 day')->setTime(0, 0, 0);
    }

    /** @param list<int> $minutes */
    private function advanceToNextMinute(DateTimeImmutable $cursor, array $minutes): DateTimeImmutable
    {
        $currentMinute = (int) $cursor->format('i');
        $currentHour = (int) $cursor->format('G');
        foreach ($minutes as $candidate) {
            if ($candidate > $currentMinute) {
                return $cursor->setTime($currentHour, $candidate, 0);
            }
        }

        return $cursor->modify('+1 hour')->setTime((int) $cursor->modify('+1 hour')->format('G'), 0, 0);
    }
}
