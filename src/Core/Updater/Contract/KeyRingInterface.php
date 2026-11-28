<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Dto\KeyRingEntryDto;

/**
 * Keyring contract managing trusted cryptographic keys, roles, and revocation states.
 *
 * @package App\Core\Updater\Contract
 */
interface KeyRingInterface
{
    /**
     * Finds a key entry by its unique identifier.
     *
     * @param string $keyId Unique key identifier.
     * @return KeyRingEntryDto|null Entry if found and known; null otherwise.
     */
    public function findKey(string $keyId): ?KeyRingEntryDto;

    /**
     * Returns all registered keys mapped by key ID.
     *
     * @return array<string, KeyRingEntryDto>
     */
    public function getAllKeys(): array;

    /**
     * Checks if a specific release version has been explicitly revoked via CRL.
     *
     * @param string $version Semantic release version.
     */
    public function isReleaseRevoked(string $version): bool;

    /**
     * Checks if a key ID has been explicitly revoked.
     *
     * @param string $keyId Unique key identifier.
     */
    public function isKeyRevoked(string $keyId): bool;
}
