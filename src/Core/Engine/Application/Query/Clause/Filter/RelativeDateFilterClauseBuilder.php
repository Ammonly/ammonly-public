<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Query\Clause\Filter;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Resolves declarative GTD relative date filter operators and `@token` column-filter expressions
 * into portable bound SQL comparisons (MariaDB & SQLite).
 *
 * @package App\Core\Engine\Application\Query\Clause\Filter
 */
final readonly class RelativeDateFilterClauseBuilder
{
    private const string DAY_START = ' 00:00:00';
    private const string DAY_END = ' 23:59:59';
    private const string DT_FORMAT = 'Y-m-d H:i:s';
    private const string DATE_FORMAT = 'Y-m-d';

    private const array ROLLING_HOUR_OPERATORS = [
        'date_last_1_hour'   => 1,
        'date_last_6_hours'  => 6,
        'date_last_12_hours' => 12,
        'date_last_24_hours' => 24,
        'date_last_48_hours' => 48,
        'date_last_72_hours' => 72,
    ];

    private const array DAY_SPAN_OPERATORS = [
        'date_last_7_days'   => [-6, 0],
        'date_last_14_days'  => [-13, 0],
        'date_last_30_days'  => [-29, 0],
        'date_last_60_days'  => [-59, 0],
        'date_last_90_days'  => [-89, 0],
        'date_last_180_days' => [-179, 0],
        'date_last_365_days' => [-364, 0],
        'date_next_7_days'   => [0, 6],
        'date_next_30_days'  => [0, 29],
    ];

    private const array CALENDAR_OPERATORS = [
        'date_overdue',
        'date_today',
        'date_yesterday',
        'date_tomorrow',
        'date_this_week',
        'date_last_week',
        'date_next_week',
        'date_this_month',
        'date_last_month',
        'date_next_month',
        'date_this_quarter',
        'date_last_quarter',
        'date_this_year',
        'date_last_year',
    ];

    private const array COLUMN_DATE_TOKENS = [
        '@overdue'       => 'date_overdue',
        '@last_hour'     => 'date_last_1_hour',
        '@last_1_hour'   => 'date_last_1_hour',
        '@last_6_hours'  => 'date_last_6_hours',
        '@last_12_hours' => 'date_last_12_hours',
        '@last_24_hours' => 'date_last_24_hours',
        '@24h'           => 'date_last_24_hours',
        '@last_48_hours' => 'date_last_48_hours',
        '@48h'           => 'date_last_48_hours',
        '@last_72_hours' => 'date_last_72_hours',
        '@72h'           => 'date_last_72_hours',
        '@today'         => 'date_today',
        '@yesterday'     => 'date_yesterday',
        '@tomorrow'      => 'date_tomorrow',
        '@this_week'     => 'date_this_week',
        '@last_week'     => 'date_last_week',
        '@next_week'     => 'date_next_week',
        '@last_7_days'   => 'date_last_7_days',
        '@last_14_days'  => 'date_last_14_days',
        '@last_30_days'  => 'date_last_30_days',
        '@last_60_days'  => 'date_last_60_days',
        '@last_90_days'  => 'date_last_90_days',
        '@last_180_days' => 'date_last_180_days',
        '@last_365_days' => 'date_last_365_days',
        '@next_7_days'   => 'date_next_7_days',
        '@next_30_days'  => 'date_next_30_days',
        '@this_month'    => 'date_this_month',
        '@last_month'    => 'date_last_month',
        '@next_month'    => 'date_next_month',
        '@this_quarter'  => 'date_this_quarter',
        '@last_quarter'  => 'date_last_quarter',
        '@this_year'     => 'date_this_year',
        '@last_year'     => 'date_last_year',
    ];

    /**
     * Returns canonical `@token` expressions supported in DataGrid and REST API column filters.
     *
     * @return list<string>
     */
    public static function supportedColumnDateTokens(): array
    {
        return array_values(array_filter(
            array_keys(self::COLUMN_DATE_TOKENS),
            static fn(string $tok): bool => !in_array($tok, ['@last_1_hour', '@24h', '@48h', '@72h'], true)
        ));
    }

    public function supports(string $operator): bool
    {
        return isset(self::ROLLING_HOUR_OPERATORS[$operator])
            || isset(self::DAY_SPAN_OPERATORS[$operator])
            || in_array($operator, self::CALENDAR_OPERATORS, true);
    }

    public function resolveColumnDateToken(string $rawToken): ?string
    {
        return self::COLUMN_DATE_TOKENS[strtolower(trim($rawToken))] ?? null;
    }

    /**
     * Applies dynamic `@token` column-filter expressions (`@today`, `@last_24_hours`, `@current_user`, `@null`).
     *
     * @param array<int, string>   $conditions
     * @param array<string, mixed> $params
     */
    public function applyColumnToken(
        string $cleanVal,
        FieldMetadata $field,
        string $paramKey,
        PermissionContext $context,
        array &$conditions,
        array &$params,
        ?DateTimeImmutable $referenceUtc = null,
    ): bool {
        $token = strtolower(trim($cleanVal));
        if (!str_starts_with($token, '@')) {
            return false;
        }

        $safeCol = SqlIdentifierValidator::assertValidColumnExpression($field->columnExpression);
        $directSql = $this->resolveNonDateTokenSql($token, $safeCol, $field, $paramKey, $context, $params);
        if ($directSql !== null) {
            $conditions[] = $directSql;
            return true;
        }

        $dateOperator = $this->resolveColumnDateToken($token);
        if ($dateOperator !== null) {
            $this->apply($dateOperator, $safeCol, $paramKey, $conditions, $params, $referenceUtc);
        }

        return $dateOperator !== null;
    }

    /**
     * Appends bound relative-date SQL clauses to `$conditions` and `$params`.
     *
     * @param array<int, string>   $conditions
     * @param array<string, mixed> $params
     */
    public function apply(
        string $operator,
        string $quotedCol,
        string $paramPrefix,
        array &$conditions,
        array &$params,
        ?DateTimeImmutable $referenceUtc = null,
    ): void {
        $now = $referenceUtc ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));

        if ($operator === 'date_overdue') {
            $kNow = $paramPrefix . '_now';
            $conditions[] = sprintf('(%1$s IS NOT NULL AND %1$s != \'\' AND %1$s < %2$s)', $quotedCol, $kNow);
            $params[$kNow] = $now->format(self::DT_FORMAT);

            return;
        }

        [$startStr, $endStr] = $this->resolveWindowBounds($operator, $now);
        $kStart = $paramPrefix . '_start';
        $kEnd = $paramPrefix . '_end';
        $conditions[] = sprintf('(%1$s >= %2$s AND %1$s <= %3$s)', $quotedCol, $kStart, $kEnd);
        $params[$kStart] = $startStr;
        $params[$kEnd] = $endStr;
    }

    /** @param array<string, mixed> $params */
    private function resolveNonDateTokenSql(
        string $token,
        string $safeCol,
        FieldMetadata $field,
        string $paramKey,
        PermissionContext $context,
        array &$params,
    ): ?string {
        $isNonString = $field->isNumeric() || in_array(
            strtolower($field->uitypeName),
            ['date', 'datetime', 'time', 'date_picker', 'datetime_picker', 'created_at', 'updated_at'],
            true
        );
        if ($token === '@current_user' || $token === '@me') {
            $params[$paramKey] = $context->actorUserId;
        }

        return match ($token) {
            '@null', '@empty' => $isNonString
                ? "{$safeCol} IS NULL"
                : "({$safeCol} IS NULL OR {$safeCol} = '')",
            '@not_null', '@not_empty' => $isNonString
                ? "{$safeCol} IS NOT NULL"
                : "({$safeCol} IS NOT NULL AND {$safeCol} <> '')",
            '@current_user', '@me'    => "{$safeCol} = {$paramKey}",
            default                   => null,
        };
    }

    /** @return array{0: string, 1: string} */
    private function resolveWindowBounds(string $operator, DateTimeImmutable $now): array
    {
        if (isset(self::ROLLING_HOUR_OPERATORS[$operator])) {
            $hours = self::ROLLING_HOUR_OPERATORS[$operator];

            return [
                $now->modify("-{$hours} hours")->format(self::DT_FORMAT),
                $now->format(self::DT_FORMAT),
            ];
        }

        if (isset(self::DAY_SPAN_OPERATORS[$operator])) {
            [$startDays, $endDays] = self::DAY_SPAN_OPERATORS[$operator];

            return [
                $this->shiftDay($now, $startDays) . self::DAY_START,
                $this->shiftDay($now, $endDays) . self::DAY_END,
            ];
        }

        return $this->resolveCalendarWindowBounds($operator, $now);
    }

    private function shiftDay(DateTimeImmutable $now, int $offsetDays): string
    {
        if ($offsetDays === 0) {
            return $now->format(self::DATE_FORMAT);
        }
        $sign = $offsetDays > 0 ? '+' : '';

        return $now->modify("{$sign}{$offsetDays} days")->format(self::DATE_FORMAT);
    }

    /** @return array{0: string, 1: string} */
    private function resolveCalendarWindowBounds(string $operator, DateTimeImmutable $now): array
    {
        $today = $now->format(self::DATE_FORMAT);
        $year = (int) $now->format('Y');

        return match ($operator) {
            'date_yesterday' => [
                $this->shiftDay($now, -1) . self::DAY_START,
                $this->shiftDay($now, -1) . self::DAY_END,
            ],
            'date_tomorrow' => [
                $this->shiftDay($now, 1) . self::DAY_START,
                $this->shiftDay($now, 1) . self::DAY_END,
            ],
            'date_this_week' => $this->weekBounds($now, 'this week'),
            'date_last_week' => $this->weekBounds($now, 'last week'),
            'date_next_week' => $this->weekBounds($now, 'next week'),
            'date_this_month' => $this->monthBounds($now, 'this month'),
            'date_last_month' => $this->monthBounds($now, 'last month'),
            'date_next_month' => $this->monthBounds($now, 'next month'),
            'date_this_quarter' => $this->quarterBounds($now, 0),
            'date_last_quarter' => $this->quarterBounds($now, -1),
            'date_this_year' => ["{$year}-01-01" . self::DAY_START, "{$year}-12-31" . self::DAY_END],
            'date_last_year' => [($year - 1) . '-01-01' . self::DAY_START, ($year - 1) . '-12-31' . self::DAY_END],
            default => [$today . self::DAY_START, $today . self::DAY_END],
        };
    }

    /** @return array{0: string, 1: string} */
    private function weekBounds(DateTimeImmutable $now, string $weekModifier): array
    {
        return [
            $now->modify("monday {$weekModifier}")->format(self::DATE_FORMAT) . self::DAY_START,
            $now->modify("sunday {$weekModifier}")->format(self::DATE_FORMAT) . self::DAY_END,
        ];
    }

    /** @return array{0: string, 1: string} */
    private function monthBounds(DateTimeImmutable $now, string $monthModifier): array
    {
        return [
            $now->modify("first day of {$monthModifier}")->format(self::DATE_FORMAT) . self::DAY_START,
            $now->modify("last day of {$monthModifier}")->format(self::DATE_FORMAT) . self::DAY_END,
        ];
    }

    /** @return array{0: string, 1: string} */
    private function quarterBounds(DateTimeImmutable $now, int $quarterOffset): array
    {
        $year = (int) $now->format('Y');
        $month = (int) $now->format('n');
        $zeroBasedQuarter = intdiv($month - 1, 3) + $quarterOffset;
        $targetYear = $year + (int) floor($zeroBasedQuarter / 4);
        $normQuarter = (($zeroBasedQuarter % 4) + 4) % 4;
        $startMonth = ($normQuarter * 3) + 1;
        $endMonth = $startMonth + 2;

        $start = sprintf('%04d-%02d-01', $targetYear, $startMonth);
        $endObj = new DateTimeImmutable(sprintf('%04d-%02d-01', $targetYear, $endMonth), new DateTimeZone('UTC'));

        return [
            $start . self::DAY_START,
            $endObj->modify('last day of this month')->format(self::DATE_FORMAT) . self::DAY_END,
        ];
    }
}
