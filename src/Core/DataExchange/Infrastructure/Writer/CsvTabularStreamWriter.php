<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Infrastructure\Writer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Exception\DataExchangeException;

/**
 * Streaming CSV writer featuring Excel UTF-8 BOM and CSV Formula Injection mitigation.
 *
 * @package App\Core\DataExchange\Infrastructure\Writer
 */
final class CsvTabularStreamWriter implements TabularStreamWriterInterface
{
    /** @var resource */
    private $stream;

    /**
     * CsvTabularStreamWriter constructor.
     *
     * @param string $outputPath Destination file path or stream URI.
     * @param string $delimiter  Cell delimiter character.
     * @param bool   $includeBom Prepend UTF-8 BOM for MS Excel compatibility.
     */
    public function __construct(
        private readonly string $outputPath,
        private readonly string $delimiter = ',',
        private readonly bool $includeBom = true
    ) {
        $handle = fopen($this->outputPath, 'w');
        if ($handle === false) {
            throw new DataExchangeException("Failed to open output stream: {$this->outputPath}");
        }
        $this->stream = $handle;

        if ($this->includeBom) {
            fwrite($this->stream, "\xEF\xBB\xBF");
        }
    }

    /** {@inheritdoc} */
    public function writeHeaders(array $headers): void
    {
        $sanitized = array_map([$this, 'sanitizeCell'], $headers);
        fputcsv($this->stream, $sanitized, $this->delimiter, '"', '');
    }

    /** {@inheritdoc} */
    public function writeRow(array $row): void
    {
        $sanitized = array_map([$this, 'sanitizeCell'], $row);
        fputcsv($this->stream, $sanitized, $this->delimiter, '"', '');
    }

    /** {@inheritdoc} */
    public function close(): void
    {
        if (is_resource($this->stream)) {
            fflush($this->stream);
            fclose($this->stream);
        }
    }

    /** {@inheritdoc} */
    public function getMimeType(): string
    {
        return 'text/csv; charset=UTF-8';
    }

    /** {@inheritdoc} */
    public function getFileExtension(): string
    {
        return 'csv';
    }

    /**
     * Mitigates CSV formula injection attacks by prefixing vulnerable formula characters.
     */
    private function sanitizeCell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        $str = (string) $value;
        $isNumeric = preg_match('/^[+-]?\d+(?:[.,]\d+)?$/', $str) === 1;
        $needsPrefix = $str !== '' && !$isNumeric && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true);

        return $needsPrefix ? "'" . $str : $str;
    }
}
