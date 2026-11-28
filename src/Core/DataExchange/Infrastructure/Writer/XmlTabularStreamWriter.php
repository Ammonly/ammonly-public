<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Infrastructure\Writer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Exception\DataExchangeException;

/**
 * Memory-efficient streaming XML writer for tabular CRUD exports.
 *
 * @package App\Core\DataExchange\Infrastructure\Writer
 */
final class XmlTabularStreamWriter implements TabularStreamWriterInterface
{
    /** @var resource|null */
    private $handle = null;

    /** @var list<string> */
    private array $headers = [];

    private bool $headersWritten = false;
    private bool $closed = false;

    public function __construct(string $filePath)
    {
        $res = $this->openWritableStream($filePath);
        if ($res === null) {
            throw new DataExchangeException(sprintf('Unable to open XML export target for writing: %s', $filePath));
        }
        $this->handle = $res;
    }

    public function writeHeaders(array $headers): void
    {
        if ($this->handle === null || $this->headersWritten) {
            return;
        }

        $this->headers = array_values($headers);
        $xmlPreamble = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<records format=\"AmmonlyTabularExport\">\n";
        fwrite($this->handle, $xmlPreamble);
        fwrite($this->handle, "  <columns>\n");
        foreach ($this->headers as $col) {
            fwrite($this->handle, '    <column>' . $this->escapeXml($col) . "</column>\n");
        }
        fwrite($this->handle, "  </columns>\n  <rows>\n");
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

        fwrite($this->handle, "    <record>\n");
        foreach ($row as $idx => $cell) {
            $colName = $this->headers[$idx] ?? ('col_' . $idx);
            $val = is_scalar($cell) || $cell === null ? (string) ($cell ?? '') : (string) json_encode($cell);
            fwrite(
                $this->handle,
                '      <field name="' . $this->escapeXml($colName) . '">' . $this->escapeXml($val) . "</field>\n"
            );
        }
        fwrite($this->handle, "    </record>\n");
    }

    public function close(): void
    {
        if ($this->closed || $this->handle === null) {
            return;
        }
        if (!$this->headersWritten) {
            $this->writeHeaders([]);
        }

        fwrite($this->handle, "  </rows>\n</records>\n");
        fclose($this->handle);
        $this->handle = null;
        $this->closed = true;
    }

    public function getMimeType(): string
    {
        return 'application/xml; charset=UTF-8';
    }

    public function getFileExtension(): string
    {
        return 'xml';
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

    private function escapeXml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
