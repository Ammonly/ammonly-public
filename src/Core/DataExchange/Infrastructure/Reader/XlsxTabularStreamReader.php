<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Infrastructure\Reader;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Exception\DataExchangeException;
use Generator;
use XMLReader;
use ZipArchive;

/**
 * Memory-efficient zero-buffering streaming reader for Microsoft Excel (.xlsx) OpenXML workbooks.
 *
 * Preserves sparse OpenXML cell coordinates (`r="C2"`), decodes XML entities natively, enforces
 * shared-strings and zip-bomb bounds, and rejects XML DOCTYPE/ENTITY declarations.
 *
 * @package App\Core\DataExchange\Infrastructure\Reader
 */
final class XlsxTabularStreamReader implements TabularStreamReaderInterface
{
    public const int MAX_SHARED_STRINGS = 500000;
    public const int MAX_SHARED_STRINGS_BYTES = 33554432; // 32 MB shared strings heap ceiling

    private const int MAX_XML_ENTRY_BYTES = 67108864; // 64 MB uncompressed XML stream ceiling
    private const int MAX_COMPRESSION_RATIO = 100;
    private const int MAX_COLUMN_INDEX = 16383; // Excel maximum column XFD (0-indexed)
    private const string SHEET_ENTRY = 'xl/worksheets/sheet1.xml';
    private const string SHARED_STRINGS_ENTRY = 'xl/sharedStrings.xml';

    public function __construct(
        private readonly int $maxSharedStrings = self::MAX_SHARED_STRINGS,
        private readonly int $maxSharedStringsBytes = self::MAX_SHARED_STRINGS_BYTES,
    ) {
    }

    /** {@inheritdoc} */
    public function supports(string $filePath): bool
    {
        return strtolower(pathinfo($filePath, PATHINFO_EXTENSION)) === 'xlsx';
    }

    /** {@inheritdoc} */
    public function getHeaders(string $filePath): array
    {
        foreach ($this->iterateRows($filePath) as $row) {
            return array_keys($row);
        }

        return [];
    }

    /** {@inheritdoc} */
    public function getSampleRows(string $filePath, int $limit = 3): array
    {
        $sample = [];
        $count = 0;

        foreach ($this->iterateRows($filePath) as $row) {
            $sample[] = $row;
            $count++;
            if ($count >= $limit) {
                break;
            }
        }

        return $sample;
    }

    /** {@inheritdoc} */
    public function iterateRows(string $filePath): Generator
    {
        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new DataExchangeException("Failed to open XLSX workbook: {$filePath}");
        }

        $reader = null;
        $sharedStrings = [];
        $headers = [];

