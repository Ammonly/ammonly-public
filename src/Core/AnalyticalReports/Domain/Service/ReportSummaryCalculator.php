<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\AnalyticalReports\Domain\Model\ReportColumnDefinition;
use App\Core\AnalyticalReports\Domain\Model\ReportSummaryType;

/**
 * Pure domain calculator computing automatic column summaries (`SUM`, `AVG`, `COUNT`, `MIN`, `MAX`)
 * across analytical report result sets.
 *
 * @package App\Core\AnalyticalReports\Domain\Service
 */
final readonly class ReportSummaryCalculator
{
    /**
     * Computes configured summaries for all columns that declare summary aggregations.
     *
     * @param list<ReportColumnDefinition> $columns
     * @param list<array<string, mixed>>   $rows
     * @return array<string, array<string, int|float>>
     */
    public function calculate(array $columns, array $rows): array
    {
        $summaries = [];
        foreach ($columns as $column) {
            if ($column->summaries === []) {
                continue;
            }
            $colSummary = $this->calculateColumnSummaries($column, $rows);
            if ($colSummary !== []) {
                $summaries[$column->key] = $colSummary;
            }
        }

        return $summaries;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, int|float>
     */
    private function calculateColumnSummaries(ReportColumnDefinition $column, array $rows): array
    {
        $numericValues = [];
        $nonNullCount = 0;

        foreach ($rows as $row) {
            $val = $row[$column->key] ?? null;
            if ($val !== null && $val !== '') {
                $nonNullCount++;
                if (is_int($val) || is_float($val) || is_numeric($val)) {
                    $numericValues[] = (float) $val;
                }
            }
        }

        $result = [];
        foreach ($column->summaries as $summaryType) {
            $result[$summaryType->value] = $this->computeSingleMetric(
                $summaryType,
                $numericValues,
                $nonNullCount,
                $column->precision,
            );
        }

        return $result;
    }

    /**
     * @param list<float> $numericValues
     */
    private function computeSingleMetric(
        ReportSummaryType $type,
        array $numericValues,
        int $nonNullCount,
        int $precision,
    ): int|float {
        if ($type === ReportSummaryType::Count) {
            return $nonNullCount;
        }
        if ($numericValues === []) {
            return 0.0;
        }

        return match ($type) {
            ReportSummaryType::Sum => round(array_sum($numericValues), $precision),
            ReportSummaryType::Avg => round(array_sum($numericValues) / count($numericValues), $precision),
            ReportSummaryType::Min => round(min($numericValues), $precision),
            ReportSummaryType::Max => round(max($numericValues), $precision),
        };
    }
}
