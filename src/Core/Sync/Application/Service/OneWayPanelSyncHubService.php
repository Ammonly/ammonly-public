<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Client\TierApiResponse;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Model\SyncProfile;
use App\Core\Sync\Domain\Repository\SyncAuditRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncProfileRepositoryInterface;
use App\Core\Sync\Vault\Application\Service\PanelOnDemandHydrationOrchestrator;
use App\Core\Tier\Domain\Model\AppTier;
use DomainException;
use PDO;

/**
 * Strictly One-Way Panel Sync & Control-Plane Hub (`Always Panel -> Tier System API`).
 *
 * Orchestrates cross-tier data synchronization (`Shop <-> CRM`, `CRM <-> Helpdesk`) exclusively
 * from `Panel` by pulling `{source}/system/sync/outbox`, mapping surrogate IDs & payloads,
 * pushing to `{target}/system/sync/inbox` with `Idempotency-Key`, and acknowledging `{source}/system/sync/ack`.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class OneWayPanelSyncHubService
{
    private const string ENDPOINT_SYNC_INBOX = '/sync/inbox';
    private const string HTTP_ERROR_PREFIX = 'HTTP ';
    private const string SYNC_KEY_PREFIX = 'sync-';

    private AppTier $executingTier;
    private FormSubmissionSyncCorrelationRecorder $formCorrelationRecorder;
    private PanelOnDemandHydrationOrchestrator $hydrationOrchestrator;

    public function __construct(
        private TierApiClientInterface $apiClient,
        private SyncProfileRepositoryInterface $profileRepo,
        private SyncIdentityMapRepositoryInterface $identityMap,
        private SyncPayloadTransformer $transformer,
        ?AppTier $executingTier = null,
        private ?WorkflowNewsletterSyncService $newsletterSync = null,
        ?SyncAuditRepositoryInterface $auditRepo = null,
        ?PDO $panelPdo = null,
        ?PanelOnDemandHydrationOrchestrator $hydrationOrchestrator = null,
    ) {
        $this->executingTier = $executingTier ?? AppTier::from('panel');
        if (!$this->executingTier->isControlPlane()) {
            throw new DomainException('OneWayPanelSyncHubService may execute exclusively on the Panel tier.');
        }
        $this->formCorrelationRecorder = new FormSubmissionSyncCorrelationRecorder($this->identityMap, $auditRepo);
        $this->hydrationOrchestrator = $hydrationOrchestrator ?? new PanelOnDemandHydrationOrchestrator(
            $this->apiClient,
            $this->identityMap,
            $panelPdo,
            $auditRepo
        );
    }

    public static function fromPanelPdo(PDO $panelPdo, ?string $basePath = null): self
    {
        $root = $basePath ?? dirname(__DIR__, 5);
        $panel = AppTier::from('panel');
        $client = new \App\Core\Api\Client\ClusterAwareTierApiClient(
            $panel,
            null,
            new \App\Core\Tier\Application\Service\TierTopologyService($panelPdo),
            new \App\Core\Tier\Application\Service\ClusterPeerKeyStore($root),
            new \App\Core\Security\Cryptography\TierCryptographicSigner(),
            $root
        );
        $identityMap = new \App\Core\Sync\Infrastructure\Repository\SqlSyncIdentityMapRepository($panelPdo);

        return new self(
            $client,
            new \App\Core\Sync\Infrastructure\Repository\SqlSyncProfileRepository($panelPdo),
            $identityMap,
            new SyncPayloadTransformer($identityMap),
            $panel,
            WorkflowNewsletterSyncService::createFromPdo($panelPdo, $client, $root),
            new \App\Core\Sync\Infrastructure\Repository\SqlSyncAuditRepository($panelPdo),
            $panelPdo
        );
    }

    public function hydrationOrchestrator(): PanelOnDemandHydrationOrchestrator
    {
        return $this->hydrationOrchestrator;
    }

    /** @param array<string, mixed> $payloadOrQuery */
    public function callSystemPlane(
        AppTier $targetTier, string $method, string $systemEndpoint,
        array $payloadOrQuery = [], ?string $idempotencyKey = null,
    ): TierApiResponse {
        $p = ApiPlane::System;
        return match (strtoupper($method)) {
            'GET'    => $this->apiClient->get($targetTier, $systemEndpoint, $payloadOrQuery, $p),
            'POST'   => $this->apiClient->post($targetTier, $systemEndpoint, $payloadOrQuery, $p, $idempotencyKey),
            'PUT'    => $this->apiClient->put($targetTier, $systemEndpoint, $payloadOrQuery, $p, $idempotencyKey),
            'DELETE' => $this->apiClient->delete($targetTier, $systemEndpoint, $p, $idempotencyKey),
            default  => throw new DomainException(sprintf('Unsupported HTTP verb [%s].', $method)),
        };
    }

    /**
     * Drains one outbox batch from `$sourceTier`, replicates to `$targetTier`, and acknowledges `$sourceTier`.
     *
     * @return array{pulled: int, acked: int, failed: int}
     */
    public function drainTierOutbox(
        AppTier $sourceTier,
        AppTier $targetTier,
        ?int $profileId = null,
        int $limit = 50,
    ): array {
        $profile = $this->resolveProfileForPair($sourceTier, $targetTier, $profileId);
        if ($profile === null || !$profile->isActive) {
            return ['pulled' => 0, 'acked' => 0, 'failed' => 0];
        }

        $outboxRes = $this->apiClient->get(
            $sourceTier,
            '/sync/outbox',
            ['limit' => max(1, min(100, $limit))],
            ApiPlane::System
        );
        $rawItems = is_array($outboxRes->data['items'] ?? null) ? $outboxRes->data['items'] : [];
        if (!$outboxRes->isSuccessful() || $rawItems === []) {
            return ['pulled' => 0, 'acked' => 0, 'failed' => 0];
        }

        [$ackedUuids, $failedMap] = [[], []];
        foreach ($rawItems as $item) {
            $uuid = is_array($item) ? trim((string) ($item['event_uuid'] ?? '')) : '';
            if ($uuid === '') {
                continue;
            }
            $err = $this->replicateSingleOutboxItem($sourceTier, $targetTier, $profile, $item, $uuid);
            if ($err === null) {
                $ackedUuids[] = $uuid;
            } else {
                $failedMap[$uuid] = $err;
            }
        }

        $ackRes = $this->apiClient->post(
            $sourceTier,
            '/sync/ack',
            ['acked_uuids' => $ackedUuids, 'failed' => $failedMap],
            ApiPlane::System
        );
        if (!$ackRes->isSuccessful()) {
            error_log(sprintf(
                '[OneWayPanelSyncHubService] Failed acknowledging %s outbox (HTTP %d): %s',
                $sourceTier->value,
                $ackRes->statusCode,
                $ackRes->error ?? 'unknown error'
            ));
        }

        return [
            'pulled' => count($rawItems),
            'acked'  => $ackRes->isSuccessful() ? count($ackedUuids) : 0,
            'failed' => count($failedMap),
        ];
    }

    /** @param array<string, mixed> $item */
    private function replicateSingleOutboxItem(
        AppTier $sourceTier,
        AppTier $targetTier,
        SyncProfile $profile,
        array $item,
        string $uuid,
    ): ?string {
        $sourceModule = (string) ($item['module_name'] ?? '');
        $sourceRecordId = (int) ($item['record_id'] ?? 0);
        $operation = (string) ($item['operation'] ?? 'upsert');
        $rawPayload = is_array($item['payload'] ?? null) ? $item['payload'] : [];

        $vaultOutcome = $this->hydrationOrchestrator->tryHandleOutboxEvent(
            $sourceTier,
            $targetTier,
            $profile,
            $item,
            $uuid
        );
        if ($vaultOutcome['handled']) {
            return $vaultOutcome['error'];
        }

        return match (true) {
            $this->newsletterSync !== null
                && $sourceRecordId > 0
                && in_array($sourceModule, ['shop_newsletter', 'newsletter'], true) =>
                $this->replicateNewsletterOutboxItem($sourceTier, $sourceRecordId, $operation),
            $sourceModule === 'shop_forms'
                && $sourceTier->isStorefront()
                && $targetTier === AppTier::crm()
                && ($profile->hasModule('shop_forms') || $profile->hasModule('forms')) =>
                $this->formCorrelationRecorder->replicateViaSystemApi(
                    $this->apiClient, $sourceTier, $targetTier, $profile,
                    [
                        'record_id' => $sourceRecordId, 'operation' => $operation,
                        'payload' => $rawPayload, 'uuid' => $uuid,
                    ]
                ),
            default => $this->replicateProfileMappedOutboxItem($sourceTier, $targetTier, $profile, $item, $uuid),
        };
    }

    /** @param array<string, mixed> $item */
    private function replicateProfileMappedOutboxItem(
        AppTier $sourceTier,
        AppTier $targetTier,
        SyncProfile $profile,
        array $item,
        string $uuid,
    ): ?string {
        $sourceModule = (string) ($item['module_name'] ?? '');
        $targetModule = $profile->resolveTargetModule($sourceModule);
        if ($targetModule === null) {
            return null;
        }
        $payloadHash = isset($item['payload_hash']) && is_string($item['payload_hash']) && $item['payload_hash'] !== ''
            ? $item['payload_hash']
            : null;

        return $this->dispatchMappedOutboxItem($sourceTier, $targetTier, $profile, [
            'source_module'    => $sourceModule,
            'target_module'    => $targetModule,
            'source_record_id' => (int) ($item['record_id'] ?? 0),
            'operation'        => (string) ($item['operation'] ?? 'upsert'),
            'payload'          => is_array($item['payload'] ?? null) ? $item['payload'] : [],
            'payload_hash'     => $payloadHash,
            'uuid'             => $uuid,
        ]);
    }

    /**
     * @param array{
     *     source_module: string, target_module: string, source_record_id: int,
     *     operation: string, payload: array<string, mixed>, payload_hash: string|null, uuid: string
     * } $itemMeta
     */
    private function dispatchMappedOutboxItem(
        AppTier $sourceTier,
        AppTier $targetTier,
        SyncProfile $profile,
        array $itemMeta,
    ): ?string {
        $sourceModule = $itemMeta['source_module'];
        $targetModule = $itemMeta['target_module'];
        $sourceRecordId = $itemMeta['source_record_id'];
        $operation = $itemMeta['operation'];
        $uuid = $itemMeta['uuid'];

        $transformed = $operation === 'delete'
            ? []
            : $this->transformer->transform(
                $sourceModule,
                $targetModule,
                $sourceTier->value,
                $targetTier->value,
                $itemMeta['payload'],
                $profile
            );
        $existingTargetId = $this->identityMap->resolveTargetId(
            $sourceTier->value,
            $sourceModule,
            $sourceRecordId,
            $targetTier->value,
            $targetModule
        );

        $inboxRes = $this->apiClient->post(
            $targetTier,
            self::ENDPOINT_SYNC_INBOX,
            [
                'event_uuid'          => $uuid,
                'source_tier_id'      => $sourceTier->tierId(),
                'module_name'         => $targetModule,
                'source_record_id'    => $sourceRecordId,
                'target_record_id'    => $existingTargetId,
                'operation'           => $operation,
                'conflict_resolution' => $profile->conflictResolution->value,
                'payload'             => $transformed,
            ],
            ApiPlane::System,
            self::SYNC_KEY_PREFIX . $uuid
        );
        if (!$inboxRes->isSuccessful()) {
            return $inboxRes->error ?? (self::HTTP_ERROR_PREFIX . $inboxRes->statusCode);
        }

        $localId = (int) ($inboxRes->data['local_record_id'] ?? $existingTargetId ?? 0);
        if ($operation !== 'delete' && $localId > 0) {
            $hash = hash('sha256', (string) json_encode($transformed, JSON_UNESCAPED_SLASHES));
            $this->identityMap->recordMapping(new SyncIdentityMapPayloadDto(
                profileId: $profile->id,
                sourceTier: $sourceTier->value,
                sourceModule: $sourceModule,
                sourceRecordId: $sourceRecordId,
                targetTier: $targetTier->value,
                targetModule: $targetModule,
                targetRecordId: $localId,
                sourceVersionHash: $itemMeta['payload_hash'] ?? $hash,
                targetVersionHash: $hash,
            ));
        }

        return null;
    }

    private function resolveProfileForPair(AppTier $sourceTier, AppTier $targetTier, ?int $profileId): ?SyncProfile
    {
        if ($profileId !== null) {
            return $this->profileRepo->findById($profileId);
        }
        foreach ($this->profileRepo->findAllActive() as $candidate) {
            if (!$candidate->isActive) {
                continue;
            }
            $forward = $candidate->sourceTier === $sourceTier->value && $candidate->targetTier === $targetTier->value;
            $reverse = $candidate->sourceTier === $targetTier->value && $candidate->targetTier === $sourceTier->value;
            if ($forward || $reverse) {
                return $candidate;
            }
        }

        return $this->profileRepo->findDefaultProfile();
    }

    private function replicateNewsletterOutboxItem(
        AppTier $sourceTier,
        int $sourceRecordId,
        string $operation,
    ): ?string {
        if ($this->newsletterSync === null) {
            return 'Newsletter sync service unavailable.';
        }
        $err = null;
        if ($sourceTier->isStorefront()) {
            $crmId = $this->newsletterSync->syncShopSubscriptionToCrm($sourceRecordId);
            if ($crmId === null && $operation !== 'delete') {
                $detail = $this->newsletterSync->consumeLastSyncError();
                $err = $detail !== null
                    ? 'Shop -> CRM newsletter sync failed: ' . $detail
                    : 'Shop -> CRM newsletter sync deferred.';
            }
        } elseif ($sourceTier === AppTier::crm()) {
            $synced = $this->newsletterSync->syncCrmRecordToShop($sourceRecordId, $operation);
            if (!$synced && $operation !== 'delete') {
                $detail = $this->newsletterSync->consumeLastSyncError();
                $err = $detail !== null
                    ? 'CRM -> Shop newsletter sync failed: ' . $detail
                    : 'CRM -> Shop newsletter sync deferred.';
            }
        }

        return $err;
    }
}
