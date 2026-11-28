<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Mfa\WebAuthn;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for FIDO2 / WebAuthn Level 2 registration and authentication ceremonies.
 */
interface WebAuthnCeremonyServiceInterface
{
    /**
     * Generates PublicKeyCredentialCreationOptions and persists a single-use challenge.
     *
     * @return array<string, mixed>
     */
    public function createRegistrationOptions(
        int $userId,
        string $username,
        string $displayName,
        string $rpId,
        int $tierId
    ): array;

    /**
     * Verifies AuthenticatorAttestationResponse and stores the new passkey / hardware key.
     *
     * @param list<string> $transports
     * @return array{success: bool, credential_id?: int, message: string}
     */
    public function verifyRegistration(
        int $userId,
        string $rpId,
        int $tierId,
        string $deviceName,
        string $clientDataJsonB64,
        string $attestationObjectB64,
        array $transports = []
    ): array;

    /**
     * Generates PublicKeyCredentialRequestOptions for login or step-up authentication.
     *
     * @return array<string, mixed>
     */
    public function createAuthenticationOptions(
        ?int $userId,
        string $rpId,
        int $tierId,
        ?string $mfaTicket = null,
        bool $requireUserVerification = true
    ): array;

    /**
     * Verifies AuthenticatorAssertionResponse, enforcing challenge consumption, origin, RP hash,
     * user-presence bit, user-verification bit (when required), signature validity, and sign-counter monotonicity.
     *
     * Returns authenticated user ID on success, or null on verification failure.
     */
    public function verifyAuthentication(
        string $rpId,
        int $tierId,
        string $credentialId,
        string $clientDataJsonB64,
        string $authenticatorDataB64,
        string $signatureB64,
        ?int $expectedUserId = null
    ): ?int;
}
