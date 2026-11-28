<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Mfa\WebAuthn;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Repository contract for FIDO2 / WebAuthn hardware passkey credentials across all 4 tiers.
 */
interface WebAuthnCredentialRepositoryInterface
{
    /**
     * Finds an active credential (`special_access = 1`) by its Base64URL credential ID.
     *
     * @return array<string, mixed>|null
     */
    public function findByCredentialId(string $credentialId): ?array;

    /**
     * Lists all active credentials registered for a user.
     *
     * @return list<array<string, mixed>>
     */
    public function findActiveByUser(int $userId): array;

    /**
     * Checks whether the user has at least one active passkey / hardware security key.
     */
    public function hasActiveCredentials(int $userId): bool;

    /**
     * Persists a newly verified WebAuthn credential and returns its database ID.
     *
     * @param array{aaguid?: string|null, transports?: list<string>} $metadata
     */
    public function saveCredential(
        int $userId,
        string $credentialId,
        string $publicKeyPem,
        int $algorithm,
        int $signCount,
        string $deviceName,
        array $metadata = []
    ): int;

    /**
     * Updates authenticator signature counter and `last_used_at` timestamp after verified assertion.
     */
    public function updateSignCountAndLastUsed(int $id, int $newSignCount): bool;

    /**
     * Revokes (`special_access = 0`) a credential belonging to `$userId`.
     */
    public function revokeCredential(int $userId, int $id): bool;
}
