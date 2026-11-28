<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Security\KeyRing;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Dto\KeyRingEntryDto;

/**
 * Keyring implementation backed by an in-memory collection or JSON configuration file.
 *
 * @package App\Core\Updater\Security\KeyRing
 */
final class JsonFileKeyRing implements KeyRingInterface
{
    /** @var array<string, KeyRingEntryDto> */
    private array $keys = [];

    /** @var array<string, bool> */
    private array $revokedReleases = [];

    /**
     * JsonFileKeyRing constructor.
     *
     * @param array<string, KeyRingEntryDto> $keys Initial keys indexed by key ID.
     * @param list<string> $revokedReleases List of revoked release versions.
     */
    public function __construct(array $keys = [], array $revokedReleases = [])
    {
        foreach ($keys as $entry) {
            $this->addKey($entry);
        }
        foreach ($revokedReleases as $version) {
            $this->revokedReleases[trim($version)] = true;
        }
    }

    /**
     * Creates keyring from parsed JSON data structure.
     *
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

        return new self($keys, self::parseRevokedReleases($data));
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private static function parseRevokedReleases(array $data): array
    {
        $revokedReleases = [];
        $rawRevoked = is_array($data['revoked_releases'] ?? null) ? $data['revoked_releases'] : [];
        foreach ($rawRevoked as $item) {
            $version = '';
            if (is_string($item)) {
                $version = trim($item);
            } elseif (is_array($item) && isset($item['version']) && is_string($item['version'])) {
                $version = trim($item['version']);
            }
            if ($version !== '') {
                $revokedReleases[] = $version;
            }
        }

        return $revokedReleases;
    }

    /**
     * Loads and initializes keyring from a JSON file path.
     *
     * @param string $filePath Absolute path to keyring JSON file.
     */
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

    /**
     * Adds or updates a key entry in the keyring.
     */
    public function addKey(KeyRingEntryDto $entry): void
    {
        $this->keys[$entry->keyId] = $entry;
    }

    /**
     * Marks a release version as revoked.
     */
    public function revokeRelease(string $version): void
    {
        $this->revokedReleases[trim($version)] = true;
    }

    public function findKey(string $keyId): ?KeyRingEntryDto
    {
        return $this->keys[$keyId] ?? null;
    }

    /**
     * @return array<string, KeyRingEntryDto>
     */
    public function getAllKeys(): array
    {
        return $this->keys;
    }

    public function isReleaseRevoked(string $version): bool
    {
        return isset($this->revokedReleases[trim($version)]);
    }

    public function isKeyRevoked(string $keyId): bool
    {
        $entry = $this->findKey($keyId);
        return $entry !== null && $entry->isRevoked();
    }
}
