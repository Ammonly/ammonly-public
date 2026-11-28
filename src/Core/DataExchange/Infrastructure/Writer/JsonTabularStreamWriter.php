<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Infrastructure\Writer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Exception\DataExchangeException;

/**
 * Memory-efficient streaming JSON writer for tabular CRUD exports.
 *
 * @package App\Core\DataExchange\Infrastructure\Writer
 */
final class JsonTabularStreamWriter implements TabularStreamWriterInterface
{
    private const int JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /** @var resource|null */
    private $handle = null;

    /** @var list<string> */
    private array $headers = [];

    private bool $headersWritten = false;
    private int $rowCount = 0;
    private bool $closed = false;

    public function __construct(string $filePath)
    {
        $res = $this->openWritableStream($filePath);
        if ($res === null) {
            throw new DataExchangeException(sprintf('Unable to open JSON export target for writing: %s', $filePath));
        }
        $this->handle = $res;
    }

    public function writeHeaders(array $headers): void
    {
        if ($this->handle === null || $this->headersWritten) {
            return;
        }

        $this->headers = array_values($headers);
        $colsJson = (string) json_encode($this->headers, self::JSON_FLAGS);
        fwrite(
            $this->handle,
            "{\n  \"format\": \"AmmonlyTabularExport\",\n  \"columns\": {$colsJson},\n  \"rows\": ["
        );
        $this->headersWritten = true;
    }

    public function writeRow(array $row): void
    {
        if ($this->handle === null) {
            return;
        }
        if (!$this->headersWritten) {
            $this->writeHeaders([]);
        }

        $assoc = [];
        foreach ($row as $idx => $cell) {
            $key = $this->headers[$idx] ?? ('col_' . $idx);
            $assoc[$key] = is_scalar($cell) || $cell === null ? (string) ($cell ?? '') : json_encode($cell);
        }

        $prefix = $this->rowCount === 0 ? "\n    " : ",\n    ";
        fwrite($this->handle, $prefix . (string) json_encode($assoc, self::JSON_FLAGS));
        $this->rowCount++;
    }

    public function close(): void
    {
        if ($this->closed || $this->handle === null) {
            return;
        }
        if (!$this->headersWritten) {
            $this->writeHeaders([]);
        }

        $suffix = $this->rowCount > 0 ? "\n  ]\n}\n" : "]\n}\n";
        fwrite($this->handle, $suffix);
        fclose($this->handle);
        $this->handle = null;
        $this->closed = true;
    }

    public function getMimeType(): string
    {
        return 'application/json; charset=UTF-8';
    }

    public function getFileExtension(): string
    {
        return 'json';
    }

    /** @return resource|null */
    private function openWritableStream(string $filePath)
    {
        $parentDir = dirname($filePath);
        if (
            $filePath === ''
            || !is_dir($parentDir)
            || !is_writable($parentDir)
            || is_dir($filePath)
            || is_link($filePath)
        ) {
            return null;
        }

        set_error_handler(static fn(): bool => true);
        try {
            $res = fopen($filePath, 'wb');
        } finally {
            restore_error_handler();
        }

        return is_resource($res) ? $res : null;
    }
}
