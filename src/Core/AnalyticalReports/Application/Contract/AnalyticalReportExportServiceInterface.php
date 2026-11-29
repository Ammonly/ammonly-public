<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Application\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\AnalyticalReports\Domain\Model\AnalyticalReportExportFile;
use App\Core\AnalyticalReports\Domain\Model\AnalyticalReportResult;
use App\Core\Engine\Domain\Model\PermissionContext;

/**
 * Application contract for exporting analytical report results to native CSV and OpenXML XLSX files.
 *
 * @package App\Core\AnalyticalReports\Application\Contract
 */
interface AnalyticalReportExportServiceInterface
{
    /**
     * Writes an executed analytical report result to a CSV or XLSX file.
     */
    public function exportResult(
        AnalyticalReportResult $result,
        string $format,
        ?string $outputPath = null,
        bool $includeSummaries = true,
    ): AnalyticalReportExportFile;

    /**
     * Executes a report by key and exports it to CSV or XLSX.
     *
     * @param array<string, mixed> $rawParams
     */
    public function exportByKey(
        string $reportKey,
        array $rawParams,
        string $format,
        PermissionContext $context,
        ?string $outputPath = null,
        bool $includeSummaries = true,
    ): AnalyticalReportExportFile;
}
