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

    /**
     * @param array<int|string, KeyRingEntryDto> $keys
     * @param list<string> $revokedReleases
     * @param list<string> $revokedPatches
     */
    public function __construct(
        array $keys = [],
        array $revokedReleases = [],
        int $keyringVersion = 1,
        array $revokedPatches = [],
    ) {
        $this->keyringVersion = max(1, $keyringVersion);
        foreach ($keys as $entry) {
            $this->addKey($entry);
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
        $version = isset($data['keyring_version']) && is_numeric($data['keyring_version'])
            ? max(1, (int) $data['keyring_version'])
            : 1;

        return new self(
            $keys,
            self::parseStringOrObjectList($data['revoked_releases'] ?? null, 'version'),
            $version,
            self::parseStringOrObjectList($data['revoked_patches'] ?? null, 'patch_id'),
        );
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

    public function addKey(KeyRingEntryDto $entry): void
    {
        $this->keys[$entry->keyId] = $entry;
    }

    public function revokeRelease(string $version): void
    {
        $this->revokedReleases[trim($version)] = true;
    }

    public function revokePatch(string $patchId): void
    {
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
        $serializedKeys = [];
        foreach ($this->keys as $id => $entry) {
            $serializedKeys[$id] = $entry->toArray();
        }

        return [
            'keyring_version'  => $this->keyringVersion,
            'keys'             => $serializedKeys,
            'revoked_releases' => array_keys($this->revokedReleases),
            'revoked_patches'  => array_keys($this->revokedPatches),
        ];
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
