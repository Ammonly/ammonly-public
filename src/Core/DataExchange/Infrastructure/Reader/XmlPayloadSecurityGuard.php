<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Infrastructure\Reader;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;
use XMLReader;

/**
 * Enforces XML upload byte caps, UTF-16/UTF-32 BOM/encoding rejection, and streaming XMLReader
 * DOCTYPE/ENTITY node blocking to prevent XXE and memory exhaustion attacks.
 *
 * @package App\Core\DataExchange\Infrastructure\Reader
 */
final readonly class XmlPayloadSecurityGuard
{
    public const int MAX_XML_BYTES = 16777216; // 16 MB ceiling

    private const string ERR_XXE_FORBIDDEN = 'XML DOCTYPE and ENTITY declarations are forbidden.';
    private const string ERR_UTF16_FORBIDDEN = 'Unsupported UTF-16/UTF-32 XML encoding is forbidden.';
    private const string ERR_INVALID_XML = 'Invalid XML import payload.';
    private const string ERR_UNREADABLE = 'Import file is unreadable.';
    private const string ERR_EMPTY_FILE = 'Import file is empty.';

    public function __construct(
        private int $maxXmlBytes = self::MAX_XML_BYTES
    ) {
    }

    /**
     * Validates a staged XML file before parsing or reading into memory.
     *
     * @throws InvalidArgumentException When file is unreadable, oversized, UTF-16/UTF-32, or contains XXE nodes.
     */
    public function assertSafeXmlFile(string $filePath): void
    {
        if (!is_file($filePath) || is_link($filePath) || !is_readable($filePath)) {
            throw new InvalidArgumentException(self::ERR_UNREADABLE);
        }

        $size = filesize($filePath);
        if ($size === false || $size === 0) {
            throw new InvalidArgumentException(self::ERR_EMPTY_FILE);
        }
        if ($size > $this->maxXmlBytes) {
            throw new InvalidArgumentException(
                sprintf('XML import file exceeds maximum allowed size (%d bytes).', $this->maxXmlBytes)
            );
        }

        $this->assertUtf8HeaderSafe($filePath);
        $this->scanXmlFileNodes($filePath);
    }

    /**
     * Validates an already-loaded XML string against size, UTF-16/UTF-32 encoding, and XXE nodes.
     *
     * @throws InvalidArgumentException When payload is empty, oversized, UTF-16/UTF-32, or contains XXE nodes.
     */
    public function assertSafeXmlString(string $rawXml): void
    {
        $len = strlen($rawXml);
        if ($len === 0) {
            throw new InvalidArgumentException(self::ERR_EMPTY_FILE);
        }
        if ($len > $this->maxXmlBytes) {
            throw new InvalidArgumentException(
                sprintf('XML import payload exceeds maximum allowed size (%d bytes).', $this->maxXmlBytes)
            );
        }

        $this->assertNoWideEncodingBytes($rawXml);
        if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $rawXml) === 1) {
            throw new InvalidArgumentException(self::ERR_XXE_FORBIDDEN);
        }

        $reader = new XMLReader();
        $prev = libxml_use_internal_errors(true);
        try {
            if (!$reader->XML($rawXml, null, LIBXML_NONET | LIBXML_COMPACT)) {
                throw new InvalidArgumentException(self::ERR_INVALID_XML);
            }
            $this->assertReaderHasNoForbiddenNodes($reader);
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    private function assertUtf8HeaderSafe(string $filePath): void
    {
        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw new InvalidArgumentException(self::ERR_UNREADABLE);
        }

        try {
            $chunk = fread($handle, 4096);
        } finally {
            fclose($handle);
        }

        if (!is_string($chunk) || $chunk === '') {
            throw new InvalidArgumentException(self::ERR_EMPTY_FILE);
        }

        $this->assertNoWideEncodingBytes($chunk);
        if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $chunk) === 1) {
            throw new InvalidArgumentException(self::ERR_XXE_FORBIDDEN);
        }
    }

    private function assertNoWideEncodingBytes(string $bytes): void
    {
        $hasWideBom = str_starts_with($bytes, "\x00\x00\xFE\xFF")
            || str_starts_with($bytes, "\xFF\xFE\x00\x00")
            || str_starts_with($bytes, "\xFE\xFF")
            || str_starts_with($bytes, "\xFF\xFE");
        if ($hasWideBom || str_contains($bytes, "\x00")) {
            throw new InvalidArgumentException(self::ERR_UTF16_FORBIDDEN);
        }
    }

    private function scanXmlFileNodes(string $filePath): void
    {
        $prev = libxml_use_internal_errors(true);
        $reader = null;
        try {
            $opened = XMLReader::open($filePath, null, LIBXML_NONET | LIBXML_COMPACT);
            if (!$opened instanceof XMLReader) {
                throw new InvalidArgumentException(self::ERR_INVALID_XML);
            }
            $reader = $opened;
            $this->assertReaderHasNoForbiddenNodes($reader);
        } finally {
            $reader?->close();
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    private function assertReaderHasNoForbiddenNodes(XMLReader $reader): void
    {
        libxml_clear_errors();
        while ($reader->read()) {
            if (
                $reader->nodeType === XMLReader::DOC_TYPE
                || $reader->nodeType === XMLReader::ENTITY_REF
                || $reader->nodeType === XMLReader::ENTITY
            ) {
                throw new InvalidArgumentException(self::ERR_XXE_FORBIDDEN);
            }
        }

        $lastError = libxml_get_last_error();
        if ($lastError !== false) {
            if (stripos($lastError->message, 'entity') !== false) {
                throw new InvalidArgumentException(self::ERR_XXE_FORBIDDEN);
            }
            throw new InvalidArgumentException(self::ERR_INVALID_XML);
        }
    }
}
