<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Directory\BrowserExtension\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Directory\BrowserExtension\Domain\Model\BrowserExtensionPairing;

/**
 * Persistence contract for user-scoped browser extension pairings in Tier 3 (`crm`).
 *
 * @package App\Modules\Workspace\Directory\BrowserExtension\Domain\Repository
 */
interface BrowserExtensionPairingRepositoryInterface
{
    public const int MAX_PAIRINGS_PER_USER = 5;

    /**
     * Lists active (`special_access = 1`) paired browser extensions owned by the given CRM user.
     *
     * @return list<BrowserExtensionPairing>
     */
    public function listActiveByUser(int $userId): array;

    /**
     * Finds a single active pairing strictly bound to `$userId` and `$pairingId` (BOLA-safe).
     */
    public function findActiveByUserAndPairingId(int $userId, string $pairingId): ?BrowserExtensionPairing;

    /**
     * Atomically enforces the per-user pairing cap (`FOR UPDATE`) and persists a new pairing with encrypted `K_mac`.
     */
    public function createPairing(
        int $userId,
        string $pairingId,
        string $deviceLabel,
        string $keyHint,
        string $derivedHmacKeyHex,
    ): BrowserExtensionPairing;

    /**
     * Decrypts the stored `K_mac` subkey using the pairing's `userId:pairingId` AEAD AAD binding.
     */
    public function decryptHmacKeyHex(BrowserExtensionPairing $pairing): string;

    /**
     * Records a successful handshake timestamp and increments the cumulative imported contacts counter.
     */
    public function recordActivity(int $userId, string $pairingId, int $importedCount = 0): void;

    /**
     * Revokes (`special_access = 3`) or deletes a pairing strictly owned by `$userId` (BOLA-safe).
     */
    public function revokeByIdAndUser(int $id, int $userId): bool;
}
