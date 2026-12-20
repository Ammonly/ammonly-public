<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\DTO\SyncInvocationContext;
use App\Core\Sync\Domain\Model\SyncProfile;
use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncProfileRepositoryInterface;
use App\Core\Sync\Infrastructure\Client\ClusterSyncPeerClientFactory;
use App\Core\Sync\Infrastructure\Client\Dto\TierApiResponse;
use App\Core\Sync\Infrastructure\Client\TierRestApiClientInterface;
use App\Core\Tier\Domain\Model\AppTier;
use DomainException;

/**
 * Synchronization Orchestrator Service.
 *
 * Coordinates full lifecycle REST API synchronization across isolated tiers,
 * including per-module/per-record ID correlation and tier-scoped ownership bridging.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class SyncOrchestratorService implements SyncOrchestratorServiceInterface
{
    private SyncTargetMutationExecutor $mutationExecutor;

    public function __construct(
        private SyncProfileRepositoryInterface $profileRepo,
        private SyncIdentityMapRepositoryInterface $identityMap,
        private SyncAuditRepositoryInterface $auditRepo,
        private SyncEligibilityGuard $eligibilityGuard,
        private SyncPayloadTransformer $transformer,
        private TierRestApiClientInterface $crmClient,
        private TierRestApiClientInterface $helpdeskClient,
        private ?SyncIdentityOwnershipBridgeService $ownershipBridge = null,
        private ?SyncRecordIdMapperService $idMapper = null,
        private ?TierRestApiClientInterface $shopClient = null,
        private ?TierRestApiClientInterface $panelClient = null,
        ?SyncTargetMutationExecutor $mutationExecutor = null,
        private ?ClusterSyncPeerClientFactory $peerClientFactory = null,
    ) {
        $this->mutationExecutor = $mutationExecutor ?? new SyncTargetMutationExecutor(
            $this->identityMap,
            $this->auditRepo
        );
    }

    public function syncRecord(
        string $sourceTier,
        string $sourceModule,
        int    $recordId,
        ?int   $profileId = null,
        string $operation = 'update'
    ): array {
        $profile = $profileId !== null
            ? $this->profileRepo->findById($profileId)
            : $this->profileRepo->findDefaultProfile();

        $targetModule = $profile === null || !$profile->isActive
            ? null
            : $profile->resolveTargetModule($sourceModule);
        if ($profile === null || !$profile->isActive || $targetModule === null) {
            $reason = $profile === null || !$profile->isActive
                ? 'Sync profile inactive or missing'
                : sprintf("Module '%s' is not mapped in sync profile.", $sourceModule);

            return ['status' => 'skipped', 'reason' => $reason];
        }

        $ctx = new SyncInvocationContext(
            profile: $profile,
            sourceTier: $sourceTier,
            targetTier: $profile->resolveTargetTier($sourceTier),
            sourceModule: $sourceModule,
            targetModule: $targetModule,
            recordId: $recordId,
            traceId: bin2hex(random_bytes(16))
        );

        SyncExecutionContext::enter($sourceModule, $recordId);
        try {
            if ($operation === 'delete' || $operation === 'unshare') {
                $existingTargetId = $this->resolveTargetRecordId($ctx);
                $targetClient = $this->clientForTier($ctx->targetTier);

                return $this->mutationExecutor->executeDeleteOrUnshare(
                    $operation,
                    $existingTargetId,
                    $targetClient,
                    $ctx
                );
            }

            return $this->processReplication($ctx, $operation);
        } finally {
            SyncExecutionContext::leave($sourceModule, $recordId);
        }
    }

    public function retrySync(int $auditId): array
    {
        $targetEvent = $this->auditRepo->findById($auditId);
        if ($targetEvent === null) {
            return ['status' => 'failed', 'error' => 'Audit record not found'];
        }

        return $this->syncRecord(
            (string) $targetEvent['source_tier'],
            (string) $targetEvent['module_name'],
            (int) $targetEvent['source_record_id'],
            isset($targetEvent['profile_id']) ? (int) $targetEvent['profile_id'] : null,
            'update'
        );
    }

    private function processReplication(SyncInvocationContext $ctx, string $operation): array
    {
        $sourceClient = $this->clientForTier($ctx->sourceTier);
        $sourceResponse = $sourceClient->get("/api/v1/engine/{$ctx->sourceModule}/{$ctx->recordId}", [], $ctx->traceId);

        if (!$sourceResponse->isSuccess()) {
            return $this->mutationExecutor->recordSourceFetchFailure($ctx, 'GET', $sourceResponse);
        }

        $sourceData = $sourceResponse->data['data'] ?? $sourceResponse->data;
        if (!$this->isEligibleForSync($ctx, $sourceData)) {
            return ['status' => 'skipped', 'reason' => 'Not eligible for cross-tier replication'];
        }

        return $this->replicateToTarget($ctx, $sourceData, $operation);
    }

    /** @param array<string, mixed> $sourceData */
    private function isEligibleForSync(SyncInvocationContext $ctx, array $sourceData): bool
    {
        $eligible = $this->eligibilityGuard->isEligibleForProfile(
            $ctx->sourceTier,
            $ctx->targetTier,
            $ctx->sourceModule,
            $sourceData,
            $ctx->profile
        );
        if ($eligible) {
            return true;
        }

        $this->mutationExecutor->logAudit($ctx, 'SKIP', "/api/v1/engine/{$ctx->targetModule}", 'skipped', [
            'diff_summary' => ['reason' => 'Record excluded by SyncProfile rules or eligibility guard'],
        ]);

        return false;
    }

    /** @param array<string, mixed> $sourceData */
    private function replicateToTarget(SyncInvocationContext $ctx, array $sourceData, string $operation): array
    {
        $sourceHash = hash('sha256', (string) json_encode($sourceData, JSON_UNESCAPED_SLASHES));
        $mapping = $this->identityMap->findMapping(
            $ctx->sourceTier,
            $ctx->sourceModule,
            $ctx->recordId,
            $ctx->targetTier,
            $ctx->targetModule
        );
        $existingTargetId = $mapping !== null && isset($mapping['target_record_id'])
            ? (int) $mapping['target_record_id']
            : $this->resolveTargetRecordId($ctx);

        if (
            $operation === 'update'
            && $existingTargetId !== null
            && $existingTargetId > 0
            && ($mapping['source_version_hash'] ?? '') === $sourceHash
        ) {
            return [
                'status'           => 'skipped',
                'reason'           => 'Identical version hash: no changes detected',
                'target_record_id' => $existingTargetId,
            ];
        }

        $this->hydrateMissingParents($ctx->sourceTier, $ctx->targetTier, $sourceData, $ctx->profile);

        try {
            $transformed = $this->transformer->transform(
                $ctx->sourceModule,
                $ctx->targetModule,
                $ctx->sourceTier,
                $ctx->targetTier,
                $sourceData,
                $ctx->profile
            );
        } catch (DomainException $e) {
            $auditId = $this->mutationExecutor->logAudit(
                $ctx,
                'TRANSFORM',
                "/api/v1/engine/{$ctx->targetModule}",
                'failed',
                [
                    'http_status'  => 422,
                    'diff_summary' => ['error' => $e->getMessage()],
                ]
            );

            return ['status' => 'failed', 'audit_id' => $auditId, 'error' => $e->getMessage()];
        }

        if (
            $ctx->sourceModule === 'comments'
            && $this->ownershipBridge !== null
            && $this->isCrmHelpdeskPair($ctx->sourceTier, $ctx->targetTier)
        ) {
            $this->ownershipBridge->enrichCommentAuthorship($transformed, $sourceData, $ctx->sourceTier);
        }

        return $this->sendPayloadToTarget($ctx, $sourceData, $transformed, $existingTargetId, $sourceHash);
    }

    /**
     * @param array<string, mixed> $sourceData
     * @param array<string, mixed> $transformed
     * @return array<string, mixed>
     */
    private function sendPayloadToTarget(
        SyncInvocationContext $ctx,
        array $sourceData,
        array $transformed,
        ?int $existingTargetId,
        string $sourceHash
    ): array {
        $targetClient = $this->clientForTier($ctx->targetTier);

        if ($existingTargetId === null || $existingTargetId <= 0) {
            $apiRes = $targetClient->post("/api/v1/engine/{$ctx->targetModule}", $transformed, $ctx->traceId);
            $targetId = $apiRes->extractRecordId() ?? 0;
            $httpMethod = 'POST';
        } else {
            $apiRes = $targetClient->put(
                "/api/v1/engine/{$ctx->targetModule}/{$existingTargetId}",
                $transformed,
                $ctx->traceId
            );
            $targetId = $existingTargetId;
            $httpMethod = 'PUT';
        }

        $status = $apiRes->isSuccess() ? 'success' : 'failed';
        if ($apiRes->isSuccess() && $targetId > 0) {
            $this->persistMappingAndBridgeOwnership($ctx, $sourceData, $transformed, $targetId, $sourceHash, $apiRes);
        }

        $url = "/api/v1/engine/{$ctx->targetModule}" . ($httpMethod === 'PUT' ? "/{$targetId}" : '');
        $auditId = $this->mutationExecutor->logAudit($ctx, $httpMethod, $url, $status, [
            'http_status'      => $apiRes->statusCode,
            'duration_ms'      => $apiRes->durationMs,
            'target_record_id' => $targetId,
            'request_payload'  => $transformed,
            'response_payload' => $apiRes->data,
        ]);

        return [
            'status'           => $status,
            'target_record_id' => $targetId,
            'audit_id'         => $auditId,
            'trace_id'         => $ctx->traceId,
            'http_status'      => $apiRes->statusCode,
        ];
    }

    /**
     * @param array<string, mixed> $sourceData
     * @param array<string, mixed> $transformed
     */
    private function persistMappingAndBridgeOwnership(
        SyncInvocationContext $ctx,
        array $sourceData,
        array $transformed,
        int $targetId,
        string $sourceHash,
        TierApiResponse $apiRes
    ): void {
        $targetHash = hash('sha256', (string) json_encode($apiRes->data, JSON_UNESCAPED_SLASHES));
        $baseMapping = new SyncIdentityMapPayloadDto(
            profileId: $ctx->profile->id,
            sourceTier: $ctx->sourceTier,
            sourceModule: $ctx->sourceModule,
            sourceRecordId: $ctx->recordId,
            targetTier: $ctx->targetTier,
            targetModule: $ctx->targetModule,
            targetRecordId: $targetId,
            sourceVersionHash: $sourceHash,
            targetVersionHash: $targetHash,
        );

        if ($this->idMapper !== null) {
            $this->idMapper->recordFullMapping($baseMapping, $sourceData, $transformed);
        } else {
            $this->identityMap->recordMapping($baseMapping);
        }

        if ($ctx->sourceModule === 'tickets' && $this->ownershipBridge !== null) {
            if ($ctx->sourceTier === 'crm' && $ctx->targetTier === 'helpdesk') {
                $this->ownershipBridge->syncCrmTicketContactsToHelpdeskCoOwners($ctx->recordId, $targetId);
            } elseif ($ctx->sourceTier === 'helpdesk' && $ctx->targetTier === 'crm') {
                $this->ownershipBridge->syncHelpdeskUsersToCrmTicketContacts($ctx->recordId, $targetId, $sourceData);
            }
        }
    }

    private function isCrmHelpdeskPair(string $sourceTier, string $targetTier): bool
    {
        return ($sourceTier === 'crm' && $targetTier === 'helpdesk')
            || ($sourceTier === 'helpdesk' && $targetTier === 'crm');
    }

    private function resolveTargetRecordId(SyncInvocationContext $ctx): ?int
    {
        $mapping = $this->identityMap->findMapping(
            $ctx->sourceTier,
            $ctx->sourceModule,
            $ctx->recordId,
            $ctx->targetTier,
            $ctx->targetModule
        );

        return $mapping !== null && isset($mapping['target_record_id'])
            ? (int) $mapping['target_record_id']
            : $this->identityMap->resolveTargetId(
                $ctx->sourceTier,
                $ctx->sourceModule,
                $ctx->recordId,
                $ctx->targetTier,
                $ctx->targetModule
            );
    }

    /** @param array<string, mixed> $sourceData */
    private function hydrateMissingParents(
        string $sourceTier,
        string $targetTier,
        array $sourceData,
        SyncProfile $profile
    ): void {
        foreach (['company_id' => 'companies', 'ticket_id' => 'tickets'] as $fk => $parentMod) {
            $parentId = (int) ($sourceData[$fk] ?? 0);
            if ($parentId > 0 && !SyncExecutionContext::isSuppressed($parentMod, $parentId)) {
                $mapped = $this->identityMap->resolveTargetId(
                    $sourceTier,
                    $parentMod,
                    $parentId,
                    $targetTier,
                    $parentMod
                );
                if ($mapped === null) {
                    $this->syncRecord($sourceTier, $parentMod, $parentId, $profile->id, 'update');
                }
            }
        }
    }

    private function clientForTier(string $tier): TierRestApiClientInterface
    {
        $normalized = strtolower(trim($tier));

        return match ($normalized) {
            'crm'      => $this->crmClient,
            'helpdesk' => $this->helpdeskClient,
            'shop'     => $this->shopClient ?? throw new DomainException('Shop peer API client is not configured.'),
            'panel'    => $this->panelClient ?? throw new DomainException('Panel peer API client is not configured.'),
            default    => $this->resolveCustomExtensionTierClient($normalized),
        };
    }

    private function resolveCustomExtensionTierClient(string $normalizedTier): TierRestApiClientInterface
    {
        $appTier = AppTier::tryFrom($normalizedTier);
        $client = ($appTier !== null && $this->peerClientFactory !== null)
            ? $this->peerClientFactory->createOptionalForTier($appTier)
            : null;
        if ($client !== null) {
            return $client;
        }

        throw new DomainException(sprintf('Unsupported sync tier: %s', $normalizedTier));
    }
}
