<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for federated user links (`{prefix}mod_user_federated_identities`) and JIT accounts.
 */
interface FederatedIdentityRepositoryInterface
{
    /**
     * Finds an active (`special_access = 1`) federated link by `(provider_id, subject_identifier)`.
     *
     * @return array{
     *     id: int,
     *     user_id: int,
     *     provider_id: int,
     *     subject_identifier: string,
     *     session_index: string|null
     * }|null
     */
    public function findActiveLink(int $providerId, string $subjectIdentifier): ?array;

    /**
     * Returns the raw `special_access` status (`1`, `0`, `2`, `3`) for an existing federated link, or `null` if none.
     */
    public function findLinkSpecialAccess(int $providerId, string $subjectIdentifier): ?int;

    /**
     * Creates or refreshes a federated identity link after verified SSO authentication.
     *
     * @param list<string> $amr
     */
    public function upsertLink(
        int $userId,
        int $providerId,
        string $subjectIdentifier,
        ?string $externalEmail,
        ?string $sessionIndex,
        array $amr = []
    ): void;

    /**
     * Finds linked user IDs matching a provider and optional SAML/OIDC session index or subject for Single Logout.
     *
     * @return list<int>
     */
    public function findUserIdsForLogout(
        int $providerId,
        ?string $subjectIdentifier = null,
        ?string $sessionIndex = null
    ): array;

    /**
     * Provisions a new local user record via Just-In-Time (JIT) SSO onboarding and returns the new user ID.
     *
     * @param array{profile_id?: int|null, access_id?: int|null, structure_id?: int|null} $cbacAssignments
     */
    public function createJitUserAccount(
        string $username,
        string $email,
        ?string $firstName,
        ?string $lastName,
        array $cbacAssignments = [],
        string $authMode = 'sso_only'
    ): int;

    /**
     * Updates CBAC profile/access/structure assignments mapped from IdP groups upon login.
     */
    public function syncUserCbacAssignments(
        int $userId,
        ?int $profileId,
        ?int $accessId,
        ?int $structureId
    ): void;
}
