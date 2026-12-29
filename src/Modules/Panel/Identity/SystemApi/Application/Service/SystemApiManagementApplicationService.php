<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\SystemApi\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiActorIdentity;
use App\Core\Api\Domain\Model\ApiMethodDefinition;
use App\Core\Api\Domain\Model\ApiOwnershipMode;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\SystemApi\Application\DTO\ProvisionApiAccountDto;
use App\Modules\Panel\Identity\SystemApi\Domain\Exception\ApiAccountProvisioningException;
use App\Modules\Panel\Identity\SystemApi\Domain\Repository\ApiAccountAdminRepositoryInterface;
use App\Modules\Panel\Identity\SystemApi\Domain\Repository\SecurityConfigVersionRepositoryInterface;
use App\Shared\Utils\JsonArrayHelper;
use InvalidArgumentException;
use Yiisoft\Validator\Validator;

/**
 * Application service orchestrating System API (`#295`) account queries, version snapshots, and DTO hydration.
 *
 * @package App\Modules\Panel\Identity\SystemApi\Application\Service
 */
final readonly class SystemApiManagementApplicationService
{
    public function __construct(
        private ApiAccountAdminRepositoryInterface $accountRepo,
        private ?SecurityConfigVersionRepositoryInterface $versionRepo = null,
    ) {
    }

    public static function fromControllerArgs(
        object $accountSource,
        ?object $versionSource = null,
    ): self {
        if ($accountSource instanceof self) {
            return $accountSource;
        }
        if (!$accountSource instanceof ApiAccountAdminRepositoryInterface) {
            throw new InvalidArgumentException('Valid API account admin repository is required.');
        }
        $resolvedVersionRepo = $versionSource instanceof SecurityConfigVersionRepositoryInterface
            ? $versionSource
            : null;

        return new self($accountSource, $resolvedVersionRepo);
    }

    /**
     * @return array{
     *     users: list<array<string, mixed>>,
     *     profiles: list<array<string, mixed>>,
     *     access: list<array<string, mixed>>
     * }
     */
    public function listBindingOptions(int $tierId): array
    {
        return $this->accountRepo->listBindingOptions($tierId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listVersions(string $moduleName, int $accountId, int $tierId, int $limit = 30): array
    {
        return $this->versionRepo !== null
            ? $this->versionRepo->listVersions($moduleName, $accountId, $tierId, $limit)
            : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findVersion(string $moduleName, int $accountId, int $tierId, int $versionNo): ?array
    {
        return ($this->versionRepo !== null && $versionNo > 0)
            ? $this->versionRepo->findVersion($moduleName, $accountId, $tierId, $versionNo)
            : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listByTier(int $tierId): array
    {
        return $this->accountRepo->listByTier($tierId);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findAccountById(int $tierId, int $accountId): ?array
    {
        return $this->accountRepo->findById($tierId, $accountId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listAccountLogs(int $tierId, int $accountId, int $limit): array
    {
        return $this->accountRepo->listAccountLogs($tierId, $accountId, $limit);
    }

    /**
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $snap
     */
    public function buildRollbackDto(AppTier $tier, array $existing, array $snap): ProvisionApiAccountDto
    {
        $merged = array_merge($existing, $snap);
        $plane = ApiPlane::tryFromSegment((string) ($merged['api_plane'] ?? 'user')) ?? ApiPlane::User;
        $rawMode = is_string($merged['ownership_mode'] ?? null) ? $merged['ownership_mode'] : null;
        $own = ApiOwnershipMode::tryFromValue($rawMode);

        return new ProvisionApiAccountDto(
            tierId:             $tier->tierId(),
            name:               (string) ($merged['name'] ?? 'API Account'),
            apiPlane:           $plane,
            boundUserId:        isset($merged['bound_user_id']) ? (int) $merged['bound_user_id'] : null,
            profileId:          max(1, (int) ($merged['profile_id'] ?? 1)),
            accessId:           max(1, (int) ($merged['access_id'] ?? 1)),
            ownershipMode:      $own,
            scopes:             $this->decodeStringList($merged['scopes'] ?? null),
            allowedIps:         $this->decodeStringList($merged['allowed_ips'] ?? null),
            mtlsFingerprint:    is_string($merged['mtls_fingerprint'] ?? null) ? $merged['mtls_fingerprint'] : null,
            rateLimitPerMinute: max(1, (int) ($merged['rate_limit'] ?? 120)),
            maxRecordsPerHour:  max(1, (int) ($merged['max_records_per_hour'] ?? 10000)),
            expiresAt:          is_string($merged['expires_at'] ?? null) ? $merged['expires_at'] : null,
            specialAccess:      isset($merged['special_access']) ? (int) $merged['special_access'] : 1,
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    public function hydrateProvisionDto(AppTier $tier, array $body): ProvisionApiAccountDto
    {
        $plane = ApiPlane::tryFromSegment((string) ($body['api_plane'] ?? 'user')) ?? ApiPlane::User;
        $rawOwn = is_string($body['ownership_mode'] ?? null) ? $body['ownership_mode'] : null;
        $dto = new ProvisionApiAccountDto(
            tierId: $tier->tierId(),
            name: (string) ($body['name'] ?? ''),
            apiPlane: $plane,
            boundUserId: isset($body['bound_user_id']) ? (int) $body['bound_user_id'] : null,
            profileId: (int) ($body['profile_id'] ?? 0),
            accessId: (int) ($body['access_id'] ?? 0),
            ownershipMode: ApiOwnershipMode::tryFromValue($rawOwn),
            scopes: $this->decodeStringList($body['scopes'] ?? null),
            allowedIps: $this->decodeStringList($body['allowed_ips'] ?? null),
            mtlsFingerprint: is_string($body['mtls_fingerprint'] ?? null) ? $body['mtls_fingerprint'] : null,
            rateLimitPerMinute: max(1, (int) ($body['rate_limit'] ?? 600)),
            maxRecordsPerHour: max(1, (int) ($body['max_records_per_hour'] ?? 10000)),
            expiresAt: is_string($body['expires_at'] ?? null) ? $body['expires_at'] : null,
            generateClientSecret: !empty($body['generate_client_secret']),
            description: (string) ($body['description'] ?? ''),
            specialAccess: isset($body['special_access']) ? (int) $body['special_access'] : 1,
        );
        $validation = (new Validator())->validate($dto);
        if (!$validation->isValid()) {
            throw ApiAccountProvisioningException::invalidIdentityBinding(
                implode('; ', $validation->getErrorMessages())
            );
        }

        return $dto;
    }

    /**
     * @param array<string, mixed> $row
     */
    public function buildActorFromAccountRow(AppTier $tier, array $row): ApiActorIdentity
    {
        $plane = ApiPlane::tryFromSegment((string) ($row['api_plane'] ?? 'user')) ?? ApiPlane::User;
        $rawOwn = is_string($row['ownership_mode'] ?? null) ? $row['ownership_mode'] : null;
        $scopes = $this->decodeStringList($row['scopes'] ?? null);

        return new ApiActorIdentity(
            actorKey: 'api_key_' . (int) ($row['id'] ?? 0),
            tier: $tier,
            plane: $plane,
            boundUserId: max(1, (int) ($row['bound_user_id'] ?? 1)),
            profileId: isset($row['profile_id']) ? (int) $row['profile_id'] : null,
            accessId: isset($row['access_id']) ? (int) $row['access_id'] : null,
            structureIds: [],
            ownershipMode: ApiOwnershipMode::tryFromValue($rawOwn),
            apiAccountId: (int) ($row['id'] ?? 0),
            grantedScopes: $scopes !== [] ? $scopes : null,
            rateLimitPerMinute: max(1, (int) ($row['rate_limit'] ?? 600)),
            maxRecordsPerHour: max(1, (int) ($row['max_records_per_hour'] ?? 10000)),
            hasSystemRootContext: !empty($row['is_system_account']) && $plane === ApiPlane::System,
        );
    }

    /**
     * @param array<string, ApiMethodDefinition> $methods
     * @return list<array<string, mixed>>
     */
    public function summarizeCompiledMethods(AppTier $tier, array $methods): array
    {
        return array_values(array_map(static fn(ApiMethodDefinition $def): array => [
            'method_code'           => $def->methodCode,
            'http_method'           => $def->httpMethod,
            'route'                 => $def->canonicalPlaneRoutePattern($tier),
            'module'                => $def->moduleName,
            'capability_type'       => $def->capabilityType,
            'capability_key'        => $def->capabilityKey,
            'requires_idempotency'  => $def->requiresIdempotency,
            'requires_step_up_sudo' => $def->requiresStepUpSudo,
        ], $methods));
    }

    /** @return list<string> */
    private function decodeStringList(mixed $raw): array
    {
        if (is_string($raw) && trim($raw) !== '') {
            $raw = JsonArrayHelper::decode($raw);
        }

        return is_array($raw) ? array_values(array_filter($raw, 'is_string')) : [];
    }
}
