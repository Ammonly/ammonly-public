<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Security\KeyRing;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Dto\KeyRingEntryDto;

/**
 * Keyring implementation backed by an in-memory collection or TUF-versioned JSON configuration file.
 *
 * @package App\Core\Updater\Security\KeyRing
 */
final class JsonFileKeyRing implements KeyRingInterface
{
    /** @var array<string, KeyRingEntryDto> */
    private array $keys = [];

    /** @var array<string, bool> */
    private array $revokedReleases = [];

    /** @var array<string, bool> */
    private array $revokedPatches = [];

    private int $keyringVersion;
    private int $rootThreshold;
    private ?string $issuedAt;

    /** @var list<array<string, mixed>> */
    private array $signatures = [];

    /** @var array<string, mixed>|null */
    private ?array $rawSignedPayload = null;

    /**
     * @param array<int|string, KeyRingEntryDto> $keys
     * @param list<string> $revokedReleases
     * @param list<string> $revokedPatches
     * @param list<array<string, mixed>> $signatures
     */
    public function __construct(
        array $keys = [],
        array $revokedReleases = [],
        int $keyringVersion = 1,
        array $revokedPatches = [],
        int $rootThreshold = 1,
        ?string $issuedAt = null,
        array $signatures = [],
    ) {
        $this->keyringVersion = max(1, $keyringVersion);
        $this->rootThreshold = max(1, $rootThreshold);
        $this->issuedAt = $issuedAt !== null && trim($issuedAt) !== '' ? trim($issuedAt) : null;
        $this->signatures = $signatures;
        foreach ($keys as $entry) {
            $this->keys[$entry->keyId] = $entry;
        }
        foreach ($revokedReleases as $version) {
            if (trim($version) !== '') {
                $this->revokedReleases[trim($version)] = true;
            }
        }
        foreach ($revokedPatches as $patchId) {
            if (trim($patchId) !== '') {
                $this->revokedPatches[trim($patchId)] = true;
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $keys = [];
        $rawKeys = is_array($data['keys'] ?? null) ? $data['keys'] : [];
        foreach ($rawKeys as $keyId => $keyData) {
            if (!is_array($keyData)) {
                continue;
            }
            $keyData['key_id'] ??= (string) $keyId;
            $entry = KeyRingEntryDto::fromArray($keyData);
            $keys[$entry->keyId] = $entry;
        }
        $version = self::parsePositiveInt($data['keyring_version'] ?? null, 1);
        $threshold = self::parsePositiveInt($data['root_threshold'] ?? null, 1);
        $issuedAt = isset($data['issued_at']) && is_string($data['issued_at']) ? $data['issued_at'] : null;
        $signatures = self::parseSignatureObjects($data['signatures'] ?? null);

        $ring = new self(
            $keys,
            self::parseStringOrObjectList($data['revoked_releases'] ?? null, 'version'),
            $version,
            self::parseStringOrObjectList($data['revoked_patches'] ?? null, 'patch_id'),
            $threshold,
            $issuedAt,
            $signatures,
        );
        if ($signatures !== []) {
            $ring->rawSignedPayload = $data;
        }

        return $ring;
    }

    private static function parsePositiveInt(mixed $raw, int $default): int
    {
        return is_numeric($raw) ? max(1, (int) $raw) : $default;
    }

    /** @return list<array<string, mixed>> */
    private static function parseSignatureObjects(mixed $raw): array
    {
        return is_array($raw) ? array_values(array_filter($raw, 'is_array')) : [];
    }

    public static function fromFile(string $filePath): self
    {
        $content = (is_file($filePath) && is_readable($filePath)) ? file_get_contents($filePath) : false;
        if ($content === false || trim($content) === '') {
            return new self();
        }

        /** @var array<string, mixed>|null $data */
        $data = json_decode($content, true);

        return is_array($data) ? self::fromArray($data) : new self();
    }

    public function getKeyringVersion(): int
    {
        return $this->keyringVersion;
    }

    public function getRootThreshold(): int
    {
        return $this->rootThreshold;
    }

    /** @return list<array<string, mixed>> */
    public function getSignatures(): array
    {
        return $this->signatures;
    }

    public function addKey(KeyRingEntryDto $entry): void
    {
        $this->rawSignedPayload = null;
        $this->keys[$entry->keyId] = $entry;
    }

    public function revokeRelease(string $version): void
    {
        $this->rawSignedPayload = null;
        $this->revokedReleases[trim($version)] = true;
    }

    public function revokePatch(string $patchId): void
    {
        $this->rawSignedPayload = null;
        $this->revokedPatches[trim($patchId)] = true;
    }

    public function findKey(string $keyId): ?KeyRingEntryDto
    {
        return $this->keys[$keyId] ?? null;
    }

    /** @return array<string, KeyRingEntryDto> */
    public function getAllKeys(): array
    {
        return $this->keys;
    }

    public function isReleaseRevoked(string $version): bool
    {
        return isset($this->revokedReleases[trim($version)]);
    }

    public function isPatchRevoked(string $patchId): bool
    {
        return isset($this->revokedPatches[trim($patchId)]);
    }

    public function isKeyRevoked(string $keyId): bool
    {
        $entry = $this->findKey($keyId);

        return $entry !== null && $entry->isRevoked();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        if ($this->rawSignedPayload !== null) {
            return $this->rawSignedPayload;
        }
        $serializedKeys = [];
        foreach ($this->keys as $id => $entry) {
            $serializedKeys[$id] = $entry->toArray();
        }
        $out = [
            'keyring_version'  => $this->keyringVersion,
            'root_threshold'   => $this->rootThreshold,
            'keys'             => $serializedKeys,
            'revoked_releases' => array_keys($this->revokedReleases),
            'revoked_patches'  => array_keys($this->revokedPatches),
        ];
        if ($this->issuedAt !== null) {
            $out['issued_at'] = $this->issuedAt;
        }
        if ($this->signatures !== []) {
            $out['signatures'] = $this->signatures;
        }

        return $out;
    }

    /** @return list<string> */
    private static function parseStringOrObjectList(mixed $raw, string $objField): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            $val = '';
            if (is_string($item)) {
                $val = trim($item);
            } elseif (is_array($item) && isset($item[$objField]) && is_string($item[$objField])) {
                $val = trim($item[$objField]);
            }
            if ($val !== '') {
                $out[] = $val;
            }
        }

        return $out;
    }
}
