<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Permission Context Value Object.
 *
 * Immutable value object carrying the security context of the current
 * HTTP request actor. Created once per request by PermissionContextMiddleware
 * and passed down through the engine stack to PermissionGuard.
 *
 * @package App\Core\Engine\Domain\Model
 */
final readonly class PermissionContext
{
    /**
     * PermissionContext constructor.
     *
     * @param int             $actorUserId       ID of the authenticated user (0 for anonymous).
     * @param string          $actorIp           Remote IP address of the request.
     * @param bool            $isSuperuser       Whether the actor has full superuser privileges.
     * @param bool            $ownerScopeEnabled Whether results should be filtered by owner.
     * @param string|null     $requestId         Optional request correlation UUID.
     * @param array<int, int> $actorStructureIds Structure node IDs actor belongs to.
     * @param int|null        $actorProfileId    Optional assigned functional permission profile ID.
     * @param int             $realUserId        Original authenticated user ID (audit/authorship context).
     * @param string          $realUserName      Original authenticated user username.
     */
    public function __construct(
        public readonly int     $actorUserId,
        public readonly string  $actorIp,
        public readonly bool    $isSuperuser,
        public readonly bool    $ownerScopeEnabled,
        public readonly ?string $requestId = null,
        public readonly array   $actorStructureIds = [],
        public readonly ?int    $actorProfileId = null,
        public readonly int     $realUserId = 0,
        public readonly string  $realUserName = '',
        public readonly int     $actorTierId = 1,
        public readonly ?int    $actorCompanyId = null,
        public readonly ?int    $actorAccessId = null,
        public readonly ?int    $actorStructureId = null,
        public readonly ?int    $actorParentId = null,
        public readonly ?string $actorEmail = null,
        public readonly ?SessionStepUpState $stepUpState = null,
    ) {
    }

    /**
     * Returns a copy of this permission context carrying interactive session MFA step-up state.
     */
    public function withStepUpState(?SessionStepUpState $stepUpState): self
    {
        return new self(
            actorUserId:       $this->actorUserId,
            actorIp:           $this->actorIp,
            isSuperuser:       $this->isSuperuser,
            ownerScopeEnabled: $this->ownerScopeEnabled,
            requestId:         $this->requestId,
            actorStructureIds: $this->actorStructureIds,
            actorProfileId:    $this->actorProfileId,
            realUserId:        $this->realUserId,
            realUserName:      $this->realUserName,
            actorTierId:       $this->actorTierId,
            actorCompanyId:    $this->actorCompanyId,
            actorAccessId:     $this->actorAccessId,
            actorStructureId:  $this->actorStructureId,
            actorParentId:     $this->actorParentId,
            actorEmail:        $this->actorEmail,
            stepUpState:       $stepUpState,
        );
    }

    /**
     * Checks whether the actor is authenticated (non-anonymous).
     *
     * @return bool True if actor has a valid user ID.
     */
    public function isAuthenticated(): bool
    {
        return $this->actorUserId > 0;
    }

    /**
     * Checks whether the request is operating under user impersonation.
     *
     * @return bool True if original real user differs from active effective user.
     */
    public function isImpersonating(): bool
    {
        return $this->realUserId > 0 && $this->realUserId !== $this->actorUserId;
    }

    /**
     * Returns the user ID credited for audit trail logs, record creation, and comments.
     *
     * In normal sessions, this equals actorUserId. Under impersonation, it credits the real original user.
     *
     * @return int Audit actor user ID.
     */
    public function getAuditActorUserId(): int
    {
        return $this->realUserId > 0 ? $this->realUserId : $this->actorUserId;
    }

    /**
     * Returns the actor tier ID (1=platform, 2=helpdesk, 3=user) for audit trail categorization.
     *
     * @return int Actor tier ID.
     */
    public function getAuditActorTierId(): int
    {
        return $this->actorTierId;
    }

    /**
     * Returns the real user name for audit display and comment attribution.
     *
     * @return string Real user name.
     */
    public function getRealUserName(): string
    {
        return $this->realUserName;
    }

    /**
     * Returns the cache scope identifier for actor-scoped metadata caches.
     *
     * @param string $privilegedKey Key used when actor has unrestricted scope.
     * @param string $userPrefix    Prefix prepended to actorUserId for standard scope.
     * @return string Deterministic cache scope key.
     */
    public function getCacheScopeKey(string $privilegedKey = 'su', string $userPrefix = 'u'): string
    {
        $base = $this->isSuperuser ? $privilegedKey : $userPrefix . $this->actorUserId;
        $structIds = array_values(array_unique(array_map('intval', $this->actorStructureIds)));
        sort($structIds);
        $structPart = $structIds !== [] ? implode('-', $structIds) : '0';

        return sprintf(
            '%s_t%d_c%d_s%s',
            $base,
            $this->actorTierId,
            $this->actorCompanyId ?? 0,
            $structPart
        );
    }

    /**
     * Creates an anonymous permission context for unauthenticated requests.
     *
     * @param string      $ipAddress   The remote IP address of the request.
     * @param string|null $requestId   Optional request correlation UUID.
     * @param int         $actorTierId Architectural tier ID (default 1 for platform).
     * @return self Anonymous permission context with no privileges.
     */
    public static function anonymous(
        string  $ipAddress,
        ?string $requestId = null,
        int     $actorTierId = 0
    ): self {
        return new self(
            actorUserId:       0,
            actorIp:           $ipAddress,
            isSuperuser:       false,
            ownerScopeEnabled: false,
            requestId:         $requestId,
            actorStructureIds: [],
            actorTierId:       $actorTierId,
        );
    }

    /**
     * Creates a permission context from a session user data array.
     *
     * @param array<string, mixed>      $sessionUser       Authenticated user data from session.
     * @param string                    $ipAddress         The remote IP address of the request.
     * @param bool                      $ownerScoped       Whether owner scope is active.
     * @param string|null               $requestId         Optional request correlation UUID.
     * @param array<int, int>           $actorStructureIds Structure node IDs actor belongs to.
     * @param array<string, mixed>|null $impersonatorUser  Optional original impersonator user data.
     * @param int                       $actorTierId       Architectural tier ID (default 1 for platform).
     * @return self Hydrated permission context.
     */
    public static function fromSession(
        array   $sessionUser,
        string  $ipAddress,
        bool    $ownerScoped = false,
        ?string $requestId = null,
        array   $actorStructureIds = [],
        ?array  $impersonatorUser = null,
        int     $actorTierId = 1
    ): self {
        $structIds = self::resolveSessionStructureIds($sessionUser, $actorStructureIds);
        $effectiveUserId = (int) ($sessionUser['id'] ?? 0);
        [$realUserId, $realUserName] = self::resolveAuditActorIdentity(
            $sessionUser, $impersonatorUser, $effectiveUserId
        );
        $tierId = isset($sessionUser['tier_id']) ? (int) $sessionUser['tier_id'] : $actorTierId;
        $companyId = isset($sessionUser['company_id']) && (int) $sessionUser['company_id'] > 0
            ? (int) $sessionUser['company_id']
            : null;
        $isSuperuser = (bool) ($sessionUser['is_superuser'] ?? false);
        $profileId = self::resolveSessionNullableInt($sessionUser, 'profile_id', $isSuperuser ? null : 0);
        $accessId = self::resolveSessionNullableInt($sessionUser, 'access_id', $isSuperuser ? 1 : 0);
        $fallbackStructId = $structIds !== [] ? (int) array_first($structIds) : null;
        $structureId = isset($sessionUser['structure_id']) ? (int) $sessionUser['structure_id'] : $fallbackStructId;

        return new self(
            actorUserId:       $effectiveUserId,
            actorIp:           $ipAddress,
            isSuperuser:       $isSuperuser,
            ownerScopeEnabled: $ownerScoped,
            requestId:         $requestId,
            actorStructureIds: $structIds,
            actorProfileId:    $profileId,
            realUserId:        $realUserId,
            realUserName:      $realUserName,
            actorTierId:       $tierId,
            actorCompanyId:    $companyId,
            actorAccessId:     $accessId,
            actorStructureId:  $structureId,
            actorParentId:     isset($sessionUser['parent_id']) ? (int) $sessionUser['parent_id'] : null,
            actorEmail:        self::resolveActiveSessionEmail($sessionUser),
        );
    }

    /** @param array<string, mixed> $sessionUser */
    private static function resolveActiveSessionEmail(array $sessionUser): ?string
    {
        $status = strtolower(trim((string) ($sessionUser['status'] ?? 'active')));
        if ($status !== 'active') {
            return null;
        }
        $rawEmail = isset($sessionUser['email']) && is_string($sessionUser['email'])
            ? strtolower(trim($sessionUser['email']))
            : '';

        return ($rawEmail !== '' && filter_var($rawEmail, FILTER_VALIDATE_EMAIL) !== false)
            ? $rawEmail
            : null;
    }

    /**
     * @param array<string, mixed> $sessionUser
     * @param array<int, int>      $actorStructureIds
     * @return array<int, int>
     */
    private static function resolveSessionStructureIds(array $sessionUser, array $actorStructureIds): array
    {
        if ($actorStructureIds !== []) {
            return $actorStructureIds;
        }
        if (isset($sessionUser['structure_ids']) && is_array($sessionUser['structure_ids'])) {
            return array_map('intval', $sessionUser['structure_ids']);
        }

        return [];
    }

    /**
     * @param array<string, mixed>      $sessionUser
     * @param array<string, mixed>|null $impersonatorUser
     * @return array{0: int, 1: string}
     */
    private static function resolveAuditActorIdentity(
        array $sessionUser,
        ?array $impersonatorUser,
        int $effectiveUserId
    ): array {
        $realId = ($impersonatorUser !== null && isset($impersonatorUser['id']))
            ? (int) $impersonatorUser['id']
            : $effectiveUserId;
        $realName = ($impersonatorUser !== null && isset($impersonatorUser['username']))
            ? (string) $impersonatorUser['username']
            : (string) ($sessionUser['username'] ?? '');

        return [$realId, $realName];
    }

    /** @param array<string, mixed> $sessionUser */
    private static function resolveSessionNullableInt(array $sessionUser, string $key, ?int $nullDefault): ?int
    {
        if (!array_key_exists($key, $sessionUser)) {
            return null;
        }

        return $sessionUser[$key] !== null ? (int) $sessionUser[$key] : $nullDefault;
    }

    /**
     * Creates a privileged superuser permission context.
     *
     * @param int             $actorUserId       Authenticated superuser ID (default 1).
     * @param string          $actorIp           Remote client IP (default '127.0.0.1').
     * @param string|null     $requestId         Optional request correlation UUID.
     * @param array<int, int> $actorStructureIds Structure node IDs (default empty).
     * @param int|null        $actorProfileId    Profile ID (default 1 for admin).
     * @param int             $actorTierId       Architectural tier ID (default 1 for platform).
     * @param int|null        $actorAccessId     Access ID (default 1 for full access).
     * @return self Superuser permission context with unrestricted access.
     */
    public static function createSuperuser(
        int     $actorUserId = 1,
        string  $actorIp = '127.0.0.1',
        ?string $requestId = null,
        array   $actorStructureIds = [],
        ?int    $actorProfileId = 1,
        int     $actorTierId = 1,
        ?int    $actorAccessId = 1
    ): self {
        return new self(
            actorUserId:       $actorUserId,
            actorIp:           $actorIp,
            isSuperuser:       true,
            ownerScopeEnabled: false,
            requestId:         $requestId,
            actorStructureIds: $actorStructureIds,
            actorProfileId:    $actorProfileId,
            actorTierId:       $actorTierId,
            actorAccessId:     $actorAccessId,
        );
    }

    /**
     * Backward-compatible property accessor for aliases (e.g. $userId).
     *
     * @param string $name Property name.
     * @return mixed Property value or null.
     */
    public function __get(string $name): mixed
    {
        if ($name === 'userId') {
            return $this->actorUserId;
        }

        return null;
    }
}

