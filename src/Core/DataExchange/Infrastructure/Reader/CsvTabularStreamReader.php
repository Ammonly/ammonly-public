<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Infrastructure\Reader;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Exception\DataExchangeException;
use App\Core\Security\Sanitizer\GlobalInputSanitizer;
use Generator;

/**
 * High-performance streaming reader for CSV and delimited TXT files with auto-detection.
 *
 * @package App\Core\DataExchange\Infrastructure\Reader
 */
final class CsvTabularStreamReader implements TabularStreamReaderInterface
{
    private const array CANDIDATE_DELIMITERS = [',', ';', "\t", '|'];

    /** {@inheritdoc} */
    public function supports(string $filePath): bool
    {
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        return in_array($ext, ['csv', 'txt'], true);
    }

    /** {@inheritdoc} */
    public function getHeaders(string $filePath): array
    {
        $handle = $this->openFile($filePath);
        try {
            $delimiter = $this->detectDelimiter($filePath);
            $rawRow = fgetcsv($handle, 0, $delimiter, '"', '');
            if ($rawRow === false || $this->isEmptyRow($rawRow)) {
                return [];
            }

            // Strip UTF-8 BOM on first column header
            $rawRow[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $rawRow[0]);

            $headers = [];
            foreach ($rawRow as $idx => $header) {
                $trimmed = trim((string) $header);
                $headers[] = $trimmed !== '' ? $trimmed : 'Column_' . ($idx + 1);
            }

            return $headers;
        } finally {
            fclose($handle);
        }
    }

    /** {@inheritdoc} */
    public function getSampleRows(string $filePath, int $limit = 3): array
    {
        $sample = [];
        $headers = $this->getHeaders($filePath);
        if (empty($headers)) {
            return [];
        }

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
        $headers = $this->getHeaders($filePath);
        if (empty($headers)) {
            return;
        }

        $handle = $this->openFile($filePath);
        $delimiter = $this->detectDelimiter($filePath);

        try {
            // Skip header line
            fgetcsv($handle, 0, $delimiter, '"', '');

            $rowNum = 2; // 1-indexed data row (row 1 was header)
            while (($raw = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                if ($this->isEmptyRow($raw)) {
                    $rowNum++;
                    continue;
                }

                $mapped = [];
                foreach ($headers as $idx => $headerKey) {
                    $val = self::stripFormulaEscape((string) ($raw[$idx] ?? ''));
                    $mapped[$headerKey] = $this->normalizeEncoding($val);
                }

                yield $rowNum => $mapped;
                $rowNum++;
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Auto-detects column delimiter by inspecting the first line.
     */
    private function detectDelimiter(string $filePath): string
    {
        $handle = $this->openFile($filePath);
        try {
            $firstLine = (string) fgets($handle);
            if ($firstLine === '') {
                return ',';
            }

            $bestDelimiter = ',';
            $maxColumns = 0;

            foreach (self::CANDIDATE_DELIMITERS as $del) {
                $cols = count(str_getcsv($firstLine, $del, '"', ''));
                if ($cols > $maxColumns) {
                    $maxColumns = $cols;
                    $bestDelimiter = $del;
                }
            }

            return $bestDelimiter;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Opens file handle with error checking.
     *
     * @return resource File handle.
     */
    private function openFile(string $filePath)
    {
        if (!file_exists($filePath) || !is_readable($filePath)) {
            throw new DataExchangeException("Cannot read source file: {$filePath}");
        }

        $handle = fopen($filePath, 'r');
        if ($handle === false) {
            throw new DataExchangeException("Failed to open file stream: {$filePath}");
        }

        return $handle;
    }

    /**
     * Checks if entire CSV row contains only blank/null cells.
     *
     * @param list<string|null> $row Raw row array.
     */
    private function isEmptyRow(array $row): bool
    {
        return array_all(
            $row,
            static fn(?string $cell): bool => $cell === null || trim($cell) === ''
        );
    }

    /**
     * Strips the single-quote formula neutralization prefix written by CsvTabularStreamWriter / XlsxTabularStreamWriter
     * when guarding a formula trigger character or a signed number (e.g. `+48...`).
     */
    public static function stripFormulaEscape(string $value): string
    {
        if (
            strlen($value) > 1
            && $value[0] === "'"
            && in_array($value[1], ['=', '+', '-', '@', "\t", "\r"], true)
        ) {
            return substr($value, 1);
        }

        return $value;
    }

    /**
     * Converts Windows-1250 or ISO-8859-2 to clean UTF-8 and sanitizes control characters.
     */
    private function normalizeEncoding(string $value): string
    {
        if (mb_check_encoding($value, 'UTF-8')) {
            return GlobalInputSanitizer::sanitizeString($value);
        }

        $converted = mb_convert_encoding($value, 'UTF-8', ['Windows-1250', 'ISO-8859-2', 'ISO-8859-1']);
        $utf8 = is_string($converted) && $converted !== '' ? $converted : $value;

        return GlobalInputSanitizer::sanitizeString($utf8);
    }
}
