<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\AnalyticalReports\Application\Contract\AnalyticalReportEngineInterface;
use App\Core\AnalyticalReports\Application\Contract\AnalyticalReportExportServiceInterface;
use App\Core\AnalyticalReports\Domain\Exception\AnalyticalReportException;
use App\Core\AnalyticalReports\Domain\Model\AnalyticalReportExportFile;
use App\Core\AnalyticalReports\Domain\Model\AnalyticalReportResult;
use App\Core\AnalyticalReports\Domain\Model\ReportColumnDefinition;
use App\Core\AnalyticalReports\Domain\Model\ReportSummaryType;
use App\Core\Database\MultiDbRouter;
use App\Core\DataExchange\Infrastructure\Writer\CsvTabularStreamWriter;
use App\Core\DataExchange\Infrastructure\Writer\TabularStreamWriterInterface;
use App\Core\DataExchange\Infrastructure\Writer\XlsxTabularStreamWriter;
use App\Core\Engine\Domain\Model\PermissionContext;
use Exception;

/**
 * Exports `AnalyticalReportResult` datasets to native **CSV** (UTF-8 BOM + formula injection guard)
 * and **XLSX** (pure OpenXML `.xlsx` ZIP/XML workbook) including automatic column summary rows.
 *
 * @package App\Core\AnalyticalReports\Application\Service
 */
final readonly class AnalyticalReportExportService implements AnalyticalReportExportServiceInterface
{
    public function __construct(
        private ?AnalyticalReportEngineInterface $reportEngine = null,
        private ?string $exportDirectory = null,
    ) {
    }

    /** {@inheritdoc} */
    public function exportResult(
        AnalyticalReportResult $result,
        string $format,
        ?string $outputPath = null,
        bool $includeSummaries = true,
    ): AnalyticalReportExportFile {
        $normalizedFormat = strtolower(trim($format));
        if (!in_array($normalizedFormat, ['csv', 'xlsx'], true)) {
            throw new AnalyticalReportException(
                sprintf('Unsupported analytical report export format "%s". Allowed: csv, xlsx.', $format)
            );
        }

        $targetPath = $outputPath ?? $this->allocateOutputPath($result->report->key, $normalizedFormat);
        $writer = $this->createWriter($normalizedFormat, $targetPath);
        $succeeded = false;

        try {
            $headers = array_map(static fn(ReportColumnDefinition $c): string => $c->label, $result->columns);
            $writer->writeHeaders($headers);

            foreach ($result->rows as $row) {
                $writer->writeRow($this->buildOrderedRowCells($result->columns, $row));
            }

            if ($includeSummaries && $result->summaries !== []) {
                foreach ($this->buildSummaryRows($result->columns, $result->summaries) as $summaryRow) {
                    $writer->writeRow($summaryRow);
                }
            }
            $succeeded = true;
        } finally {
            try {
                $writer->close();
            } catch (Exception $closeEx) {
                if ($succeeded) {
                    $this->cleanupFailedExportPath($targetPath);
                    throw $closeEx;
                }
            }
            if (!$succeeded) {
                $this->cleanupFailedExportPath($targetPath);
            }
        }

        $safeSlug = (string) preg_replace('/[^a-zA-Z0-9_-]/', '_', $result->report->key);

        return new AnalyticalReportExportFile(
            filePath: $targetPath,
            fileName: $safeSlug . '_' . date('Ymd_His') . '.' . $writer->getFileExtension(),
            mimeType: $writer->getMimeType(),
            extension: $writer->getFileExtension(),
            rowCount: $result->totalRows,
            summaries: $result->summaries,
        );
    }

    /** {@inheritdoc} */
    public function exportByKey(
        string $reportKey,
        array $rawParams,
        string $format,
        PermissionContext $context,
        ?string $outputPath = null,
        bool $includeSummaries = true,
    ): AnalyticalReportExportFile {
        if ($this->reportEngine === null) {
            throw new AnalyticalReportException('Report engine is required to execute exportByKey().');
        }
        $engine = $this->reportEngine;
        if ($engine instanceof AnalyticalReportEngine) {
            $engine->assertExportAllowed($reportKey, $context);

            return MultiDbRouter::withStatementTimeoutDisabled(
                $engine->getPdo(),
                fn(): AnalyticalReportExportFile => $this->exportResult(
                    $engine->execute($reportKey, $rawParams, $context),
                    $format,
                    $outputPath,
                    $includeSummaries,
                ),
            );
        }

        $result = $engine->execute($reportKey, $rawParams, $context);

        return $this->exportResult($result, $format, $outputPath, $includeSummaries);
    }

    private function cleanupFailedExportPath(string $targetPath): void
    {
        if ($targetPath !== '' && is_file($targetPath)) {
            unlink($targetPath);
        }
    }

    private function createWriter(string $format, string $outputPath): TabularStreamWriterInterface
    {
        return $format === 'xlsx'
            ? new XlsxTabularStreamWriter($outputPath)
            : new CsvTabularStreamWriter($outputPath);
    }

    private function allocateOutputPath(string $reportKey, string $extension): string
    {
        $baseDir = $this->exportDirectory ?? sys_get_temp_dir();
        if (!is_dir($baseDir) && !mkdir($baseDir, 0775, true) && !is_dir($baseDir)) {
            throw new AnalyticalReportException('Unable to create temporary directory for report export.');
        }

        $safeSlug = (string) preg_replace('/[^a-zA-Z0-9_-]/', '_', $reportKey);
        $token = bin2hex(random_bytes(8));

        return rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR . "report_{$safeSlug}_{$token}.{$extension}";
    }

    /**
     * @param list<ReportColumnDefinition> $columns
     * @param array<string, mixed>         $row
     * @return list<mixed>
     */
    private function buildOrderedRowCells(array $columns, array $row): array
    {
        $cells = [];
        foreach ($columns as $col) {
            $val = $row[$col->key] ?? null;
            if ($val !== null && is_numeric($val) && in_array($col->type, ['number', 'currency', 'percent'], true)) {
                $cells[] = round((float) $val, $col->precision);
            } elseif ($val !== null && is_numeric($val) && $col->type === 'integer') {
                $cells[] = (int) round((float) $val);
            } else {
                $cells[] = $val;
            }
        }

        return $cells;
    }

    /**
     * Builds one summary row per distinct summary metric (`SUM`, `AVG`, `COUNT`, `MIN`, `MAX`)
     * so numeric totals remain genuine numbers (`t="n"`) inside OpenXML XLSX worksheets.
     *
     * @param list<ReportColumnDefinition>            $columns
     * @param array<string, array<string, int|float>> $summaries
     * @return list<list<mixed>>
     */
    private function buildSummaryRows(array $columns, array $summaries): array
    {
        $activeMetrics = [];
        foreach ($columns as $col) {
            foreach ($col->summaries as $summaryType) {
                if (!in_array($summaryType, $activeMetrics, true)) {
                    $activeMetrics[] = $summaryType;
                }
            }
        }

        $rows = [];
        foreach ($activeMetrics as $metric) {
            $row = [];
            foreach ($columns as $idx => $col) {
                $metricVal = $summaries[$col->key][$metric->value] ?? null;
                if ($metricVal !== null) {
                    $row[] = $metricVal;
                } elseif ($idx === 0) {
                    $row[] = 'Summary (' . strtoupper($metric->value) . ')';
                } else {
                    $row[] = '';
                }
            }
            $rows[] = $row;
        }

        return $rows;
    }
}
