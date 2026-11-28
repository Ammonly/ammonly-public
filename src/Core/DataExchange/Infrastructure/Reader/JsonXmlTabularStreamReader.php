<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\DataExchange\Infrastructure\Reader;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\DataExchange\Domain\Contract\ModulePackageExportProviderInterface;
use Generator;
use InvalidArgumentException;
use SimpleXMLElement;

/**
 * Bounded-size reader for tabular JSON/XML exports and declarative module JSON/XML packages with XXE defense.
 *
 * @package App\Core\DataExchange\Infrastructure\Reader
 */
final readonly class JsonXmlTabularStreamReader implements TabularStreamReaderInterface
{
    public const int MAX_PAYLOAD_BYTES = XmlPayloadSecurityGuard::MAX_XML_BYTES;

    private XmlPayloadSecurityGuard $xmlSecurityGuard;

    /**
     * @param list<ModulePackageExportProviderInterface> $packageProviders
     */
    public function __construct(
        private string $moduleName = '',
        private array $packageProviders = [],
        ?XmlPayloadSecurityGuard $xmlSecurityGuard = null,
        private int $maxPayloadBytes = self::MAX_PAYLOAD_BYTES
    ) {
        $this->xmlSecurityGuard = $xmlSecurityGuard ?? new XmlPayloadSecurityGuard($this->maxPayloadBytes);
    }

    public function supports(string $filePath): bool
    {
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));

        return in_array($ext, ['json', 'xml'], true);
    }

    public function getHeaders(string $filePath): array
    {
        $rows = $this->parseAllRows($filePath);
        if ($rows === []) {
            return [];
        }

        $headers = [];
        foreach ($rows as $row) {
            foreach (array_keys($row) as $key) {
                $headers[$key] = true;
            }
        }

        return array_keys($headers);
    }

    public function getSampleRows(string $filePath, int $limit = 3): array
    {
        return array_slice($this->parseAllRows($filePath), 0, max(1, $limit));
    }

    public function iterateRows(string $filePath): Generator
    {
        foreach ($this->parseAllRows($filePath) as $idx => $row) {
            yield $idx + 1 => $row;
        }
    }

    /**
     * @return list<array<string, string>>
     */
    private function parseAllRows(string $filePath): array
    {
        $this->assertReadableBoundedFile($filePath);

        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if ($ext === 'xml') {
            $this->xmlSecurityGuard->assertSafeXmlFile($filePath);
        }

        $raw = trim((string) file_get_contents($filePath));
        if ($raw === '') {
            throw new InvalidArgumentException('Import file is empty.');
        }

        $format = ($ext === 'xml' || str_starts_with($raw, '<')) ? 'xml' : 'json';
        if ($format === 'xml') {
            $this->xmlSecurityGuard->assertSafeXmlString($raw);
        }

        foreach ($this->packageProviders as $provider) {
            if ($this->moduleName !== '' && $provider->supports($this->moduleName, $format)) {
                $packageRows = $provider->tryParseImportRows($this->moduleName, $raw, $format);
                if ($packageRows !== null) {
                    return $packageRows;
                }
            }
        }

        return $format === 'xml' ? $this->parseTabularXml($raw) : $this->parseTabularJson($raw);
    }

    private function assertReadableBoundedFile(string $filePath): void
    {
        if (!is_file($filePath) || is_link($filePath) || !is_readable($filePath)) {
            throw new InvalidArgumentException('Import file is unreadable.');
        }

        $size = filesize($filePath);
        if ($size === false || $size === 0) {
            throw new InvalidArgumentException('Import file is empty.');
        }
        if ($size > $this->maxPayloadBytes) {
            throw new InvalidArgumentException(
                sprintf('Import file exceeds maximum allowed size (%d bytes).', $this->maxPayloadBytes)
            );
        }
    }

    /**
     * @return list<array<string, string>>
     */
    private function parseTabularJson(string $raw): array
    {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('Invalid JSON import payload.');
        }

        if (isset($decoded['rows']) && is_array($decoded['rows'])) {
            $rawRows = $decoded['rows'];
        } elseif (array_is_list($decoded)) {
            $rawRows = $decoded;
        } else {
            $rawRows = [$decoded];
        }

        $rows = [];
        foreach ($rawRows as $item) {
            if (is_array($item)) {
                $rows[] = $this->stringifyAssoc($item);
            }
        }

        return $rows;
    }

    /**
     * @return list<array<string, string>>
     */
    private function parseTabularXml(string $raw): array
    {
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($raw, SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($xml === false) {
            throw new InvalidArgumentException('Invalid XML import payload.');
        }

        $recordNodes = isset($xml->rows->record) ? $xml->rows->record : ($xml->record ?? []);
        $rows = [];
        foreach ($recordNodes as $recordNode) {
            $rows[] = $this->extractXmlRecordFields($recordNode);
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    private function extractXmlRecordFields(SimpleXMLElement $recordNode): array
    {
        $assoc = [];
        if (isset($recordNode->field)) {
            foreach ($recordNode->field as $fieldNode) {
                $attrs = $fieldNode->attributes();
                $name = isset($attrs['name']) ? trim((string) $attrs['name']) : '';
                if ($name !== '') {
                    $assoc[$name] = (string) $fieldNode;
                }
            }

            return $assoc;
        }

        foreach ($recordNode->children() as $childName => $childVal) {
            $assoc[(string) $childName] = (string) $childVal;
        }

        return $assoc;
    }

    /**
     * @param array<int|string, mixed> $item
     * @return array<string, string>
     */
    private function stringifyAssoc(array $item): array
    {
        $assoc = [];
        foreach ($item as $k => $v) {
            $assoc[(string) $k] = is_scalar($v) || $v === null
                ? (string) ($v ?? '')
                : (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $assoc;
    }
}
