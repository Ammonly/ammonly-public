<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;

/**
 * Normalizer for date and datetime column filters in DataGrids and Engine REST APIs.
 *
 * Converts range expressions (`2026-11-01..2026-11-26`, `2026-11-01 - 2026-11-26`),
 * comparison prefixes (`>=2026-11-25`, `<=2026-11-26 18:00:00`), and exact-day equality
 * (`=2026-11-26`) into safe, parameterized SQL conditions.
 *
 * @package App\Core\Grid
 */
final readonly class DateFilterNormalizer
{
    private const string DAY_START = ' 00:00:00';
    private const string DAY_END = ' 23:59:59';
    private const string ISO_DATETIME_REGEX = '/^(\d{4}-\d{2}-\d{2})(?:[T ](\d{2}:\d{2})(?::(\d{2}))?)?$/';

    private const array TEMPORAL_UITYPES = [
        'date',
        'datetime',
        'time',
        'date_picker',
        'datetime_picker',
        'time_picker',
        'created_at',
        'updated_at',
        '4001',
        '4002',
        '4003',
    ];

    private const array OPERATOR_PREFIXES = ['>=', '<=', '!=', '<>', '>', '<', '='];

    /**
     * Checks whether a field represents a temporal (`DATE` / `DATETIME` / `TIMESTAMP`) column.
     */
    public static function isTemporalField(FieldMetadata $field): bool
    {
        $ui = strtolower(trim($field->uitypeName));
        if (in_array($ui, self::TEMPORAL_UITYPES, true)) {
            return true;
        }

        $key = strtolower(trim($field->fieldKey));

        return str_ends_with($key, '_at') || str_ends_with($key, '_date');
    }

    /**
     * Normalizes a raw filter string for a temporal column into a bound SQL condition.
     *
     * @return array{sql: string, params: array<string, string>}|null
     */
    public static function normalize(string $columnExpr, string $filterValue, string $paramPlaceholder): ?array
    {
        $trimmed = trim($filterValue);
        if ($trimmed === '') {
            return null;
        }

        return self::tryParseOperator($columnExpr, $trimmed, $paramPlaceholder)
            ?? self::tryParseRange($columnExpr, $trimmed, $paramPlaceholder);
    }

    /**
     * @return array{sql: string, params: array<string, string>}|null
     */
    private static function tryParseOperator(string $columnExpr, string $input, string $paramPlaceholder): ?array
    {
        foreach (self::OPERATOR_PREFIXES as $prefix) {
            if (!str_starts_with($input, $prefix)) {
                continue;
            }
            $rawVal = trim(substr($input, strlen($prefix)));
            $parsed = self::parseIsoTimestamp($rawVal);
            if ($parsed === null) {
                return null;
            }

            return self::buildOperatorClause($columnExpr, $prefix, $parsed, $paramPlaceholder);
        }

        return null;
    }

    /**
     * @param array{date: string, time: ?string} $parsed
     * @return array{sql: string, params: array<string, string>}
     */
    private static function buildOperatorClause(
        string $columnExpr,
        string $prefix,
        array $parsed,
        string $paramPlaceholder,
    ): array {
        if ($prefix === '=' && $parsed['time'] === null) {
            $pMin = "{$paramPlaceholder}_min";
            $pMax = "{$paramPlaceholder}_max";

            return [
                'sql'    => "{$columnExpr} BETWEEN {$pMin} AND {$pMax}",
                'params' => [
                    $pMin => $parsed['date'] . self::DAY_START,
                    $pMax => $parsed['date'] . self::DAY_END,
                ],
            ];
        }

        $sqlOp = $prefix === '<>' ? '!=' : $prefix;
        $fallbackSuffix = in_array($sqlOp, ['<=', '>'], true) ? self::DAY_END : self::DAY_START;
        $boundValue = $parsed['time'] !== null
            ? $parsed['date'] . ' ' . $parsed['time']
            : $parsed['date'] . $fallbackSuffix;
        $pOp = "{$paramPlaceholder}_op";

        return [
            'sql'    => "{$columnExpr} {$sqlOp} {$pOp}",
            'params' => [$pOp => $boundValue],
        ];
    }

    /**
     * @return array{sql: string, params: array<string, string>}|null
     */
    private static function tryParseRange(string $columnExpr, string $input, string $paramPlaceholder): ?array
    {
        $sep = self::resolveRangeSeparator($input);
        if ($sep === null) {
            return null;
        }
        $parts = explode($sep, $input, 2);
        $left = self::parseIsoTimestamp(trim($parts[0]));
        $right = isset($parts[1]) ? self::parseIsoTimestamp(trim($parts[1])) : null;
        if ($left === null || $right === null) {
            return null;
        }

        $startRaw = $left['date'] . ' ' . ($left['time'] ?? '00:00:00');
        $endRaw = $right['date'] . ' ' . ($right['time'] ?? '23:59:59');
        if ($startRaw > $endRaw) {
            [$left, $right] = [$right, $left];
        }
        $start = $left['date'] . ($left['time'] !== null ? ' ' . $left['time'] : self::DAY_START);
        $end = $right['date'] . ($right['time'] !== null ? ' ' . $right['time'] : self::DAY_END);
        $pMin = "{$paramPlaceholder}_min";
        $pMax = "{$paramPlaceholder}_max";

        return [
            'sql'    => "{$columnExpr} BETWEEN {$pMin} AND {$pMax}",
            'params' => [$pMin => $start, $pMax => $end],
        ];
    }

    private static function resolveRangeSeparator(string $input): ?string
    {
        if (str_contains($input, '..')) {
            return '..';
        }

        return str_contains($input, ' - ') ? ' - ' : null;
    }

    /**
     * @return array{date: string, time: ?string}|null
     */
    private static function parseIsoTimestamp(string $raw): ?array
    {
        if (preg_match(self::ISO_DATETIME_REGEX, $raw, $m) !== 1) {
            return null;
        }
        [$year, $month, $day] = array_map('intval', explode('-', $m[1]));
        $time = self::extractOptionalClockTime($m);
        if (!checkdate($month, $day, $year) || ($time !== null && !self::isValidClockTime($time))) {
            return null;
        }

        return ['date' => $m[1], 'time' => $time];
    }

    /**
     * @param array<int, string> $matches
     */
    private static function extractOptionalClockTime(array $matches): ?string
    {
        if (!isset($matches[2])) {
            return null;
        }
        $seconds = $matches[3] ?? '00';

        return $matches[2] . ':' . $seconds;
    }

    private static function isValidClockTime(string $hhMmSs): bool
    {
        [$h, $min, $sec] = array_map('intval', explode(':', $hhMmSs));

        return $h >= 0 && $h <= 23 && $min >= 0 && $min <= 59 && $sec >= 0 && $sec <= 59;
    }
}
