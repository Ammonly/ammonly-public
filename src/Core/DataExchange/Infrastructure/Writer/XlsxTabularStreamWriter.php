<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Infrastructure\Writer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Exception\DataExchangeException;
use ZipArchive;

/**
 * Memory-efficient streaming writer producing standard OpenXML (.xlsx) workbooks.
 * Uses inlineStr XML elements to avoid in-memory string tables and cleans up temporary sheets unconditionally.
 *
 * @package App\Core\DataExchange\Infrastructure\Writer
 */
final class XlsxTabularStreamWriter implements TabularStreamWriterInterface
{
    private const string XML_DECLARATION = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    private const string CELL_OPEN_PREFIX = '      <c r="';

    /** @var resource|null */
    private $tempSheetHandle;

    private string $tempSheetPath;
    private int $currentRowIndex = 0;
    private bool $isClosed = false;

    /**
     * @param string $outputPath Destination XLSX file path.
     */
    public function __construct(private readonly string $outputPath)
    {
        $tempPath = tempnam(sys_get_temp_dir(), 'ammonly_xlsx_');
        if ($tempPath === false) {
            throw new DataExchangeException('Failed to allocate temporary file for XLSX streaming.');
        }

        $this->tempSheetPath = $tempPath;
        $handle = fopen($this->tempSheetPath, 'w+');
        if ($handle === false) {
            $this->cleanupTempSheet();
            throw new DataExchangeException("Failed to open temporary file for writing: {$this->tempSheetPath}");
        }

        $this->tempSheetHandle = $handle;

        fwrite(
            $this->tempSheetHandle,
            self::XML_DECLARATION . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' . "\n"
            . '  <sheetData>' . "\n"
        );
    }

    public function __destruct()
    {
        $this->closeTempSheetHandle();
        $this->cleanupTempSheet();
    }

    /** {@inheritdoc} */
    public function writeHeaders(array $headers): void
    {
        $this->writeRow($headers);
    }

    /** {@inheritdoc} */
    public function writeRow(array $row): void
    {
        if (!is_resource($this->tempSheetHandle)) {
            return;
        }

        $this->currentRowIndex++;
        $rowXml = '    <row r="' . $this->currentRowIndex . '">' . "\n";

        $colIdx = 0;
        foreach ($row as $cellValue) {
            $coord = $this->getCellCoordinate($colIdx, $this->currentRowIndex);
            $rowXml .= $this->buildCellXml($coord, $cellValue);
            $colIdx++;
        }

        $rowXml .= '    </row>' . "\n";
        fwrite($this->tempSheetHandle, $rowXml);
    }

    /** {@inheritdoc} */
    public function close(): void
    {
        if ($this->isClosed) {
            return;
        }

        $this->isClosed = true;
        try {
            if (is_resource($this->tempSheetHandle)) {
                fwrite($this->tempSheetHandle, "  </sheetData>\n</worksheet>\n");
                fflush($this->tempSheetHandle);
                $this->closeTempSheetHandle();
            }

            $this->buildZipPackage();
        } finally {
            $this->closeTempSheetHandle();
            $this->cleanupTempSheet();
        }
    }

    /** {@inheritdoc} */
    public function getMimeType(): string
    {
        return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    }

    /** {@inheritdoc} */
    public function getFileExtension(): string
    {
        return 'xlsx';
    }

    private function closeTempSheetHandle(): void
    {
        if (is_resource($this->tempSheetHandle)) {
            fclose($this->tempSheetHandle);
        }
        $this->tempSheetHandle = null;
    }

    private function cleanupTempSheet(): void
    {
        if ($this->tempSheetPath !== '' && is_file($this->tempSheetPath) && !is_link($this->tempSheetPath)) {
            set_error_handler(static fn(): bool => true);
            try {
                unlink($this->tempSheetPath);
            } finally {
                restore_error_handler();
            }
        }
    }

    /**
     * Assembles the full OpenXML ZIP container package.
     */
    private function buildZipPackage(): void
    {
        $parentDir = dirname($this->outputPath);
        if (
            $this->outputPath === ''
            || !is_dir($parentDir)
            || !is_writable($parentDir)
            || is_dir($this->outputPath)
            || is_link($this->outputPath)
        ) {
            throw new DataExchangeException("Failed to create ZIP package: {$this->outputPath}");
        }

        $zip = new ZipArchive();
        if ($zip->open($this->outputPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new DataExchangeException("Failed to create ZIP package: {$this->outputPath}");
        }

        $contentTypes = self::XML_DECLARATION . "\n"
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' . "\n"
            . '  <Default Extension="rels" '
            . 'ContentType="application/vnd.openxmlformats-package.relationships+xml"/>' . "\n"
            . '  <Default Extension="xml" ContentType="application/xml"/>' . "\n"
            . '  <Override PartName="/xl/workbook.xml" '
            . 'ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' . "\n"
            . '  <Override PartName="/xl/worksheets/sheet1.xml" '
            . 'ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>' . "\n"
            . '</Types>';

        $rootRels = self::XML_DECLARATION . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . "\n"
            . '  <Relationship Id="rId1" '
            . 'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" '
            . 'Target="xl/workbook.xml"/>' . "\n"
            . '</Relationships>';

        $workbookRels = self::XML_DECLARATION . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . "\n"
            . '  <Relationship Id="rId1" '
            . 'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" '
            . 'Target="worksheets/sheet1.xml"/>' . "\n"
            . '</Relationships>';

        $workbookXml = self::XML_DECLARATION . "\n"
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' . "\n"
            . '  <sheets>' . "\n"
            . '    <sheet name="Sheet1" sheetId="1" r:id="rId1"/>' . "\n"
            . '  </sheets>' . "\n"
            . '</workbook>';

        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rootRels);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
        $zip->addFromString('xl/workbook.xml', $workbookXml);
        $zip->addFile($this->tempSheetPath, 'xl/worksheets/sheet1.xml');

        if ($zip->close() !== true) {
            throw new DataExchangeException("Failed to finalize ZIP package: {$this->outputPath}");
        }
    }

    /**
     * Converts a zero-based column and 1-based row index to an A1 cell reference.
     */
    private function getCellCoordinate(int $colIndex, int $rowIndex): string
    {
        $letter = '';
        $temp = $colIndex;
        while ($temp >= 0) {
            $letter = chr($temp % 26 + 65) . $letter;
            $temp = intdiv($temp, 26) - 1;
        }

        return $letter . $rowIndex;
    }

    /**
     * Formats cell XML node with proper typing and formula injection mitigation.
     */
    private function buildCellXml(string $coord, mixed $value): string
    {
        if ($value === null || $value === '') {
            return self::CELL_OPEN_PREFIX . $coord . '"/>' . "\n";
        }

        if (is_int($value) || (is_numeric($value) && !preg_match('/^0\d+/', (string) $value))) {
            return self::CELL_OPEN_PREFIX . $coord . '" t="n"><v>' . (string) $value . '</v></c>' . "\n";
        }

        $str = (string) $value;
        if (in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $str = "'" . $str;
        }

        $escaped = htmlspecialchars($str, ENT_XML1, 'UTF-8');

        return self::CELL_OPEN_PREFIX . $coord . '" t="inlineStr"><is><t>' . $escaped . '</t></is></c>' . "\n";
    }
}
