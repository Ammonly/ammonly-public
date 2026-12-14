<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Immutable Value Object representing the resolved security identity for an API request.
 *
 * Every request across System, User, and Guest planes executes as a concrete actor
 * (`system_panel`, `user_#ID`, `api_key_#ID`, `guest_<tier>`, `local_cron_<tier>`).
 *
 * @package App\Core\Api\Domain\Model
 */
final readonly class ApiActorIdentity
{
    /**
     * @param list<int>         $structureIds
     * @param list<string>|null $grantedScopes
     */
    public function __construct(
        public string $actorKey,
        public AppTier $tier,
        public ApiPlane $plane,
        public int $boundUserId,
        public ?int $profileId = null,
        public ?int $accessId = null,
        public array $structureIds = [],
        public ApiOwnershipMode $ownershipMode = ApiOwnershipMode::User,
        public ?int $apiAccountId = null,
        public ?array $grantedScopes = null,
        public int $rateLimitPerMinute = 600,
        public int $maxRecordsPerHour = 10000,
        public bool $hasSystemRootContext = false,
        public bool $isSuperuserContext = false,
    ) {
    }

    /**
     * Creates a privileged Panel System-Plane actor identity.
     */
    public static function forSystemPanel(AppTier $targetTier, int $actorUserId = 1, ?int $profileId = 1): self
    {
        return new self(
            actorKey:             'system_panel',
            tier:                 $targetTier,
            plane:                ApiPlane::System,
            boundUserId:          max(1, $actorUserId),
            profileId:            $profileId ?? 1,
            accessId:             1,
            structureIds:         [],
            ownershipMode:        ApiOwnershipMode::User,
            apiAccountId:         null,
            grantedScopes:        ['*', 'system'],
            rateLimitPerMinute:   60000,
            maxRecordsPerHour:    1000000,
            hasSystemRootContext: true,
        );
    }

    /**
     * Creates a Guest-Plane actor identity from the tier's built-in `guest_<tier>` API account.
     *
     * @param list<string>|null $scopes
     */
    public static function forGuestTier(
        AppTier $tier,
        int $boundUserId = 1,
        int $profileId = 2,
        int $accessId = 2,
        ApiOwnershipMode $ownershipMode = ApiOwnershipMode::EphemeralToken,
        ?int $apiAccountId = null,
        ?array $scopes = null,
    ): self {
        return new self(
            actorKey:             'guest_' . $tier->value,
            tier:                 $tier,
            plane:                ApiPlane::Guest,
            boundUserId:          max(1, $boundUserId),
            profileId:            $profileId,
            accessId:             $accessId,
            structureIds:         [],
            ownershipMode:        $ownershipMode,
            apiAccountId:         $apiAccountId,
            grantedScopes:        $scopes,
            rateLimitPerMinute:   120,
            maxRecordsPerHour:    500,
            hasSystemRootContext: false,
        );
    }

    /**
     * Creates an actor identity directly from a persisted ApiKey aggregate.
     *
     * @param list<int> $structureIds
     */
    public static function fromApiKey(ApiKey $apiKey, array $structureIds = [], ?AppTier $fallbackTier = null): self
    {
        $tier = ($apiKey->tierId !== null ? AppTier::tryFromTierId($apiKey->tierId) : null)
            ?? $fallbackTier
            ?? AppTier::from('panel');
        $boundUserId = $apiKey->resolveActorUserId();
        $profileId = $apiKey->resolveEffectiveProfileId();
        $accessId = $apiKey->resolveEffectiveAccessId();
        $isSystemAccount = $apiKey->isSystemAccount && $apiKey->apiPlane === ApiPlane::System;

        return new self(
            actorKey:             'api_key_' . $apiKey->id,
            tier:                 $tier,
            plane:                $apiKey->apiPlane,
            boundUserId:          $boundUserId > 0 ? $boundUserId : 0,
            profileId:            ($profileId !== null && $profileId > 0) ? $profileId : null,
            accessId:             $accessId,
            structureIds:         array_values(array_unique(array_map('intval', $structureIds))),
            ownershipMode:        $apiKey->ownershipMode,
            apiAccountId:         $apiKey->id,
            grantedScopes:        $apiKey->scopes,
            rateLimitPerMinute:   $apiKey->rateLimit,
            maxRecordsPerHour:    $apiKey->maxRecordsPerHour,
            hasSystemRootContext: $isSystemAccount,
        );
    }

    /**
     * Builds a PermissionContext suitable for 4-pillar CBAC evaluation via PermissionGuard.
     */
    public function toPermissionContext(string $ipAddress = '127.0.0.1', ?string $requestId = null): PermissionContext
    {
        $normalizedStructs = array_values(array_unique(array_map('intval', $this->structureIds)));
        sort($normalizedStructs);

        $isPrivileged = $this->hasSystemRootContext || $this->isSuperuserContext;

        return new PermissionContext(
            actorUserId:       $this->boundUserId,
            actorIp:           $ipAddress,
            isSuperuser:       $isPrivileged,
            ownerScopeEnabled: !$isPrivileged,
            requestId:         $requestId,
            actorStructureIds: $normalizedStructs,
            actorProfileId:    $this->profileId,
            realUserId:        $this->boundUserId,
            realUserName:      $this->actorKey,
            actorTierId:       $this->tier->tierId(),
            actorAccessId:     $this->accessId,
        );
    }

    /**
     * Computes deterministic SHA-256 PermissionVectorHash for OPcache deduplication.
     */
    public function computePermissionVectorHash(int $tierEpoch, int $actorPermEpoch): string
    {
        $structs = array_values(array_unique(array_map('intval', $this->structureIds)));
        sort($structs);

        $scopes = $this->grantedScopes;
        if ($scopes !== null) {
            $scopes = array_values(array_unique(array_map('strval', $scopes)));
            sort($scopes);
        }

        $payload = [
            'tier'           => $this->tier->value,
            'plane'          => $this->plane->value,
            'profile_id'     => $this->profileId,
            'access_id'      => $this->accessId,
            'structures'     => $structs,
            'ownership_mode' => $this->ownershipMode->value,
            'scopes'         => $scopes,
            'sys_root'       => $this->hasSystemRootContext,
            'is_super'       => $this->isSuperuserContext,
            'tier_epoch'     => $tierEpoch,
            'actor_epoch'    => $actorPermEpoch,
        ];

        return hash('sha256', (string) json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
