<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Application;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sso\Domain\Model\FederatedIdentityClaims;
use App\Core\Security\Sso\Domain\Model\SsoLinkPolicy;
use App\Core\Security\Sso\Domain\Model\SsoProviderConfig;
use App\Core\Security\Sso\Domain\Repository\FederatedIdentityRepositoryInterface;
use App\Core\Security\Sso\Infrastructure\SqlFederatedIdentityRepository;
use App\Modules\Workspace\Start\Users\Domain\Model\User;
use App\Modules\Workspace\Start\Users\Domain\Repository\UserRepositoryInterface;
use UnexpectedValueException;

/**
 * Resolves, links, or Just-In-Time (JIT) provisions local user accounts from verified federated claims
 * while enforcing allowed email domains, account link policies, and CBAC group-to-profile mappings.
 */
final readonly class FederatedIdentityProvisioner
{
    public function __construct(
        private FederatedIdentityRepositoryInterface $federatedRepository,
        private UserRepositoryInterface $userRepository
    ) {
    }

    /**
     * Resolves an active local `User` from verified federated claims, linking or JIT-creating as permitted.
     */
    public function provisionOrResolveUser(
        SsoProviderConfig $provider,
        FederatedIdentityClaims $claims
    ): User {
        $linkStatus = $this->federatedRepository->findLinkSpecialAccess($provider->id, $claims->subject);
        if ($linkStatus !== null && $linkStatus !== 1) {
            throw new UnexpectedValueException(
                'Federated identity link has been administratively disabled or blocked.'
            );
        }

        $this->assertEmailDomainAllowed($provider, $claims);
        $mapped = $this->resolveGroupCbacMapping($provider, $claims->groups);

        $existingLink = $this->federatedRepository->findActiveLink($provider->id, $claims->subject);
        if ($existingLink !== null) {
            return $this->completeExistingLink($provider, $claims, $existingLink['user_id'], $mapped);
        }

        if ($claims->email !== null && trim($claims->email) !== '') {
            $cleanEmail = trim($claims->email);
            $localUser = $this->userRepository->findByEmail($cleanEmail)
                ?? $this->resolveVirtualUserByEmail($cleanEmail);
            if ($localUser !== null) {
                return $this->linkExistingLocalUser($provider, $claims, $localUser, $mapped);
            }
        }

        return $this->createJitUser($provider, $claims, $mapped);
    }

    private function assertEmailDomainAllowed(
        SsoProviderConfig $provider,
        FederatedIdentityClaims $claims
    ): void {
        if ($provider->allowedDomains === []) {
            return;
        }

        $domain = $claims->emailDomain();
        $allowed = array_map(
            static fn(string $d): string => strtolower(trim($d)),
            $provider->allowedDomains
        );
        if (!$claims->emailVerified || $domain === null || !in_array($domain, $allowed, true)) {
            throw new UnexpectedValueException(
                'Email domain is not permitted or email is unverified for SSO provider "' . $provider->slug . '".'
            );
        }
    }

    /**
     * @param array{profile_id: int|null, access_id: int|null, structure_id: int|null, from_group: bool} $mapped
     */
    private function completeExistingLink(
        SsoProviderConfig $provider,
        FederatedIdentityClaims $claims,
        int $userId,
        array $mapped
    ): User {
        $user = $this->userRepository->findById($userId);
        if ($user === null || !$user->isActive() || $user->isAiAgent()) {
            throw new UnexpectedValueException('Linked local user account is inactive or unavailable.');
        }
        if ($user->isLocalOnly()) {
            throw new UnexpectedValueException('Federated SSO login is disabled for local_only accounts.');
        }
        if ($claims->stepUpUserId !== null && $user->getId() !== $claims->stepUpUserId) {
            throw new UnexpectedValueException('Federated step-up identity does not match the active user.');
        }

        if ($mapped['from_group']) {
            $this->federatedRepository->syncUserCbacAssignments(
                $user->getId(),
                $mapped['profile_id'],
                $mapped['access_id'],
                $mapped['structure_id']
            );
            $user = $this->userRepository->findById($user->getId()) ?? $user;
        }

        $this->federatedRepository->upsertLink(
            $user->getId(),
            $provider->id,
            $claims->subject,
            $claims->email,
            $claims->sessionIndex,
            $claims->amr
        );

        return $user;
    }

    /**
     * @param array{profile_id: int|null, access_id: int|null, structure_id: int|null, from_group: bool} $mapped
     */
    private function linkExistingLocalUser(
        SsoProviderConfig $provider,
        FederatedIdentityClaims $claims,
        User $localUser,
        array $mapped
    ): User {
        $isVirtual = !$localUser->isAiAgent()
            && $localUser->getSpecialAccess() === 1
            && in_array($localUser->getStatus(), ['virtual', 'unverified_guest'], true);
        if ((!$localUser->isActive() && !$isVirtual) || $localUser->isAiAgent()) {
            throw new UnexpectedValueException('Matching local user account is inactive.');
        }
        if ($localUser->isLocalOnly()) {
            throw new UnexpectedValueException('Federated SSO login is disabled for local_only accounts.');
        }
        if ($claims->stepUpUserId !== null && $localUser->getId() !== $claims->stepUpUserId) {
            throw new UnexpectedValueException('Federated step-up identity does not match the active user.');
        }

        match ($provider->linkPolicy) {
            SsoLinkPolicy::Disabled => throw new UnexpectedValueException(
                'Automatic account linking is disabled for this SSO provider.'
            ),
            SsoLinkPolicy::VerifiedEmail => $claims->emailVerified ?: throw new UnexpectedValueException(
                'IdP email_verified=true is required to link an existing account.'
            ),
            SsoLinkPolicy::RequireStepUp => ($claims->stepUpUserId === $localUser->getId())
                ?: throw new UnexpectedValueException(
                    'Active authenticated step-up session is required to link account.'
                ),
        };

        if ($isVirtual && $localUser->getId() !== null) {
            $localUser = $this->promoteVirtualLocalUser($localUser);
        }

        $this->federatedRepository->upsertLink(
            $localUser->getId(),
            $provider->id,
            $claims->subject,
            $claims->email,
            $claims->sessionIndex,
            $claims->amr
        );

        if ($mapped['from_group']) {
            $this->federatedRepository->syncUserCbacAssignments(
                $localUser->getId(),
                $mapped['profile_id'],
                $mapped['access_id'],
                $mapped['structure_id']
            );
            return $this->userRepository->findById($localUser->getId()) ?? $localUser;
        }

        return $localUser;
    }

    private function resolveVirtualUserByEmail(string $email): ?User
    {
        if (!$this->federatedRepository instanceof SqlFederatedIdentityRepository) {
            return null;
        }

        return $this->federatedRepository->findVirtualUserByEmail($email);
    }

    private function promoteVirtualLocalUser(User $virtualUser): User
    {
        $userId = (int) $virtualUser->getId();
        if ($this->federatedRepository instanceof SqlFederatedIdentityRepository) {
            $this->federatedRepository->promoteVirtualUserToActive($userId);
        }
        $reloaded = $this->userRepository->findById($userId);
        if ($reloaded !== null && $reloaded->isActive()) {
            return $reloaded;
        }

        return new User(
            id: $userId,
            username: $virtualUser->getUsername(),
            email: $virtualUser->getEmail(),
            passwordHash: $virtualUser->getPasswordHash(),
            isActive: true,
            isSuperuser: $virtualUser->isSuperuser(),
            locale: $virtualUser->getLocale(),
            createdAt: $virtualUser->getCreatedAt(),
            updatedAt: $virtualUser->getUpdatedAt(),
            createdBy: $virtualUser->getCreatedBy(),
            owner: $virtualUser->getOwner(),
            isMfaEnabled: $virtualUser->isMfaEnabled(),
            status: 'active',
            specialAccess: $virtualUser->getSpecialAccess(),
            profileId: $virtualUser->getProfileId(),
            authMode: $virtualUser->getAuthMode(),
            isAiAgent: false
        );
    }

    /**
     * @param array{profile_id: int|null, access_id: int|null, structure_id: int|null, from_group: bool} $mapped
     */
    private function createJitUser(
        SsoProviderConfig $provider,
        FederatedIdentityClaims $claims,
        array $mapped
    ): User {
        if ($claims->stepUpUserId !== null) {
            throw new UnexpectedValueException(
                'Federated step-up identity cannot create a new JIT user account.'
            );
        }
        if (!$provider->jitEnabled) {
            throw new UnexpectedValueException('No linked local account found and JIT provisioning is disabled.');
        }
        if (!$claims->emailVerified) {
            throw new UnexpectedValueException(
                'JIT provisioning requires a verified email claim (email_verified=true) from the IdP.'
            );
        }
        $email = $claims->email !== null ? trim($claims->email) : '';
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new UnexpectedValueException('JIT provisioning requires a valid email claim from the IdP.');
        }

        $username = $this->deriveSafeUsername($claims, $email);
        $newUserId = $this->federatedRepository->createJitUserAccount(
            $username,
            $email,
            $claims->firstName,
            $claims->lastName,
            $mapped,
            'sso_only'
        );

        $this->federatedRepository->upsertLink(
            $newUserId,
            $provider->id,
            $claims->subject,
            $email,
            $claims->sessionIndex,
            $claims->amr
        );

        $created = $this->userRepository->findById($newUserId);
        if ($created === null) {
            throw new UnexpectedValueException('Failed to hydrate JIT-provisioned user record.');
        }

        return $created;
    }

    /**
     * @param list<string> $idpGroups
     * @return array{profile_id: int|null, access_id: int|null, structure_id: int|null, from_group: bool}
     */
    private function resolveGroupCbacMapping(SsoProviderConfig $provider, array $idpGroups): array
    {
        foreach ($idpGroups as $group) {
            $rule = $provider->groupProfileMapping[$group] ?? null;
            if (is_array($rule)) {
                return [
                    'profile_id'   => isset($rule['profile_id'])
                        ? (int) $rule['profile_id']
                        : $provider->defaultProfileId,
                    'access_id'    => isset($rule['access_id'])
                        ? (int) $rule['access_id']
                        : $provider->defaultAccessId,
                    'structure_id' => isset($rule['structure_id'])
                        ? (int) $rule['structure_id']
                        : $provider->defaultStructureId,
                    'from_group'   => true,
                ];
            }
        }

        return [
            'profile_id'   => $provider->defaultProfileId,
            'access_id'    => $provider->defaultAccessId,
            'structure_id' => $provider->defaultStructureId,
            'from_group'   => false,
        ];
    }

    private function deriveSafeUsername(FederatedIdentityClaims $claims, string $email): string
    {
        $raw = $claims->preferredUsername !== null && trim($claims->preferredUsername) !== ''
            ? trim($claims->preferredUsername)
            : explode('@', $email)[0];
        $sanitized = preg_replace('/[^\w.\-]/', '_', strtolower($raw)) ?? 'sso_user';
        $base = trim($sanitized, '._-');
        if ($base === '') {
            $base = 'sso_user';
        }
        $candidate = substr($base, 0, 48);
        if ($this->userRepository->findByUsernameOrEmail($candidate) !== null) {
            $candidate = substr($base, 0, 39) . '_' . bin2hex(random_bytes(4));
        }

        return $candidate;
    }
}
