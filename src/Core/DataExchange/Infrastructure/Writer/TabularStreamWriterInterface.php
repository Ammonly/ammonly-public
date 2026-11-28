<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Infrastructure\Writer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for memory-efficient streaming writers of tabular formats (CSV, XLSX).
 *
 * @package App\Core\DataExchange\Infrastructure\Writer
 */
interface TabularStreamWriterInterface
{
    /**
     * Initializes writer and writes column headers.
     *
     * @param list<string> $headers Column header display titles.
     */
    public function writeHeaders(array $headers): void;

    /**
     * Streams a single data row to output.
     *
     * @param list<mixed> $row Ordered data row cells.
     */
    public function writeRow(array $row): void;

    /**
     * Finalizes file creation and flushes remaining buffers.
     */
    public function close(): void;

    /**
     * HTTP Content-Type for download response.
     */
    public function getMimeType(): string;

    /**
     * Canonical file extension (e.g. csv, xlsx).
     */
    public function getFileExtension(): string;
}
