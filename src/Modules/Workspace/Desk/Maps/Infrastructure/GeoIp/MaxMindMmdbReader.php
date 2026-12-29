<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Infrastructure\GeoIp;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Maps\Domain\Model\IpLocationDto;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\MaxMindMmdbReaderInterface;
use Exception;

/**
 * Pure PHP reader for MaxMind DB 2.0 binary database format (GeoLite2-City.mmdb).
 *
 * Implements binary search tree traversal and delegates data decoding to MmdbDataDecoder.
 *
 * @package App\Modules\Workspace\Desk\Maps\Infrastructure\GeoIp
 */
final class MaxMindMmdbReader implements MaxMindMmdbReaderInterface
{
    private const string METADATA_MARKER = "\xab\xcd\xefMaxMind.com";

    private readonly MmdbDataDecoder $decoder;
    private ?string $fileContent = null;
    private int $fileSize = 0;
    private int $nodeCount = 0;
    private int $recordSize = 0;
    private int $nodeOffsetMult = 0;
    private int $treeSize = 0;
    private int $ipVersion = 4;
    private bool $isLoaded = false;

    /**
     * @param string $databasePath Absolute file path to .mmdb file.
     * @param MmdbDataDecoder|null $decoder Optional binary decoder for testing or DI.
     */
    public function __construct(
        private readonly string $databasePath,
        ?MmdbDataDecoder $decoder = null
    ) {
        $this->decoder = $decoder ?? new MmdbDataDecoder();
    }

    /**
     * Attempts to resolve IP to coordinates and metadata.
     *
     * @param string $ip IPv4 or IPv6 string.
     * @return IpLocationDto|null Resolved DTO or null if not found.
     */
    public function lookup(string $ip): ?IpLocationDto
    {
        $rawRecord = $this->resolveRawRecord($ip);
        if ($rawRecord === null) {
            return null;
        }

        return $this->buildIpLocationDto($ip, $rawRecord, true);
    }

