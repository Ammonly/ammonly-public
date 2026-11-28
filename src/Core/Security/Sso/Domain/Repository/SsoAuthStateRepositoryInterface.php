<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Atomic transaction state and anti-replay ledger repository for SSO, MFA tickets, and WebAuthn ceremonies.
 */
interface SsoAuthStateRepositoryInterface
{
    public const string TYPE_OIDC_AUTH = 'oidc_auth';
    public const string TYPE_SAML_AUTHN = 'saml_authn';
    public const string TYPE_SAML_ASSERTION = 'saml_assertion';
    public const string TYPE_MFA_TICKET = 'mfa_ticket';
    public const string TYPE_WEBAUTHN_CHALLENGE = 'webauthn_challenge';

    /**
     * Persists a pending authentication state (OIDC state/PKCE, SAML AuthnRequest, or WebAuthn challenge).
     *
     * @param array{
     *     raw_nonce?: string|null,
     *     pkce_verifier?: string|null,
     *     saml_request_id?: string|null,
     *     return_path?: string|null,
     *     step_up_user_id?: int|null,
     *     metadata?: array<string, mixed>
     * } $context
     */
    public function storeState(
        string $rawState,
        string $stateType,
        int $tierId,
        int $ttlSeconds = 300,
        ?int $providerId = null,
        array $context = []
    ): void;

    /**
     * Atomically consumes an unconsumed, non-expired state token and returns its stored context.
     *
     * @return array{
     *     provider_id: int|null,
     *     tier_id: int,
     *     nonce_hash: string|null,
     *     pkce_verifier: string|null,
     *     saml_request_id: string|null,
     *     return_path: string|null,
     *     step_up_user_id: int|null,
     *     metadata: array<string, mixed>
     * }|null
     */
    public function consumeState(string $rawState, string $expectedType, ?int $expectedTierId = null): ?array;

    /**
     * Atomically consumes a pending SAML AuthnRequest state by its InResponseTo request ID.
     *
     * @return array{
     *     provider_id: int|null,
     *     tier_id: int,
     *     saml_request_id: string|null,
     *     return_path: string|null,
     *     step_up_user_id: int|null,
     *     metadata: array<string, mixed>
     * }|null
     */
    public function consumeSamlRequestState(string $samlRequestId, int $expectedTierId): ?array;

    /**
     * Atomically records a single-use token (SAML AssertionID or MFA ticket) as consumed.
     *
     * Returns true ONLY if the token had never been recorded before; returns false on replay.
     */
    public function recordConsumedToken(
        string $rawToken,
        string $stateType,
        int $tierId,
        int $ttlSeconds = 300,
        ?int $providerId = null
    ): bool;

    /**
     * Checks whether a single-use token (such as an MFA ticket) has already been consumed.
     */
    public function isTokenConsumed(string $rawToken, string $stateType): bool;

    /**
     * Purges expired state records from the active tier ledger.
     */
    public function purgeExpired(): int;
}
