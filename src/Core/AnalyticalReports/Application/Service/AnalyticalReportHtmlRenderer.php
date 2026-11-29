<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\AnalyticalReports\Domain\Model\AnalyticalReportResult;
use App\Core\AnalyticalReports\Domain\Model\ReportColumnDefinition;
use App\Core\AnalyticalReports\Domain\Model\ReportParameterDefinition;
use App\Core\AnalyticalReports\Domain\Model\ReportParameterType;

/**
 * Renders an `AnalyticalReportResult` into a semantic, XSS-safe Tabler Bootstrap HTML table
 * with parameter filter controls, export links, and automatic `<tfoot>` column summaries.
 *
 * @package App\Core\AnalyticalReports\Application\Service
 */
final readonly class AnalyticalReportHtmlRenderer
{
    private const string REPORTS_PATH = '/reports/';

    public function render(AnalyticalReportResult $result, string $basePath = ''): string
    {
        $cleanBase = rtrim($basePath, '/');
        $title = $this->esc($result->report->title);
        $reportKey = $this->esc($result->report->key);
        $encodedKey = rawurlencode($result->report->key);
        $headerCells = '';
        foreach ($result->columns as $col) {
            $alignClass = $this->resolveAlignClass($col->align);
            $headerCells .= sprintf('<th scope="col" class="%s">%s</th>', $alignClass, $this->esc($col->label));
        }

        $bodyHtml = $result->rows === []
            ? sprintf(
                '<tr><td colspan="%d" class="text-center text-secondary py-4">No matching records found.</td></tr>',
                max(1, count($result->columns)),
            )
            : $this->renderBodyRows($result->columns, $result->rows);

        $footerHtml = $result->summaries !== [] && $result->rows !== []
            ? $this->renderSummaryFooter($result->columns, $result->summaries)
            : '';
        $filterBarHtml = $this->renderParameterForm($result, $cleanBase);
        $exportQs = self::buildExportQueryString($result->appliedParameters);
        $exportPrefix = $cleanBase . self::REPORTS_PATH . $encodedKey . '/export?format=';
        $csvHref = $this->esc($exportPrefix . 'csv' . $exportQs);
        $xlsxHref = $this->esc($exportPrefix . 'xlsx' . $exportQs);
        $backHref = $this->esc($cleanBase . '/reports');

        return sprintf(
            '<div class="card shadow-sm analytical-report-preview" data-report-key="%s">'
            . '<div class="card-header d-flex align-items-center justify-content-between py-2 px-3 gap-2">'
            . '<div class="d-flex align-items-center gap-2">'
            . '<a href="%s" class="btn btn-icon btn-sm btn-ghost-secondary" title="All Reports">'
            . '<i class="bi bi-arrow-left" aria-hidden="true"></i></a>'
            . '<h4 class="card-title m-0 fw-semibold">%s</h4>'
            . '<span class="badge bg-secondary-subtle text-secondary-emphasis">%d rows</span></div>'
            . '<div class="btn-group btn-group-sm">'
            . '<a href="%s" class="btn btn-outline-secondary">CSV</a>'
            . '<a href="%s" class="btn btn-outline-primary">XLSX</a></div>'
            . '</div>%s'
            . '<div class="table-responsive"><table class="table table-vcenter table-sm table-striped table-hover m-0">'
            . '<thead><tr>%s</tr></thead><tbody>%s</tbody>%s</table></div></div>',
            $reportKey,
            $backHref,
            $title,
            $result->totalRows,
            $csvHref,
            $xlsxHref,
            $filterBarHtml,
            $headerCells,
            $bodyHtml,
            $footerHtml,
        );
    }

    /**
     * @param array<string, mixed> $applied
     */
    public static function buildExportQueryString(array $applied): string
    {
        $flat = [];
        foreach ($applied as $key => $val) {
            self::appendExportQueryEntry($flat, (string) $key, $val);
        }

        return $flat !== [] ? '&' . http_build_query($flat) : '';
    }

    /**
     * @param array<string, mixed> &$flat
     */
    private static function appendExportQueryEntry(array &$flat, string $key, mixed $val): void
    {
        if (is_array($val) && (array_key_exists('from', $val) || array_key_exists('to', $val))) {
            if (!empty($val['from'])) {
                $flat[$key . '_from'] = (string) $val['from'];
            }
            if (!empty($val['to'])) {
                $flat[$key . '_to'] = (string) $val['to'];
            }
            return;
        }
        if (is_array($val) && $val !== []) {
            $flat[$key] = array_values($val);
        } elseif (is_scalar($val) && (string) $val !== '') {
            $flat[$key] = (string) $val;
        }
    }

    private function renderParameterForm(AnalyticalReportResult $result, string $cleanBase): string
    {
        if ($result->report->parameters === []) {
            return '';
        }

        $actionUrl = $this->esc($cleanBase . self::REPORTS_PATH . rawurlencode($result->report->key));
        $inputs = '';
        foreach ($result->report->parameters as $param) {
            $appliedVal = $result->appliedParameters[$param->name] ?? $param->defaultValue;
            $opts = $result->parameterOptions[$param->name] ?? [];
            $inputs .= $this->renderSingleParameterInput($param, $appliedVal, $opts);
        }

        return sprintf(
            '<form method="get" action="%s" class="card-body border-bottom bg-body-tertiary py-2 px-3 '
            . 'analytical-report-filters"><div class="row g-2 align-items-end">%s'
            . '<div class="col-auto"><button type="submit" class="btn btn-sm btn-primary">'
            . '<i class="bi bi-funnel me-1" aria-hidden="true"></i>Filter</button> '
            . '<a href="%s" class="btn btn-sm btn-ghost-secondary">Reset</a></div></div></form>',
            $actionUrl,
            $inputs,
            $actionUrl,
        );
    }

    /**
     * @param array<int|string, mixed> $options
     */
    private function renderSingleParameterInput(
        ReportParameterDefinition $param,
        mixed $appliedValue,
        array $options,
    ): string {
        if ($param->type === ReportParameterType::DateRange) {
            return $this->renderDateRangeInputs($param, $appliedValue);
        }
        if ($this->isSelectParameter($param, $options)) {
            return $this->renderSelectInput($param, $appliedValue, $options);
        }

        $inputType = match ($param->type) {
            ReportParameterType::Date => 'date',
            ReportParameterType::Number => 'number',
            default => 'text',
        };
        $scalarVal = is_scalar($appliedValue) ? (string) $appliedValue : '';

        return sprintf(
            '<div class="col-auto"><label class="form-label form-label-sm mb-1">%s</label>'
            . '<input type="%s" name="%s" value="%s" class="form-control form-control-sm"></div>',
            $this->esc($param->label),
            $inputType,
            $this->esc($param->name),
            $this->esc($scalarVal),
        );
    }

    /** @param array<int|string, mixed> $options */
    private function isSelectParameter(ReportParameterDefinition $param, array $options): bool
    {
        return $options !== [] || in_array($param->type, [
            ReportParameterType::Status,
            ReportParameterType::Picklist,
            ReportParameterType::MultiPicklist,
            ReportParameterType::Entity,
            ReportParameterType::Location,
        ], true);
    }

    private function renderDateRangeInputs(ReportParameterDefinition $param, mixed $appliedValue): string
    {
        $name = $this->esc($param->name);
        $label = $this->esc($param->label);
        $from = is_array($appliedValue) ? (string) ($appliedValue['from'] ?? '') : '';
        $to = is_array($appliedValue) ? (string) ($appliedValue['to'] ?? '') : '';

        return sprintf(
            '<div class="col-auto"><label class="form-label form-label-sm mb-1">%s (From)</label>'
            . '<input type="date" name="%s_from" value="%s" class="form-control form-control-sm"></div>'
            . '<div class="col-auto"><label class="form-label form-label-sm mb-1">%s (To)</label>'
            . '<input type="date" name="%s_to" value="%s" class="form-control form-control-sm"></div>',
            $label,
            $name,
            $this->esc($from),
            $label,
            $name,
            $this->esc($to),
        );
    }

    /** @param array<int|string, mixed> $options */
    private function renderSelectInput(
        ReportParameterDefinition $param,
        mixed $appliedValue,
        array $options,
    ): string {
        $isMulti = $param->type === ReportParameterType::MultiPicklist;
        $selected = $this->normalizeSelectedValues($appliedValue);
        $optsHtml = $isMulti ? '' : '<option value="">-- All --</option>';
        foreach ($options as $optKey => $optEntry) {
            [$val, $optLabel] = $this->extractOptionPair($optKey, $optEntry);
            $selAttr = in_array($val, $selected, true) ? ' selected' : '';
            $optsHtml .= sprintf(
                '<option value="%s"%s>%s</option>',
                $this->esc($val),
                $selAttr,
                $this->esc($optLabel),
            );
        }
        $name = $this->esc($param->name);

        return sprintf(
            '<div class="col-auto"><label class="form-label form-label-sm mb-1">%s</label>'
            . '<select name="%s" class="form-select form-select-sm"%s>%s</select></div>',
            $this->esc($param->label),
            $isMulti ? $name . '[]' : $name,
            $isMulti ? ' multiple' : '',
            $optsHtml,
        );
    }

    /** @return list<string> */
    private function normalizeSelectedValues(mixed $appliedValue): array
    {
        if (is_array($appliedValue)) {
            return array_values(array_map('strval', $appliedValue));
        }
        if ($appliedValue !== null && $appliedValue !== '') {
            return [(string) $appliedValue];
        }

        return [];
    }

    /** @return array{0: string, 1: string} */
    private function extractOptionPair(int|string $key, mixed $entry): array
    {
        if (is_array($entry)) {
            $val = (string) ($entry['value'] ?? $entry['id'] ?? $key);
            return [$val, (string) ($entry['label'] ?? $val)];
        }

        return [(string) $key, is_scalar($entry) ? (string) $entry : (string) $key];
    }

    /**
     * @param list<ReportColumnDefinition> $columns
     * @param list<array<string, mixed>>   $rows
     */
    private function renderBodyRows(array $columns, array $rows): string
    {
        $html = '';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($columns as $col) {
                $alignClass = $this->resolveAlignClass($col->align);
                $formatted = $this->formatCellValue($col, $row[$col->key] ?? null);
                $html .= sprintf('<td class="%s">%s</td>', $alignClass, $this->esc($formatted));
            }
            $html .= '</tr>';
        }

        return $html;
    }

    /**
     * @param list<ReportColumnDefinition>            $columns
     * @param array<string, array<string, int|float>> $summaries
     */
    private function renderSummaryFooter(array $columns, array $summaries): string
    {
        $cells = '';
        foreach ($columns as $idx => $col) {
            $alignClass = $this->resolveAlignClass($col->align);
            $colSummaries = $summaries[$col->key] ?? [];
            if ($colSummaries === []) {
                $label = $idx === 0 ? 'Summary' : '';
                $cells .= sprintf('<th scope="row" class="fw-bold %s">%s</th>', $alignClass, $this->esc($label));
                continue;
            }
            $parts = [];
            foreach ($colSummaries as $metric => $value) {
                $formattedVal = $metric === 'count'
                    ? (string) (int) $value
                    : number_format((float) $value, $col->precision, '.', '');
                $parts[] = strtoupper($metric) . ': ' . $formattedVal;
            }
            $cells .= sprintf(
                '<td class="fw-bold %s" data-summary-col="%s">%s</td>',
                $alignClass,
                $this->esc($col->key),
                $this->esc(implode(' | ', $parts)),
            );
        }

        return '<tfoot class="table-group-divider bg-body-tertiary"><tr>' . $cells . '</tr></tfoot>';
    }

    private function formatCellValue(ReportColumnDefinition $col, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (is_numeric($value)) {
            return match ($col->type) {
                'number', 'currency' => number_format((float) $value, $col->precision, '.', ''),
                'percent'            => number_format((float) $value, $col->precision, '.', '') . '%',
                'integer'            => (string) (int) round((float) $value),
                default              => (string) $value,
            };
        }

        return (string) $value;
    }

    private function resolveAlignClass(string $align): string
    {
        return match ($align) {
            'right' => 'text-end',
            'center' => 'text-center',
            default => 'text-start',
        };
    }

    private function esc(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
