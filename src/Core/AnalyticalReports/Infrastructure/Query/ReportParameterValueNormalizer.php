<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Infrastructure\Query;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\AnalyticalReports\Domain\Exception\AnalyticalReportException;
use App\Core\AnalyticalReports\Domain\Model\ReportParameterDefinition;
use App\Core\AnalyticalReports\Domain\Model\ReportParameterType;
use DateTimeImmutable;

/**
 * Validates and normalizes user-supplied parameter values (date ranges, presets, numeric,
 * entity/location IDs, and picklist lists) for parameterized analytical report compilation.
 *
 * @package App\Core\AnalyticalReports\Infrastructure\Query
 */
final readonly class ReportParameterValueNormalizer
{
    private const string DATE_YMD = 'Y-m-d';

    /**
     * Extracts normalized `YYYY-MM-DD` (or `YYYY-MM-DD HH:MM:SS`) bounds for a `DateRange` parameter.
     *
     * @param array<string, mixed> $rawParams
     * @return array{0: string|null, 1: string|null}
     */
    public function extractDateRangeBounds(ReportParameterDefinition $paramDef, array $rawParams): array
    {
        $name = $paramDef->name;
        $direct = $rawParams[$name] ?? $paramDef->defaultValue;
        $rawFrom = $rawParams[$name . '_from'] ?? (is_array($direct) ? ($direct['from'] ?? null) : null);
        $rawTo = $rawParams[$name . '_to'] ?? (is_array($direct) ? ($direct['to'] ?? null) : null);

        if ($rawFrom === null && $rawTo === null && is_string($direct) && trim($direct) !== '') {
            return $this->resolvePresetDateBounds(trim($direct));
        }

        $from = ($rawFrom !== null && trim((string) $rawFrom) !== '')
            ? $this->assertValidDateString(trim((string) $rawFrom), $name . '_from')
            : null;
        $to = ($rawTo !== null && trim((string) $rawTo) !== '')
            ? $this->assertValidDateString(trim((string) $rawTo), $name . '_to')
            : null;

        return [$from, $to];
    }

    /**
     * Normalizes scalar or multi-select parameter values according to `ReportParameterDefinition`.
     *
     * @return int|float|string|list<int|string>
     */
    public function normalizeScalarOrList(
        ReportParameterDefinition $paramDef,
        mixed $rawVal,
    ): int|float|string|array {
        $isList = $paramDef->type === ReportParameterType::MultiPicklist
            || $paramDef->operator === 'in'
            || is_array($rawVal);

        return $isList
            ? $this->normalizeList($paramDef->name, $rawVal)
            : $this->normalizeScalar($paramDef, $rawVal);
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function resolvePresetDateBounds(string $preset): array
    {
        $now = new DateTimeImmutable();
        $todayEnd = $now->format(self::DATE_YMD);
        $qMonth = (int) (floor(((int) $now->format('n') - 1) / 3) * 3) + 1;

        return match (strtolower($preset)) {
            'today'        => [$todayEnd, $todayEnd],
            '7d'           => [$now->modify('-7 days')->format(self::DATE_YMD), $todayEnd],
            '30d'          => [$now->modify('-30 days')->format(self::DATE_YMD), $todayEnd],
            '90d'          => [$now->modify('-90 days')->format(self::DATE_YMD), $todayEnd],
            'this_month'   => [$now->modify('first day of this month')->format(self::DATE_YMD), $todayEnd],
            'last_month'   => [
                $now->modify('first day of last month')->format(self::DATE_YMD),
                $now->modify('last day of last month')->format(self::DATE_YMD),
            ],
            'this_quarter' => [$now->setDate((int) $now->format('Y'), $qMonth, 1)->format(self::DATE_YMD), $todayEnd],
            'this_year'    => [$now->setDate((int) $now->format('Y'), 1, 1)->format(self::DATE_YMD), $todayEnd],
            'all'          => [null, null],
            default        => [$this->assertValidDateString($preset, 'date_range'), $todayEnd],
        };
    }

    /**
     * @return list<int|string>
     */
    private function normalizeList(string $paramName, mixed $rawVal): array
    {
        $items = is_array($rawVal) ? $rawVal : array_map('trim', explode(',', (string) $rawVal));
        $cleanList = [];
        foreach ($items as $item) {
            if ((is_string($item) || is_numeric($item)) && trim((string) $item) !== '') {
                $cleanList[] = is_int($item) ? $item : trim((string) $item);
            }
        }
        if ($cleanList === []) {
            throw new AnalyticalReportException(
                sprintf('Parameter "%s" requires at least one value.', $paramName)
            );
        }

        return $cleanList;
    }

    private function normalizeScalar(ReportParameterDefinition $paramDef, mixed $rawVal): int|float|string
    {
        $str = trim((string) $rawVal);

        return match ($paramDef->type) {
            ReportParameterType::Date    => $this->assertValidDateString($str, $paramDef->name),
            ReportParameterType::Number  => $this->assertNumericValue($rawVal, $paramDef->name),
            ReportParameterType::Boolean => in_array(strtolower($str), ['1', 'true', 'yes'], true) ? 1 : 0,
            ReportParameterType::Entity, ReportParameterType::Location => ctype_digit($str) ? (int) $str : $str,
            default => $str,
        };
    }

    private function assertValidDateString(string $value, string $paramName): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2}:\d{2})?$/', $value) !== 1) {
            throw new AnalyticalReportException(
                sprintf('Invalid date format for parameter "%s". Expected YYYY-MM-DD.', $paramName)
            );
        }

        return $value;
    }

    private function assertNumericValue(mixed $value, string $paramName): int|float
    {
        if (!is_numeric($value)) {
            throw new AnalyticalReportException(sprintf('Parameter "%s" must be numeric.', $paramName));
        }

        return str_contains((string) $value, '.') ? (float) $value : (int) $value;
    }
}
