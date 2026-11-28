<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Infrastructure\Reader;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Generator;

/**
 * Contract for memory-efficient streaming readers of tabular file formats (CSV, XLSX, TXT).
 *
 * @package App\Core\DataExchange\Infrastructure\Reader
 */
interface TabularStreamReaderInterface
{
    /**
     * Determines whether the reader supports the specified file type.
     *
     * @param string $filePath Path to candidate file.
     * @return bool True if supported.
     */
    public function supports(string $filePath): bool;

    /**
     * Extracts column header names from the first data row.
     *
     * @param string $filePath Path to source file.
     * @return list<string> Ordered list of header column names.
     */
    public function getHeaders(string $filePath): array;

    /**
     * Retrieves up to $limit preview rows mapped to header keys.
     *
     * @param string $filePath Path to source file.
     * @param int    $limit    Maximum sample rows to retrieve (default 3).
     * @return list<array<string, string>> Sample data rows.
     */
    public function getSampleRows(string $filePath, int $limit = 3): array;

    /**
     * Iterates through data rows one-by-one via PHP Generator.
     *
     * @param string $filePath Path to source file.
     * @return Generator<int, array<string, string>> Yields 1-indexed row number and associative row data.
     */
    public function iterateRows(string $filePath): Generator;
}
