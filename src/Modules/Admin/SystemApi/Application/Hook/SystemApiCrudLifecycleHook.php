<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\SystemApi\Application\Hook;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Engine\Domain\Contract\RecordLifecycleHookInterface;
use App\Core\Engine\Domain\Event\RecordLifecycleHookContext;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Admin\SystemApi\Domain\Repository\ApiAccountAdminRepositoryInterface;
use App\Modules\Admin\SystemApi\Domain\Repository\SecurityConfigVersionRepositoryInterface;

/**
 * Enforces Zero-Trust `system_api` (`#295`) security invariants on standard Universal CRUD mutations.
 *
 * Prevents bypassing `ApiAccountProvisioningService` via `/api/v1/engine/system_api`:
 * - Blocks manual creation of `api_plane = 'system'`,
 * - Protects built-in `is_system_account = 1` rows from deletion or plane tampering,
 * - Blocks binding an API account to a superuser (`ASVS V8 / Joomla 6`),
 * - Auto-generates cryptographic key hash on create and records `{prefix}core_security_config_versions`.
 *
 * @package App\Modules\Admin\SystemApi\Application\Hook
 */
final readonly class SystemApiCrudLifecycleHook implements RecordLifecycleHookInterface
{
    public function __construct(
        private ApiAccountAdminRepositoryInterface $accountRepo,
        private SecurityConfigVersionRepositoryInterface $versionRepo,
    ) {
    }

    public function supportsModule(string $moduleName, string $phase): bool
    {
        return $moduleName === 'system_api' && in_array($phase, [
            'before_create',
            'before_update',
            'before_delete',
            'after_create',
            'after_update',
            'after_delete',
        ], true);
    }

    public function handle(RecordLifecycleHookContext $context): array
    {
        $tierId = $this->resolveTargetTierId($context);

        return match ($context->phase) {
            'before_create' => $this->guardAndEnrichCreate($context->payload, $tierId),
            'before_update' => $this->guardUpdate($context->payload, $context->snapshot ?? [], $tierId),
            'before_delete' => $this->guardDelete($context->snapshot ?? []),
            default         => $this->recordVersionAfter($context, $tierId),
        };
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function guardAndEnrichCreate(array $payload, int $tierId): array
    {
        $plane = strtolower(trim((string) ($payload['api_plane'] ?? 'user')));
        $resolvedPlane = ApiPlane::tryFromSegment($plane);
        if ($resolvedPlane === null) {
            throw new ValidationException(['api_plane' => 'Invalid api_plane value.']);
        }
        if ($resolvedPlane === ApiPlane::System) {
            throw new ValidationException([
                'api_plane' => 'Manual creation of System-plane API accounts is forbidden.',
            ]);
        }
        if (isset($payload['key_hash']) && trim((string) $payload['key_hash']) !== '') {
            throw new ValidationException([
                'key_hash' => 'Pre-supplied key_hash values are forbidden on API account creation.',
            ]);
        }
        $this->assertValidBindings($payload, $tierId, $plane);

        $tierCode = (AppTier::tryFromTierId($tierId) ?? AppTier::from('panel'))->value;
        $prefix = sprintf('amk_%s_%s_%s', $tierCode, $plane, bin2hex(random_bytes(3)));
        $rawKey = $prefix . '.' . bin2hex(random_bytes(24));
        $payload['key_prefix'] = $prefix;
        $payload['key_hash'] = hash('sha256', $rawKey);
        if (!isset($payload['scopes']) || trim((string) $payload['scopes']) === '') {
            $payload['scopes'] = '[]';
        }
        $payload['tier_id'] = $tierId;
        $payload['is_system_account'] = 0;

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function guardUpdate(array $payload, array $snapshot, int $tierId): array
    {
        $immutable = ['key_hash', 'key_prefix', 'client_secret_hash', 'is_system_account', 'tier_id'];
        foreach ($immutable as $field) {
            if (array_key_exists($field, $payload) && ($snapshot[$field] ?? null) !== $payload[$field]) {
                throw new ValidationException([$field => "Direct modification of {$field} is forbidden."]);
            }
        }

        $isBuiltIn = !empty($snapshot['is_system_account']);
        $nextPlane = strtolower(trim((string) ($payload['api_plane'] ?? $snapshot['api_plane'] ?? 'user')));
        if (ApiPlane::tryFromSegment($nextPlane) === null) {
            throw new ValidationException(['api_plane' => 'Invalid api_plane value.']);
        }
        if (!$isBuiltIn && $nextPlane === 'system') {
            throw new ValidationException(['api_plane' => 'Escalating external account to System plane is forbidden.']);
        }
        if ($isBuiltIn && isset($payload['api_plane']) && $nextPlane !== strtolower((string) $snapshot['api_plane'])) {
            throw new ValidationException(['api_plane' => 'Built-in system account plane cannot be altered.']);
        }
        if ($isBuiltIn && isset($payload['special_access']) && (int) $payload['special_access'] !== 1) {
            throw new ValidationException([
                'special_access' => 'Built-in system API accounts cannot be archived, blocked, or soft-deleted.',
            ]);
        }
        $merged = array_merge($snapshot, $payload);
        if (!$isBuiltIn) {
            $this->assertValidBindings($merged, $tierId, $nextPlane);
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function guardDelete(array $snapshot): array
    {
        if (!empty($snapshot['is_system_account'])) {
            throw new ValidationException(['id' => 'Built-in system API accounts cannot be deleted.']);
        }

        return $snapshot;
    }

    /** @param array<string, mixed> $data */
    private function assertValidBindings(array $data, int $tierId, string $plane): void
    {
        $profileId = (int) ($data['profile_id'] ?? 0);
        $accessId = (int) ($data['access_id'] ?? 0);
        if ($profileId <= 0 || $accessId <= 0) {
            throw new ValidationException([
                'profile_id' => 'Explicit non-empty profile_id and access_id are required.',
            ]);
        }
        $boundUserId = isset($data['bound_user_id']) ? (int) $data['bound_user_id'] : 0;
        if ($plane === 'user' && $boundUserId <= 0) {
            throw new ValidationException(['bound_user_id' => 'User-plane API account requires a bound tier user.']);
        }
        if ($boundUserId > 0 && $this->accountRepo->isTierUserSuperuser($tierId, $boundUserId)) {
            throw new ValidationException([
                'bound_user_id' => 'Binding an external API account to a superuser is forbidden.',
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function recordVersionAfter(RecordLifecycleHookContext $ctx, int $tierId): array
    {
        if ($ctx->recordId !== null && $ctx->recordId > 0) {
            $this->versionRepo->recordVersion(
                'system_api',
                $ctx->recordId,
                $tierId,
                $ctx->snapshot,
                $ctx->payload !== [] ? $ctx->payload : ['deleted' => true],
                max(1, $ctx->actorContext->actorUserId),
                'crud_' . $ctx->phase
            );
        }

        return $ctx->payload;
    }

    private function resolveTargetTierId(RecordLifecycleHookContext $ctx): int
    {
        $prefix = TierRegistry::extractTablePrefix($ctx->module->tableName);
        if ($prefix !== null) {
            return \App\Core\Tier\Domain\Model\AppTier::fromPrefix($prefix)->tierId();
        }

        return max(1, $ctx->actorContext->actorTierId);
    }
}
