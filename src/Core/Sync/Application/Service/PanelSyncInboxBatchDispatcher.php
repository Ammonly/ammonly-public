<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Sync\Application\DTO\SyncHubBatchPayloadDto;
use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Model\SyncProfile;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Transforms and dispatches profile-mapped outbox events to `{target}/system/sync/inbox`
 * using batched HTTP requests and records resulting cross-tier surrogate ID mappings.
 */
final readonly class PanelSyncInboxBatchDispatcher
{
    private const string ENDPOINT_SYNC_INBOX = '/sync/inbox';
    private const string HTTP_ERROR_PREFIX = 'HTTP ';
    private const string SYNC_KEY_PREFIX = 'sync-';

    public function __construct(
        private TierApiClientInterface $apiClient,
        private SyncIdentityMapRepositoryInterface $identityMap,
        private SyncPayloadTransformer $transformer,
    ) {}

    /**
     * @param array<string, mixed> $item
     * @return array{
     *     uuid: string, source_module: string, target_module: string, source_record_id: int,
     *     existing_target_id: ?int, operation: string, payload_hash: ?string,
     *     transformed: array<string, mixed>, wire: array<string, mixed>
     * }|null
     */
    public function prepareMappedItem(
        AppTier $sourceTier,
        AppTier $targetTier,
        SyncProfile $profile,
        array $item,
        string $uuid,
    ): ?array {
        $sourceModule = (string) ($item['module_name'] ?? '');
        $targetModule = $profile->resolveTargetModule($sourceModule);
        if ($targetModule === null) {
            return null;
        }
        $sourceRecordId = (int) ($item['record_id'] ?? 0);
        $operation = (string) ($item['operation'] ?? 'upsert');
        $rawPayload = is_array($item['payload'] ?? null) ? $item['payload'] : [];
        $payloadHash = isset($item['payload_hash']) && is_string($item['payload_hash']) && $item['payload_hash'] !== ''
            ? $item['payload_hash']
            : null;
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
        $wire = [
            'event_uuid'          => $uuid,
            'source_tier_id'      => $sourceTier->tierId(),
            'module_name'         => $targetModule,
            'source_record_id'    => $sourceRecordId,
            'operation'           => $operation,
            'conflict_resolution' => $profile->conflictResolution->value,
            'payload'             => $transformed,
        ];
        if ($existingTargetId !== null) {
            $wire['target_record_id'] = $existingTargetId;
        }

        return [
            'uuid'               => $uuid,
            'source_module'      => $sourceModule,
            'target_module'      => $targetModule,
            'source_record_id'   => $sourceRecordId,
            'existing_target_id' => $existingTargetId,
            'operation'          => $operation,
            'payload_hash'       => $payloadHash,
            'transformed'        => $transformed,
            'wire'               => $wire,
        ];
    }

    /**
     * @param list<array<string, mixed>> $mappedBatch
     * @param list<string>               $ackedUuids
     * @param array<string, string>      $failedMap
     */
    public function dispatchBatch(
        AppTier $sourceTier,
        AppTier $targetTier,
        SyncProfile $profile,
        array $mappedBatch,
        array &$ackedUuids,
        array &$failedMap,
    ): void {
        if ($mappedBatch === []) {
            return;
        }
        if (count($mappedBatch) === 1) {
            $this->dispatchSingleItem($sourceTier, $targetTier, $profile, $mappedBatch[0], $ackedUuids, $failedMap);

            return;
        }

        $uuids = array_map(static fn(array $m): string => (string) $m['uuid'], $mappedBatch);
        $wires = array_map(static fn(array $m): array => $m['wire'], $mappedBatch);
        $batchKey = SyncHubBatchPayloadDto::computeBatchIdempotencyKey($uuids);
        $batchRes = $this->apiClient->post(
            $targetTier,
            self::ENDPOINT_SYNC_INBOX,
            ['events' => $wires],
            ApiPlane::System,
            $batchKey
        );
        if (!$batchRes->isSuccessful()) {
            $err = $batchRes->error ?? (self::HTTP_ERROR_PREFIX . $batchRes->statusCode);
            foreach ($uuids as $u) {
                $failedMap[$u] = $err;
            }

            return;
        }
        $this->consumeBatchResults(
            $sourceTier,
            $targetTier,
            $profile,
            $mappedBatch,
            $batchRes->data,
            $ackedUuids,
            $failedMap
        );
    }

    /**
     * @param array<string, mixed>  $single
     * @param list<string>          $ackedUuids
     * @param array<string, string> $failedMap
     */
    private function dispatchSingleItem(
        AppTier $sourceTier,
        AppTier $targetTier,
        SyncProfile $profile,
        array $single,
        array &$ackedUuids,
        array &$failedMap,
    ): void {
        $uuid = (string) $single['uuid'];
        $res = $this->apiClient->post(
            $targetTier,
            self::ENDPOINT_SYNC_INBOX,
            $single['wire'],
            ApiPlane::System,
            self::SYNC_KEY_PREFIX . $uuid
        );
        if (!$res->isSuccessful()) {
            $failedMap[$uuid] = $res->error ?? (self::HTTP_ERROR_PREFIX . $res->statusCode);

            return;
        }
        $this->recordAppliedMapping($sourceTier, $targetTier, $profile, $single, $res->data);
        $ackedUuids[] = $uuid;
    }

    /**
     * @param list<array<string, mixed>> $mappedBatch
     * @param array<string, mixed>       $responseData
     * @param list<string>               $ackedUuids
     * @param array<string, string>      $failedMap
     */
    private function consumeBatchResults(
        AppTier $sourceTier,
        AppTier $targetTier,
        SyncProfile $profile,
        array $mappedBatch,
        array $responseData,
        array &$ackedUuids,
        array &$failedMap,
    ): void {
        $byUuid = [];
        foreach (is_array($responseData['results'] ?? null) ? $responseData['results'] : [] as $entry) {
            if (is_array($entry) && isset($entry['event_uuid'])) {
                $byUuid[(string) $entry['event_uuid']] = $entry;
            }
        }
        foreach ($mappedBatch as $meta) {
            $u = (string) $meta['uuid'];
            $itemRes = $byUuid[$u] ?? null;
            if ($itemRes === null || ($itemRes['status'] ?? '') === 'failed') {
                $failedMap[$u] = (string) ($itemRes['error'] ?? 'Batch inbox item missing or failed.');
                continue;
            }
            $this->recordAppliedMapping($sourceTier, $targetTier, $profile, $meta, $itemRes);
            $ackedUuids[] = $u;
        }
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $resultData
     */
    private function recordAppliedMapping(
        AppTier $sourceTier,
        AppTier $targetTier,
        SyncProfile $profile,
        array $meta,
        array $resultData,
    ): void {
        $localId = (int) ($resultData['local_record_id'] ?? $meta['existing_target_id'] ?? 0);
        if ($meta['operation'] === 'delete' || $localId <= 0) {
            return;
        }
        $hash = hash('sha256', (string) json_encode($meta['transformed'], JSON_UNESCAPED_SLASHES));
        $this->identityMap->recordMapping(new SyncIdentityMapPayloadDto(
            profileId: $profile->id,
            sourceTier: $sourceTier->value,
            sourceModule: (string) $meta['source_module'],
            sourceRecordId: (int) $meta['source_record_id'],
            targetTier: $targetTier->value,
            targetModule: (string) $meta['target_module'],
            targetRecordId: $localId,
            sourceVersionHash: is_string($meta['payload_hash']) ? $meta['payload_hash'] : $hash,
            targetVersionHash: $hash,
        ));
    }
}
