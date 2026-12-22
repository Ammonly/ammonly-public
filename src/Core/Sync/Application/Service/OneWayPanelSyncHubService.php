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
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Domain\Repository\SyncProfileRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use DomainException;

/**
 * Strictly One-Way Panel Sync & Control-Plane Hub (`Always Panel -> Tier System API`).
 *
 * Orchestrates cross-tier data synchronization (`Shop <-> CRM`, `CRM <-> Helpdesk`) exclusively
 * from `Panel` by pulling `{source}/system/sync/outbox`, mapping surrogate IDs & payloads,
 * pushing to `{target}/system/sync/inbox` with `Idempotency-Key`, and acknowledging `{source}/system/sync/ack`.
 * Also routes `Panel -> Panel` self-management strictly through `/api/v1/panel/system/*`.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class OneWayPanelSyncHubService
{
    private AppTier $executingTier;

    public function __construct(
        private TierApiClientInterface $apiClient,
        private SyncProfileRepositoryInterface $profileRepo,
        private SyncIdentityMapRepositoryInterface $identityMap,
        private SyncPayloadTransformer $transformer,
        ?AppTier $executingTier = null,
        private ?WorkflowNewsletterSyncService $newsletterSync = null,
    ) {
        $this->executingTier = $executingTier ?? AppTier::from('panel');
        if (!$this->executingTier->isControlPlane()) {
            throw new DomainException('OneWayPanelSyncHubService may execute exclusively on the Panel tier.');
        }
    }

    public static function fromPanelPdo(\PDO $panelPdo, ?string $basePath = null): self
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
            WorkflowNewsletterSyncService::createFromPdo($panelPdo, $client, $root)
        );
    }

    /**
     * Executes a `Panel -> Panel` (or `Panel -> Tier`) System-plane command strictly through `TierApiClientInterface`.
     *
     * @param array<string, mixed> $payloadOrQuery
     */
    public function callSystemPlane(
        AppTier $targetTier,
        string $method,
        string $systemEndpoint,
        array $payloadOrQuery = [],
        ?string $idempotencyKey = null,
    ): TierApiResponse {
        return match (strtoupper($method)) {
            'GET'    => $this->apiClient->get($targetTier, $systemEndpoint, $payloadOrQuery, ApiPlane::System),
            'POST'   => $this->apiClient->post(
                $targetTier,
                $systemEndpoint,
                $payloadOrQuery,
                ApiPlane::System,
                $idempotencyKey
            ),
            'PUT'    => $this->apiClient->put(
                $targetTier,
                $systemEndpoint,
                $payloadOrQuery,
                ApiPlane::System,
                $idempotencyKey
            ),
            'DELETE' => $this->apiClient->delete($targetTier, $systemEndpoint, ApiPlane::System, $idempotencyKey),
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

        $ackedUuids = [];
        $failedMap = [];
        foreach ($rawItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $uuid = trim((string) ($item['event_uuid'] ?? ''));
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
        if ($sourceModule === 'logs_ksef') {
            $logPayload = is_array($item['payload'] ?? null) ? $item['payload'] : [];
            $logRes = $this->apiClient->post(
                AppTier::panel(),
                '/sync/inbox',
                [
                    'event_uuid' => $uuid,
                    'source_tier_id' => $sourceTier->tierId(),
                    'module_name' => 'logs_ksef',
                    'source_record_id' => $sourceRecordId,
                    'operation' => $operation,
                    'payload' => $logPayload,
                ],
                ApiPlane::System,
                'sync-' . $uuid
            );

            return $logRes->isSuccessful() ? null : ($logRes->error ?? ('HTTP ' . $logRes->statusCode));
        }
        if (
            $this->newsletterSync !== null
            && $sourceRecordId > 0
            && in_array($sourceModule, ['shop_newsletter', 'newsletter'], true)
        ) {
            return $this->replicateNewsletterOutboxItem($sourceTier, $sourceRecordId, $operation);
        }

        $rawPayload = is_array($item['payload'] ?? null) ? $item['payload'] : [];
        $payloadHash = isset($item['payload_hash']) && is_string($item['payload_hash']) && $item['payload_hash'] !== ''
            ? $item['payload_hash']
            : null;
        $targetModule = $profile->resolveTargetModule($sourceModule);

        return $targetModule !== null
            ? $this->dispatchMappedOutboxItem($sourceTier, $targetTier, $profile, [
                'source_module'    => $sourceModule,
                'target_module'    => $targetModule,
                'source_record_id' => $sourceRecordId,
                'operation'        => $operation,
                'payload'          => $rawPayload,
                'payload_hash'     => $payloadHash,
                'uuid'             => $uuid,
            ])
            : null;
    }

    /**
     * @param array{
     *     source_module: string,
     *     target_module: string,
     *     source_record_id: int,
     *     operation: string,
     *     payload: array<string, mixed>,
     *     payload_hash: string|null,
     *     uuid: string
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
        $rawPayload = $itemMeta['payload'];
        $uuid = $itemMeta['uuid'];

        $transformed = $operation === 'delete'
            ? []
            : $this->transformer->transform(
                $sourceModule,
                $targetModule,
                $sourceTier->value,
                $targetTier->value,
                $rawPayload,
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
            '/sync/inbox',
            [
                'event_uuid'       => $uuid,
                'source_tier_id'   => $sourceTier->tierId(),
                'module_name'      => $targetModule,
                'source_record_id' => $sourceRecordId,
                'target_record_id' => $existingTargetId,
                'operation'        => $operation,
                'payload'          => $transformed,
            ],
            ApiPlane::System,
            'sync-' . $uuid
        );
        if (!$inboxRes->isSuccessful()) {
            return $inboxRes->error ?? ('HTTP ' . $inboxRes->statusCode);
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

    private function resolveProfileForPair(
        AppTier $sourceTier,
        AppTier $targetTier,
        ?int $profileId,
    ): ?SyncProfile {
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