        try {
            if ($zip->locateName(self::SHEET_ENTRY) === false) {
                return;
            }

            $sharedStrings = $this->loadSharedStrings($zip, $filePath);
            $reader = $this->openZipEntryReader($zip, $filePath, self::SHEET_ENTRY);
            if ($reader === null) {
                return;
            }

            $rowNum = 0;
            while ($reader->read()) {
                $this->assertSafeXmlNode($reader);
                if ($reader->nodeType !== XMLReader::ELEMENT || $reader->name !== 'row') {
                    continue;
                }

                $rowValues = $this->readRowCells($reader, $sharedStrings);
                $rowNum++;

                if ($rowNum === 1) {
                    $headers = array_values(array_map('trim', $rowValues));
                    unset($rowValues);
                    continue;
                }
                if ($headers === []) {
                    unset($rowValues);
                    continue;
                }

                yield $rowNum => $this->mapRowToHeaders($headers, $rowValues);
                unset($rowValues);
            }
        } finally {
            $reader?->close();
            $zip->close();
            unset($sharedStrings, $headers, $reader);
        }
    }

    /**
     * @param list<string> $headers
     * @param list<string> $rowValues
     * @return array<string, string>
     */
    private function mapRowToHeaders(array $headers, array $rowValues): array
    {
        $mapped = [];
        foreach ($headers as $idx => $headerKey) {
            if ($headerKey === '') {
                continue;
            }
            $mapped[$headerKey] = $rowValues[$idx] ?? '';
        }

        return $mapped;
    }

    /**
     * Opens a streaming XMLReader over a ZIP member without extracting full XML into memory.
     */
    private function openZipEntryReader(ZipArchive $zip, string $filePath, string $entryName): ?XMLReader
    {
        $this->assertEntrySizeWithinLimit($zip, $entryName);

        $realPath = realpath($filePath);
        $targetPath = is_string($realPath) ? $realPath : $filePath;
        $zipUri = 'zip://' . str_replace('\\', '/', $targetPath) . '#' . $entryName;

        $opened = $this->tryOpenZipUri($zipUri);
        if ($opened !== null) {
            return $opened;
        }

        $xmlContent = $zip->getFromName($entryName, self::MAX_XML_ENTRY_BYTES);
        if ($xmlContent === false) {
            return null;
        }

        $fallback = new XMLReader();
        $ok = $fallback->XML($xmlContent, null, LIBXML_NONET | LIBXML_COMPACT);
        unset($xmlContent);

        return $ok ? $fallback : null;
    }

    private function tryOpenZipUri(string $zipUri): ?XMLReader
    {
        $prevLibxml = libxml_use_internal_errors(true);
        set_error_handler(static fn(): bool => true);
        try {
            $opened = XMLReader::open($zipUri, null, LIBXML_NONET | LIBXML_COMPACT);
        } finally {
            restore_error_handler();
            libxml_clear_errors();
            libxml_use_internal_errors($prevLibxml);
        }

        return $opened instanceof XMLReader ? $opened : null;
    }

    private function assertEntrySizeWithinLimit(ZipArchive $zip, string $entryName): void
    {
        $stat = $zip->statName($entryName);
        if (!is_array($stat)) {
            return;
        }

        $uncompressed = (int) ($stat['size'] ?? 0);
        $compressed = (int) ($stat['comp_size'] ?? 0);
        if ($uncompressed > self::MAX_XML_ENTRY_BYTES) {
            throw new DataExchangeException(
                sprintf('XLSX XML entry "%s" exceeds maximum uncompressed limit of 64 MB.', $entryName)
            );
        }

        if ($compressed > 0 && $uncompressed > 1048576 && ($uncompressed / $compressed) > self::MAX_COMPRESSION_RATIO) {
            throw new DataExchangeException(
                sprintf('Potential XLSX zip-bomb compression ratio detected in "%s".', $entryName)
            );
        }
    }

    /**
     * Streams and indexes the shared strings table with XML entity decoding and entry/memory ceilings.
     *
     * @return list<string>
     */
    private function loadSharedStrings(ZipArchive $zip, string $filePath): array
    {
        if ($zip->locateName(self::SHARED_STRINGS_ENTRY) === false) {
            return [];
        }

        $xml = $this->openZipEntryReader($zip, $filePath, self::SHARED_STRINGS_ENTRY);
        if ($xml === null) {
            return [];
        }

        $strings = [];
        $count = 0;
        $totalBytes = 0;
        try {
            while ($xml->read()) {
                $this->assertSafeXmlNode($xml);
                if ($xml->nodeType !== XMLReader::ELEMENT || $xml->name !== 'si') {
                    continue;
                }

                $decoded = $xml->readString();
                $count++;
                $totalBytes += strlen($decoded);
                if ($count > $this->maxSharedStrings || $totalBytes > $this->maxSharedStringsBytes) {
                    throw new DataExchangeException(
                        'XLSX shared strings table exceeds maximum allowed entry or memory limit.'
                    );
                }
                $strings[] = $decoded;
            }
        } finally {
            $xml->close();
        }

        return $strings;
    }

    /**
     * Extracts values of all cells in a single OpenXML row, filling skipped sparse columns with `''`.
     *
     * @param list<string> $sharedStrings
     * @return list<string>
     */
    private function readRowCells(XMLReader $reader, array $sharedStrings): array
    {
        $cells = [];
        $nextIdx = 0;
        $rowSubtree = $reader->readOuterXml();

        $cellXml = new XMLReader();
        $cellXml->XML($rowSubtree, null, LIBXML_NONET | LIBXML_COMPACT);
        unset($rowSubtree);

        try {
            while ($cellXml->read()) {
                if ($cellXml->nodeType !== XMLReader::ELEMENT || $cellXml->name !== 'c') {
                    continue;
                }

                $colIdx = $this->parseColumnIndex($cellXml->getAttribute('r')) ?? $nextIdx;
                if ($colIdx > self::MAX_COLUMN_INDEX) {
                    throw new DataExchangeException('XLSX cell coordinate exceeds maximum supported column index.');
                }
                while (count($cells) < $colIdx) {
                    $cells[] = '';
                }

                $rawVal = CsvTabularStreamReader::stripFormulaEscape(
                    $this->resolveCellValue($cellXml, $sharedStrings)
                );
                $cells[$colIdx] = trim($rawVal);
                $nextIdx = $colIdx + 1;
            }
        } finally {
            $cellXml->close();
        }

        return $cells;
    }

    /** @param list<string> $sharedStrings */
    private function resolveCellValue(XMLReader $cellXml, array $sharedStrings): string
    {
        if ($cellXml->isEmptyElement) {
            return '';
        }

        $type = $cellXml->getAttribute('t');
        $val = $this->extractInnerCellValue($cellXml);
        if ($type === 's' && is_numeric($val) && isset($sharedStrings[(int) $val])) {
            return $sharedStrings[(int) $val];
        }

        return $val;
    }

    private function extractInnerCellValue(XMLReader $cellXml): string
    {
        while ($cellXml->read()) {
            if (
                $cellXml->nodeType === XMLReader::ELEMENT
                && ($cellXml->name === 'v' || $cellXml->name === 't' || $cellXml->name === 'is')
            ) {
                return $cellXml->readString();
            }
            if ($cellXml->nodeType === XMLReader::END_ELEMENT && $cellXml->name === 'c') {
                break;
            }
        }

        return '';
    }

    /**
     * Converts an OpenXML cell coordinate (e.g. `A2`, `D2`, `AA5`) into a zero-based column index.
     */
    private function parseColumnIndex(?string $cellRef): ?int
    {
        if ($cellRef === null || preg_match('/^([A-Z]+)\d+$/i', trim($cellRef), $matches) !== 1) {
            return null;
        }

        $letters = strtoupper($matches[1]);
        $index = 0;
        $length = strlen($letters);
        for ($i = 0; $i < $length; $i++) {
            $index = ($index * 26) + (ord($letters[$i]) - 64);
        }

        return $index - 1;
    }

    private function assertSafeXmlNode(XMLReader $reader): void
    {
        if (
            $reader->nodeType === XMLReader::DOC_TYPE
            || $reader->nodeType === XMLReader::ENTITY_REF
            || $reader->nodeType === XMLReader::ENTITY
        ) {
            throw new DataExchangeException('XML DOCTYPE and ENTITY declarations are forbidden in XLSX workbook.');
        }
    }
}
