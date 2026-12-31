<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Compiler\ActorApiCompilerService;
use App\Core\Api\Application\Compiler\ApiManifestInvalidationService;
use App\Core\Api\Application\Compiler\TierApiCompilerService;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Api\Domain\Service\PayloadSanitizer;
use App\Core\Audit\Application\Service\ActionAuditHashChainService;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\SystemApi\Infrastructure\Repository\SqlSecurityConfigVersionRepository;
use PDO;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Unified Zero-Trust observer for Control-Plane security & topology mutations
 * (`Profiles`, `Access`, `SharingPolicies`, `ModuleBuilder`, `SsoProviders`, `ViewTemplates`, `Settings`).
 *
 * Atomically records sanitized snapshots in `{prefix}core_security_config_versions`,
 * appends SHA-256 hash-chained audit logs in `{prefix}logs_audit_actions_records`,
 * and bumps/recompiles `TierCompiledManifest` / `ActorCompiledManifest` epochs across affected tiers.
 *
 * @package App\Core\Api\Application\Security
 */
final readonly class ControlPlaneMutationObserver
{
    public function __construct(
        private ApiManifestInvalidationService $manifestInvalidator,
        private SqlSecurityConfigVersionRepository $versionRepository,
        private ActionAuditHashChainService $hashChainService,
        private PayloadSanitizer $payloadSanitizer = new PayloadSanitizer(),
        private ?AppTier $localTier = null,
        private ?PDO $pdo = null,
    ) {
    }

    public static function fromPdo(
        PDO $pdo,
        ?PermissionGuard $guard = null,
        ?AppTier $localTier = null,
    ): self {
        $resolvedLocal = $localTier ?? self::detectHostingTier($pdo);
        $tierCompiler = new TierApiCompilerService($pdo);
        $actorCompiler = new ActorApiCompilerService($tierCompiler, $guard);

        return new self(
            new ApiManifestInvalidationService($tierCompiler, $actorCompiler),
            new SqlSecurityConfigVersionRepository($pdo, $resolvedLocal->prefix()),
            new ActionAuditHashChainService($pdo),
            new PayloadSanitizer(),
            $resolvedLocal,
            $pdo
        );
    }

    /**
     * Records a Control-Plane security/schema mutation and triggers live manifest invalidation.
     *
     * @param array<string, mixed> $snapshot
     */
    public function recordMutation(
        string $entityType,
        int $entityId,
        string $actionCode,
        array $snapshot,
        AppTier $targetTier,
        ?PermissionContext $ctx = null,
        bool $rebuildTier = false,
    ): void {
        $auditTier = $this->resolveWritableAuditTier($targetTier, $this->localTier);
        $this->persistMutation($entityType, $entityId, $actionCode, $snapshot, $targetTier, $auditTier, $ctx);
        $this->invalidateTierManifest($targetTier, $rebuildTier);
    }

    /**
     * Observes successful (`2xx`) mutating HTTP calls dispatched through admin route groups.
     */
    public function observeAdminRouteMutation(
        string $path,
        ServerRequestInterface $request,
        PermissionContext $ctx,
        int $httpStatus,
    ): void {
        $method = strtoupper($request->getMethod());
        if ($httpStatus < 200 || $httpStatus >= 300 || in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }

        [$entityType, $rebuildTier, $crossTierDefault] = $this->classifyAdminRoute($path);
        if ($entityType === '') {
            return;
        }

        $entityId = preg_match('#/(\d+)(?:/|$)#', $path, $m) === 1 ? (int) $m[1] : 0;
        $rawBody = is_array($request->getParsedBody()) ? $request->getParsedBody() : [];
        $explicitTier = $this->resolveExplicitTargetTier($request, $rawBody);
        $runtimeTier = $this->resolveRequestRuntimeTier($request);
        $targetTier = $this->resolveTargetTier($path, $entityId, $explicitTier, $runtimeTier, $ctx);
        $auditTier = $this->resolveWritableAuditTier($targetTier, $runtimeTier);

        $this->persistMutation(
            $entityType,
            $entityId,
            strtolower($method) . ':' . $path,
            ['path' => $path, 'method' => $method, 'payload' => $rawBody],
            $targetTier,
            $auditTier,
            $ctx
        );
        $this->invalidateTierManifest($targetTier, $rebuildTier);
        if ($explicitTier === null && $crossTierDefault) {
            $this->invalidateOtherTiers($targetTier, $rebuildTier, $runtimeTier);
        }
    }

    /** @param array<string, mixed> $snapshot */
    private function persistMutation(
        string $entityType,
        int $entityId,
        string $actionCode,
        array $snapshot,
        AppTier $targetTier,
        AppTier $auditTier,
        ?PermissionContext $ctx,
    ): void {
        $actorId = ($ctx !== null && $ctx->actorUserId > 0) ? $ctx->actorUserId : 0;
        $ip = ($ctx !== null && $ctx->actorIp !== '') ? $ctx->actorIp : '127.0.0.1';
        $reqId = $ctx?->requestId;
        if ($reqId !== null && $reqId !== '') {
            $snapshot['_request_id'] = $reqId;
        }
        if ($auditTier !== $targetTier) {
            $snapshot['target_tier'] = $targetTier->value;
        }
        $safeSnapshot = $this->sanitizeSnapshot($snapshot);

        $this->versionRepository->recordVersion(
            $entityType,
            max(0, $entityId),
            $targetTier->tierId(),
            null,
            $safeSnapshot,
            $actorId,
            $actionCode
        );
        $this->hashChainService->recordAction(
            $auditTier,
            ApiPlane::System,
            $actorId,
            $entityType,
            $actionCode,
            $entityId > 0 ? $entityId : null,
            ['ip_address' => $ip, 'request_id' => $reqId, 'payload' => $safeSnapshot]
        );
    }

    private function invalidateOtherTiers(
        AppTier $alreadyInvalidated,
        bool $rebuildTier,
        ?AppTier $runtimeTier,
    ): void {
        if ($runtimeTier !== null && !$runtimeTier->isControlPlane()) {
            return;
        }
        foreach (AppTier::cases() as $tier) {
            if ($tier !== $alreadyInvalidated) {
                $this->invalidateTierManifest($tier, $rebuildTier);
            }
        }
    }

    private function invalidateTierManifest(AppTier $tier, bool $rebuildTier): void
    {
        $canRebuildSql = $this->pdo === null
            || SqlTableSchemaHelper::getTableColumns($this->pdo, $tier->prefix() . 'core_module_records') !== [];
        if ($rebuildTier && $canRebuildSql) {
            $this->manifestInvalidator->rebuildTier($tier);
            return;
        }
        $this->manifestInvalidator->invalidateActorsForTier($tier);
    }

    private function resolveTargetTier(
        string $path,
        int $entityId,
        ?AppTier $explicitTier,
        ?AppTier $runtimeTier,
        PermissionContext $ctx,
    ): AppTier {
        if ($runtimeTier !== null && !$runtimeTier->isControlPlane()) {
            return $runtimeTier;
        }
        $routeTier = str_starts_with($path, '/api/v1/server/instances/') && $entityId > 0
            ? AppTier::tryFromTierId($entityId)
            : null;

        return $explicitTier
            ?? $routeTier
            ?? $runtimeTier
            ?? AppTier::tryFromTierId($ctx->actorTierId)
            ?? AppTier::from('panel');
    }

    private function resolveRequestRuntimeTier(ServerRequestInterface $request): ?AppTier
    {
        $attr = $request->getAttribute('app_tier');
        if ($attr instanceof AppTier) {
            return $attr;
        }
        if (is_string($attr) && trim($attr) !== '') {
            $parsed = AppTier::tryFromProfile($attr);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        return $this->localTier;
    }

    private function resolveWritableAuditTier(AppTier $targetTier, ?AppTier $runtimeTier): AppTier
    {
        if ($this->pdo === null) {
            return $targetTier;
        }
        $targetAuditTable = $targetTier->prefix() . 'logs_audit_actions_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $targetAuditTable) !== []) {
            return $targetTier;
        }

        return $runtimeTier ?? $this->localTier ?? AppTier::from('panel');
    }

    private static function detectHostingTier(PDO $pdo): AppTier
    {
        $panelCoreSecurityConfigVersionsTable = AppTier::panel()->coreTable('security_config_versions');
        $resolved = (new TierPrefixResolver(pdo: $pdo))->resolveTier();
        $hasPanelTable = SqlTableSchemaHelper::getTableColumns($pdo, $panelCoreSecurityConfigVersionsTable) !== [];
        if (!$resolved->isControlPlane() || $hasPanelTable) {
            return $resolved;
        }
        $detected = $resolved;
        foreach (AppTier::cases() as $candidate) {
            if ($candidate->isControlPlane()) {
                continue;
            }
            $table = $candidate->prefix() . 'core_security_config_versions';
            if (SqlTableSchemaHelper::getTableColumns($pdo, $table) !== []) {
                $detected = $candidate;
                break;
            }
        }

        return $detected;
    }

    /** @return array{0: string, 1: bool, 2: bool} */
    private function classifyAdminRoute(string $path): array
    {
        return match (true) {
            str_starts_with($path, '/api/v1/profiles'),
            str_starts_with($path, '/api/v1/system/profiles')             => ['system_profiles', false, true],
            str_starts_with($path, '/api/v1/access-definitions')          => ['system_access_definitions', false, true],
            str_starts_with($path, '/api/v1/access'),
            str_starts_with($path, '/api/v1/system/access')               => ['system_access', false, true],
            str_starts_with($path, '/api/v1/security/sharing')            => ['sharing_policies', false, true],
            str_starts_with($path, '/api/v1/system/module-builder')       => ['system_modules', true, false],
            str_starts_with($path, '/api/v1/system/modules/')             => ['system_modules', false, false],
            str_starts_with($path, '/api/v1/system/sso-providers'),
            str_starts_with($path, '/api/v1/sso-providers')               => ['sso_providers', false, true],
            str_starts_with($path, '/api/v1/system/view-templates/import') => ['view_templates', true, false],
            str_starts_with($path, '/api/v1/server/instances')            => ['server_instances', false, false],
            str_starts_with($path, '/api/v1/settings'),
            str_starts_with($path, '/api/v1/system/settings')             => ['system_settings', false, true],
            default                                                       => ['', false, false],
        };
    }

    /** @param array<int|string, mixed> $body */
    private function resolveExplicitTargetTier(ServerRequestInterface $request, array $body): ?AppTier
    {
        $q = $request->getQueryParams();
        $candidates = [
            $q['level'] ?? null,
            $q['scope'] ?? null,
            $q['tier'] ?? null,
            $body['tier'] ?? null,
            $body['level'] ?? null,
            $body['scope'] ?? null,
        ];
        foreach ($candidates as $raw) {
            if (is_string($raw) && trim($raw) !== '') {
                $tier = AppTier::tryFromProfile($raw);
                if ($tier !== null) {
                    return $tier;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private function sanitizeSnapshot(array $snapshot): array
    {
        $encoded = $this->payloadSanitizer->sanitizePayload($snapshot);
        $decoded = json_decode($encoded, true);

        return is_array($decoded) ? $decoded : [];
    }
}
