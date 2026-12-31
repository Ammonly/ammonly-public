<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\SystemApi\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\SystemApi\Application\DTO\ProvisionApiAccountDto;
use App\Modules\Panel\Identity\SystemApi\Domain\Exception\ApiAccountProvisioningException;
use App\Modules\Panel\Identity\SystemApi\Domain\Model\ProvisionedApiAccountResult;
use App\Modules\Panel\Identity\SystemApi\Domain\Repository\ApiAccountAdminRepositoryInterface;
use App\Modules\Panel\Identity\SystemApi\Domain\Repository\SecurityConfigVersionRepositoryInterface;
use Closure;

/**
 * Provisions, updates, and rotates tier-scoped API accounts with strict non-superuser enforcement,
 * one-time secret generation, and immutable configuration version snapshots.
 */
final readonly class ApiAccountProvisioningService
{
    private const string ENTITY_TYPE = 'system_api';

    /** @var Closure|null Optional callback triggered after account mutation (e.g. actor manifest cache bump). */
    private ?Closure $onConfigChanged;

    public function __construct(
        private ApiAccountAdminRepositoryInterface $accountRepo,
        private SecurityConfigVersionRepositoryInterface $versionRepo,
        ?callable $onConfigChanged = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        $this->onConfigChanged = $onConfigChanged !== null ? Closure::fromCallable($onConfigChanged) : null;
    }

    public static function isReservedClusterAccountName(string $name): bool
    {
        return str_starts_with(strtolower(trim($name)), 'cluster_');
    }

    /**
     * Creates a new external User-plane API account and returns its raw key/secret strictly once.
     */
    public function provisionAccount(
        ProvisionApiAccountDto $dto,
        int $actorUserId = 1,
        ?string $requestId = null,
        ?PermissionContext $actorContext = null,
    ): ProvisionedApiAccountResult {
        $this->assertValidProvisioningPolicy($dto, $actorContext);
        $tier = AppTier::tryFromTierId($dto->tierId) ?? AppTier::from('panel');
        [$keyPrefix, $rawApiKey, $keyHash, $rawSecret, $secretHash] = $this->generateCredentials(
            $tier,
            $dto->apiPlane,
            $dto->generateClientSecret
        );

        $accountId = $this->accountRepo->insert($tier->tierId(), [
            'name'                 => trim($dto->name),
            'api_plane'            => $dto->apiPlane->value,
            'bound_user_id'        => $dto->boundUserId,
            'profile_id'           => $dto->profileId,
            'access_id'            => $dto->accessId,
            'ownership_mode'       => $dto->ownershipMode->value,
            'key_prefix'           => $keyPrefix,
            'key_hash'             => $keyHash,
            'secret_hash'          => $secretHash,
            'mtls_fingerprint'     => $dto->mtlsFingerprint !== null ? trim($dto->mtlsFingerprint) : null,
            'allowed_ips_json'     => (string) json_encode(array_values($dto->allowedIps), JSON_UNESCAPED_SLASHES),
            'scopes'               => (string) json_encode(array_values($dto->scopes), JSON_UNESCAPED_SLASHES),
            'rate_limit'           => $dto->rateLimitPerMinute,
            'max_records_per_hour' => $dto->maxRecordsPerHour,
            'expires_at'           => $dto->expiresAt,
            'is_system_account'    => false,
            'is_active'            => $dto->specialAccess === 1,
            'description'          => $dto->description,
            'special_access'       => $dto->specialAccess,
            'created_by'           => max(1, $actorUserId),
            'owner'                => max(1, $actorUserId),
        ]);

        $afterSnapshot = $this->accountRepo->findById($tier->tierId(), $accountId) ?? ['id' => $accountId];
        if ($requestId !== null) {
            $afterSnapshot['_request_id'] = $requestId;
        }
        $versionNo = $this->versionRepo->recordVersion(
            self::ENTITY_TYPE,
            $accountId,
            $tier->tierId(),
            null,
            $afterSnapshot,
            $actorUserId,
            'account_provisioned'
        );
        $this->notifyConfigChanged($tier->tierId(), $accountId);

        return new ProvisionedApiAccountResult(
            accountId: $accountId,
            tierId: $tier->tierId(),
            apiPlane: $dto->apiPlane,
            keyPrefix: $keyPrefix,
            rawApiKey: $rawApiKey,
            rawClientSecret: $rawSecret,
            configVersionNo: $versionNo,
        );
    }

    /**
     * Updates identity bindings, profile/access rules, IP allowlist, or quotas (recording a version diff).
     */
    public function updateAccountBindings(
        int $accountId,
        ProvisionApiAccountDto $dto,
        int $actorUserId = 1,
        ?string $requestId = null,
        ?PermissionContext $actorContext = null,
    ): int {
        $existing = $this->accountRepo->findById($dto->tierId, $accountId);
        if ($existing === null) {
            throw ApiAccountProvisioningException::accountNotFound($accountId);
        }
        $isSystem = !empty($existing['is_system_account']);
        if ($isSystem && $dto->specialAccess === 3) {
            throw ApiAccountProvisioningException::builtInSystemAccountProtected('deletion');
        }
        if (!$isSystem) {
            $this->assertValidProvisioningPolicy($dto, $actorContext);
        } elseif ($actorContext !== null) {
            $this->assertActorCeiling($dto, $actorContext);
        }

        $this->accountRepo->updateBindings($dto->tierId, $accountId, [
            'name'                 => trim($dto->name),
            'bound_user_id'        => $dto->boundUserId,
            'profile_id'           => $dto->profileId,
            'access_id'            => $dto->accessId,
            'ownership_mode'       => $dto->ownershipMode->value,
            'mtls_fingerprint'     => $dto->mtlsFingerprint !== null ? trim($dto->mtlsFingerprint) : null,
            'allowed_ips_json'     => (string) json_encode(array_values($dto->allowedIps), JSON_UNESCAPED_SLASHES),
            'scopes'               => (string) json_encode(array_values($dto->scopes), JSON_UNESCAPED_SLASHES),
            'rate_limit'           => $dto->rateLimitPerMinute,
            'max_records_per_hour' => $dto->maxRecordsPerHour,
            'expires_at'           => $dto->expiresAt,
            'description'          => $dto->description,
            'special_access'       => $dto->specialAccess,
        ]);

        $afterSnapshot = $this->accountRepo->findById($dto->tierId, $accountId) ?? ['id' => $accountId];
        if ($requestId !== null) {
            $afterSnapshot['_request_id'] = $requestId;
        }
        $versionNo = $this->versionRepo->recordVersion(
            self::ENTITY_TYPE,
            $accountId,
            $dto->tierId,
            $existing,
            $afterSnapshot,
            $actorUserId,
            'bindings_updated'
        );
        $this->notifyConfigChanged($dto->tierId, $accountId);

        return $versionNo;
    }

    /**
     * Rotates API key and optional client secret (existing raw key is never readable, only replaceable).
     */
    public function rotateCredentials(
        int $tierId,
        int $accountId,
        bool $rotateClientSecret = false,
        int $actorUserId = 1,
        ?string $requestId = null,
        ?string $secretMode = null,
        ?PermissionContext $actorContext = null,
    ): ProvisionedApiAccountResult {
        $existing = $this->accountRepo->findById($tierId, $accountId);
        if ($existing === null) {
            throw ApiAccountProvisioningException::accountNotFound($accountId);
        }
        $plane = ApiPlane::tryFromSegment((string) ($existing['api_plane'] ?? 'user')) ?? ApiPlane::User;
        if (!empty($existing['is_system_account']) && !$plane->isUser()) {
            throw ApiAccountProvisioningException::builtInSystemAccountProtected('credential_rotation');
        }
        if ($actorContext !== null) {
            $this->assertRotationAuthorized($tierId, $existing, $actorContext);
        }

        $effectiveMode = $this->resolveEffectiveSecretMode($secretMode, $rotateClientSecret);
        if (!in_array($effectiveMode, ['keep', 'rotate', 'revoke'], true)) {
            throw ApiAccountProvisioningException::invalidIdentityBinding(
                'Invalid secret_mode; allowed values are keep, rotate, or revoke.'
            );
        }

        $tier = AppTier::tryFromTierId($tierId) ?? AppTier::from('panel');
        [$keyPrefix, $rawApiKey, $keyHash, $rawSecret, $secretHash] = $this->generateCredentials(
            $tier,
            $plane,
            $effectiveMode === 'rotate'
        );
        $this->accountRepo->updateCredentials(
            $tierId,
            $accountId,
            $keyPrefix,
            $keyHash,
            $secretHash,
            $effectiveMode === 'keep'
        );

        $afterSnapshot = $this->accountRepo->findById($tierId, $accountId) ?? ['id' => $accountId];
        if ($requestId !== null) {
            $afterSnapshot['_request_id'] = $requestId;
        }
        $versionNo = $this->versionRepo->recordVersion(
            self::ENTITY_TYPE,
            $accountId,
            $tierId,
            $existing,
            $afterSnapshot,
            $actorUserId,
            'credentials_rotated'
        );
        $this->notifyConfigChanged($tierId, $accountId);

        return new ProvisionedApiAccountResult(
            accountId: $accountId,
            tierId: $tierId,
            apiPlane: $plane,
            keyPrefix: $keyPrefix,
            rawApiKey: $rawApiKey,
            rawClientSecret: $rawSecret,
            configVersionNo: $versionNo,
        );
    }

    private function assertValidProvisioningPolicy(
        ProvisionApiAccountDto $dto,
        ?PermissionContext $actorContext = null,
    ): void {
        if (trim($dto->name) === '' || $dto->profileId <= 0 || $dto->accessId <= 0) {
            throw ApiAccountProvisioningException::invalidIdentityBinding(
                'Name, positive profile_id, and positive access_id are mandatory.'
            );
        }
        if (self::isReservedClusterAccountName($dto->name)) {
            throw ApiAccountProvisioningException::reservedSystemAccountName(trim($dto->name));
        }
        if ($dto->apiPlane === ApiPlane::System) {
            throw ApiAccountProvisioningException::invalidIdentityBinding(
                'Manual creation of System-plane accounts is forbidden; System plane uses Panel Ed25519 pairing.'
            );
        }
        if ($dto->apiPlane === ApiPlane::User) {
            if ($dto->boundUserId === null || $dto->boundUserId <= 0) {
                throw ApiAccountProvisioningException::invalidIdentityBinding(
                    'User-plane API account requires a positive bound_user_id on the target tier.'
                );
            }
            if ($this->accountRepo->isTierUserSuperuser($dto->tierId, $dto->boundUserId)) {
                throw ApiAccountProvisioningException::superuserForbiddenForExternalKey();
            }
        }
        if ($actorContext !== null) {
            $this->assertActorCeiling($dto, $actorContext);
        }
    }

    /** @param array<string, mixed> $existing */
    private function assertRotationAuthorized(
        int $tierId,
        array $existing,
        PermissionContext $actorContext,
    ): void {
        if ($this->permissionGuard === null) {
            throw ApiAccountProvisioningException::privilegeCeilingExceeded('Missing PermissionGuard context.');
        }
        $this->permissionGuard->assertOperationMfaStepUp($actorContext, self::ENTITY_TYPE, 'edit');
        $boundUserId = (int) ($existing['bound_user_id'] ?? 0);
        if (
            !PermissionGuard::hasSuperuserCapability($actorContext)
            && $boundUserId > 0
            && $this->accountRepo->isTierUserSuperuser($tierId, $boundUserId)
        ) {
            throw ApiAccountProvisioningException::privilegeCeilingExceeded(
                'Cannot rotate credentials for a superuser-bound API account.'
            );
        }
        $rawScopes = $existing['scopes'] ?? [];
        if (is_string($rawScopes) && trim($rawScopes) !== '') {
            $rawScopes = json_decode($rawScopes, true);
        }
        $scopes = is_array($rawScopes) ? array_values(array_filter($rawScopes, 'is_string')) : [];
        $profileId = (int) ($existing['profile_id'] ?? 0);
        $accessId = isset($existing['access_id']) ? (int) $existing['access_id'] : null;
        try {
            $this->permissionGuard->assertDelegatedIdentityCeiling(
                self::ENTITY_TYPE,
                $actorContext,
                $tierId,
                $profileId,
                $accessId,
                $scopes
            );
        } catch (PermissionDeniedException) {
            throw ApiAccountProvisioningException::privilegeCeilingExceeded(
                'Requested tier, profile, access rule, or scopes exceed the acting user capabilities.'
            );
        }
    }

    private function assertActorCeiling(ProvisionApiAccountDto $dto, PermissionContext $actorContext): void
    {
        if ($this->permissionGuard === null) {
            throw ApiAccountProvisioningException::privilegeCeilingExceeded('Missing PermissionGuard context.');
        }
        $this->permissionGuard->assertOperationMfaStepUp($actorContext, self::ENTITY_TYPE, 'edit');
        try {
            $this->permissionGuard->assertDelegatedIdentityCeiling(
                self::ENTITY_TYPE,
                $actorContext,
                $dto->tierId,
                $dto->profileId,
                $dto->accessId,
                $dto->scopes
            );
        } catch (PermissionDeniedException) {
            throw ApiAccountProvisioningException::privilegeCeilingExceeded(
                'Requested tier, profile, access rule, or scopes exceed the acting user capabilities.'
            );
        }
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: string|null, 4: string|null}
     */
    private function generateCredentials(AppTier $tier, ApiPlane $plane, bool $withSecret): array
    {
        $shortId = bin2hex(random_bytes(4));
        $keyPrefix = sprintf('amk_%s_%s_%s', $tier->value, $plane->value, $shortId);
        $rawApiKey = $keyPrefix . '_' . bin2hex(random_bytes(24));
        $keyHash = hash('sha256', $rawApiKey);

        $rawSecret = $withSecret ? 'ams_' . bin2hex(random_bytes(24)) : null;
        $secretHash = $rawSecret !== null ? password_hash($rawSecret, PASSWORD_ARGON2ID) : null;

        return [$keyPrefix, $rawApiKey, $keyHash, $rawSecret, $secretHash];
    }

    private function resolveEffectiveSecretMode(?string $secretMode, bool $rotateClientSecret): string
    {
        if ($secretMode !== null && trim($secretMode) !== '') {
            return strtolower(trim($secretMode));
        }

        return $rotateClientSecret ? 'rotate' : 'keep';
    }

    private function notifyConfigChanged(int $tierId, int $accountId): void
    {
        if ($this->onConfigChanged !== null) {
            ($this->onConfigChanged)($tierId, $accountId);
        }
    }
}