    /**
     * Resolves an IP Location DTO even for Country-only MMDB records that lack latitude/longitude coordinates.
     */
    public function lookupCountryOnly(string $ip): ?IpLocationDto
    {
        $rawRecord = $this->resolveRawRecord($ip);
        if ($rawRecord === null) {
            return null;
        }

        return $this->buildIpLocationDto($ip, $rawRecord, false);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveRawRecord(string $ip): ?array
    {
        $trimmed = trim($ip);
        $packedIp = ($this->load() && filter_var($trimmed, FILTER_VALIDATE_IP) !== false)
            ? inet_pton($trimmed)
            : false;
        if ($packedIp === false) {
            return null;
        }

        $rawRecord = $this->findRecord($packedIp);

        return is_array($rawRecord) ? $rawRecord : null;
    }

    /**
     * @param array<string, mixed> $rawRecord
     */
    private function buildIpLocationDto(string $ip, array $rawRecord, bool $requireCoordinates = true): ?IpLocationDto
    {
        $lat = isset($rawRecord['location']['latitude']) ? (float) $rawRecord['location']['latitude'] : null;
        $lon = isset($rawRecord['location']['longitude']) ? (float) $rawRecord['location']['longitude'] : null;
        $countryCode = (string) (
            $rawRecord['country']['iso_code']
            ?? $rawRecord['registered_country']['iso_code']
            ?? ''
        );
        $missingCoords = $lat === null || $lon === null;
        if (
            ($requireCoordinates && $missingCoords)
            || (!$requireCoordinates && $missingCoords && $countryCode === '')
        ) {
            return null;
        }

        $countryName = (string) (
            $rawRecord['country']['names']['en']
            ?? $rawRecord['registered_country']['names']['en']
            ?? $countryCode
        );
        $cityName = (string) ($rawRecord['city']['names']['en'] ?? '');
        $timeZone = (string) ($rawRecord['location']['time_zone'] ?? '');

        return new IpLocationDto(
            ipAddress:   trim($ip),
            latitude:    $lat,
            longitude:   $lon,
            countryCode: $countryCode !== '' ? $countryCode : null,
            countryName: $countryName !== '' ? $countryName : null,
            cityName:    $cityName !== '' ? $cityName : null,
            timezone:    $timeZone !== '' ? $timeZone : null
        );
    }

    /**
     * Returns true if database file is loaded and operational.
     */
    public function isAvailable(): bool
    {
        return $this->load();
    }

    /**
     * Lazy-loads and parses MMDB metadata section.
     */
    private function load(): bool
    {
        if ($this->isLoaded) {
            return true;
        }

        if (!file_exists($this->databasePath) || !is_readable($this->databasePath)) {
            return false;
        }

        try {
            $loaded = $this->parseDatabaseMetadata();
        } catch (Exception $e) {
            error_log('[MaxMindMmdbReader] Failed to parse database metadata: ' . $e->getMessage());
            $loaded = false;
        }

        return $loaded;
    }

    private function parseDatabaseMetadata(): bool
    {
        $content = file_get_contents($this->databasePath);
        if ($content === false || strlen($content) < 128) {
            return false;
        }

        $this->fileContent = $content;
        $this->fileSize = strlen($content);

        $markerPos = strrpos($this->fileContent, self::METADATA_MARKER);
        if ($markerPos === false) {
            return false;
        }

        $metaOffset = $markerPos + strlen(self::METADATA_MARKER);
        return $this->initializeFromMetaOffset($metaOffset);
    }

    private function initializeFromMetaOffset(int $metaOffset): bool
    {
        $metaData = $this->decoder->decodeData($this->fileContent, $this->fileSize, 0, $metaOffset);
        if (!is_array($metaData[0])) {
            return false;
        }

        $meta = $metaData[0];
        $this->nodeCount = (int) ($meta['node_count'] ?? 0);
        $this->recordSize = (int) ($meta['record_size'] ?? 0);
        $this->ipVersion = (int) ($meta['ip_version'] ?? 4);

        if ($this->nodeCount <= 0 || !in_array($this->recordSize, [24, 28, 32], true)) {
            return false;
        }

        $this->nodeOffsetMult = ($this->recordSize * 2) / 8;
        $this->treeSize = (int) ($this->nodeCount * $this->nodeOffsetMult);
        $this->isLoaded = true;

        return true;
    }

    /**
     * Traverses the binary search tree for the given packed IP address.
     */
    private function findRecord(string $packedIp): mixed
    {
        $ipLen = strlen($packedIp);
        $bitCount = $ipLen * 8;
        $node = 0;

        // If IPv4 in IPv6 database, traverse down 96 zeros to find IPv4 subtree
        if ($this->ipVersion === 6 && $ipLen === 4) {
            $packedIp = str_repeat("\x00", 12) . $packedIp;
            $bitCount = 128;
        }

        for ($i = 0; $i < $bitCount && $node < $this->nodeCount; ++$i) {
            $byte = ord($packedIp[(int) ($i / 8)]);
            $bit = ($byte >> (7 - ($i % 8))) & 1;
            $node = $this->readNode($node, $bit);
        }

        if ($node <= $this->nodeCount) {
            return null;
        }

        // Pointer into data section
        $dataOffset = $node - $this->nodeCount - 16;
        $fileOffset = $this->treeSize + 16 + $dataOffset;
        if ($fileOffset >= $this->fileSize) {
            return null;
        }

        $decoded = $this->decoder->decodeData($this->fileContent, $this->fileSize, $this->treeSize, $fileOffset);
        return $decoded[0] ?? null;
    }

    /**
     * Reads the child node value (left or right) from tree record.
     */
    private function readNode(int $nodeIndex, int $index): int
    {
        $offset = $nodeIndex * $this->nodeOffsetMult;

        return match ($this->recordSize) {
            24 => $this->readNode24($offset, $index),
            32 => $this->readNode32($offset, $index),
            default => $this->readNode28($offset, $index),
        };
    }

    private function readNode24(int $offset, int $index): int
    {
        if ($index === 0) {
            return (ord($this->fileContent[$offset]) << 16)
                | (ord($this->fileContent[$offset + 1]) << 8)
                | ord($this->fileContent[$offset + 2]);
        }
        return (ord($this->fileContent[$offset + 3]) << 16)
            | (ord($this->fileContent[$offset + 4]) << 8)
            | ord($this->fileContent[$offset + 5]);
    }

    private function readNode32(int $offset, int $index): int
    {
        $pos = $offset + ($index * 4);
        return (ord($this->fileContent[$pos]) << 24)
            | (ord($this->fileContent[$pos + 1]) << 16)
            | (ord($this->fileContent[$pos + 2]) << 8)
            | ord($this->fileContent[$pos + 3]);
    }

    private function readNode28(int $offset, int $index): int
    {
        $middle = ord($this->fileContent[$offset + 3]);
        if ($index === 0) {
            return (($middle & 0xF0) << 20)
                | (ord($this->fileContent[$offset]) << 16)
                | (ord($this->fileContent[$offset + 1]) << 8)
                | ord($this->fileContent[$offset + 2]);
        }

        return (($middle & 0x0F) << 24)
            | (ord($this->fileContent[$offset + 4]) << 16)
            | (ord($this->fileContent[$offset + 5]) << 8)
            | ord($this->fileContent[$offset + 6]);
    }
}
