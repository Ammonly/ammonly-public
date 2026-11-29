<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Immutable descriptor of a generated CSV or OpenXML XLSX analytical report file.
 *
 * @package App\Core\AnalyticalReports\Domain\Model
 */
final readonly class AnalyticalReportExportFile
{
    /**
     * @param string                                  $filePath  Absolute path to generated export file.
     * @param string                                  $fileName  Safe download filename with extension.
     * @param string                                  $mimeType  HTTP Content-Type header value.
     * @param string                                  $extension File extension (`csv` or `xlsx`).
     * @param int                                     $rowCount  Number of data rows written.
     * @param array<string, array<string, int|float>> $summaries Computed column summaries included in export.
     */
    public function __construct(
        public string $filePath,
        public string $fileName,
        public string $mimeType,
        public string $extension,
        public int $rowCount,
        public array $summaries = [],
    ) {
    }
}
