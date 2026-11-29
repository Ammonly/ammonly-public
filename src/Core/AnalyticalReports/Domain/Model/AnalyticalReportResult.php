<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable execution result of a parameterized analytical report, carrying rows,
 * column metadata, automatic column summaries, and applied parameter values.
 *
 * @package App\Core\AnalyticalReports\Domain\Model
 */
final readonly class AnalyticalReportResult
{
    /**
     * @param AnalyticalReportDefinition               $report            Executed report definition.
     * @param list<ReportColumnDefinition>             $columns           Ordered column definitions.
     * @param list<array<string, mixed>>               $rows              Result rows keyed by column key.
     * @param int                                      $totalRows         Total rows returned.
     * @param array<string, array<string, int|float>>  $summaries         Map of `columnKey => [summaryType => value]`.
     * @param array<string, mixed>                     $appliedParameters Normalized filter parameters applied.
     * @param array<string, array<string|int, string>> $parameterOptions  Resolved dropdown choices per parameter.
     */
    public function __construct(
        public AnalyticalReportDefinition $report,
        public array $columns,
        public array $rows,
        public int $totalRows,
        public array $summaries = [],
        public array $appliedParameters = [],
        public array $parameterOptions = [],
    ) {
    }

    /**
     * Serializes the analytical report preview into a JSON-ready associative array.
     *
     * @return array{
     *     report: array{key: string, title: string, description: string, category: string, source_module: string},
     *     columns: list<array<string, mixed>>,
     *     rows: list<array<string, mixed>>,
     *     total_rows: int,
     *     summaries: array<string, array<string, int|float>>,
     *     applied_parameters: array<string, mixed>,
     *     parameter_options: array<string, array<string|int, string>>
     * }
     */
    public function toArray(): array
    {
        $cols = array_map(
            static fn(ReportColumnDefinition $c): array => [
                'key'       => $c->key,
                'label'     => $c->label,
                'type'      => $c->type,
                'align'     => $c->align,
                'precision' => $c->precision,
                'summaries' => array_map(static fn(ReportSummaryType $s): string => $s->value, $c->summaries),
            ],
            $this->columns,
        );

        return [
            'report' => [
                'key'           => $this->report->key,
                'title'         => $this->report->title,
                'description'   => $this->report->description,
                'category'      => $this->report->category,
                'source_module' => $this->report->sourceModule,
            ],
            'columns'            => $cols,
            'rows'               => $this->rows,
            'total_rows'         => $this->totalRows,
            'summaries'          => $this->summaries,
            'applied_parameters' => $this->appliedParameters,
            'parameter_options'  => $this->parameterOptions,
        ];
    }
}
