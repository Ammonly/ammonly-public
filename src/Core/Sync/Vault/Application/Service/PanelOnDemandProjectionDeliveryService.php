<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Sync\Application\DTO\SyncHubBatchPayloadDto;
use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Model\SyncProfile;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Infrastructure\Repository\SqlControlPlaneActiveLeaseRegistry;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Delivers batched On-Demand session hydration projections (`POST /sync/inbox` batch)
 * and live `Active-Lease-Targeted Push` events from `Persistent` tiers to online customer leases.
 */
final readonly class PanelOnDemandProjectionDeliveryService
{
    private const string ENDPOINT_INBOX = '/sync/inbox';
    private const string SYNC_PREFIX = 'sync-';
    private const string HTTP_ERR_PREFIX = 'HTTP ';
    private const string MOD_HYDRATION_PROJECTION = 'ephemeral_hydration_projection';

    public function __construct(
        private TierApiClientInterface $apiClient,
        private SyncIdentityMapRepositoryInterface $identityMap,
        private SqlControlPlaneActiveLeaseRegistry $activeLeaseRegistry,
    ) {
    }

    /**
     * Packs all projected items + trailing `ephemeral_lease_status = 'ready'` into chunked
     * `POST /sync/inbox` batches (`<= 100` events/batch) and records identity mappings.
     *
     * @param list<mixed> $items
     */
    public function deliverBatchedSessionHydration(
        AppTier $onDemandTier,
        AppTier $persistentTier,
        SyncProfile $profile,
        string $leaseUuid,
        string $expiresAt,
        array $items,
    ): ?string {
        $chunks = $items !== [] ? array_chunk($items, SyncHubBatchPayloadDto::MAX_BATCH_EVENTS - 1, true) : [[]];
        $lastChunkKey = array_key_last($chunks);

        foreach ($chunks as $chunkKey => $chunk) {
            [$events, $uuids, $metaByUuid] = $this->buildChunkBatchEvents(
                $persistentTier,
                $leaseUuid,
                $expiresAt,
                $chunk,
                $chunkKey === $lastChunkKey
            );
            $batchKey = SyncHubBatchPayloadDto::computeBatchIdempotencyKey($uuids);
            $res = $this->apiClient->post(
                $onDemandTier,
                self::ENDPOINT_INBOX,
                ['events' => $events],
                ApiPlane::System,
                $batchKey
            );
            if (!$res->isSuccessful()) {
                return $res->error ?? (self::HTTP_ERR_PREFIX . $res->statusCode);
            }
            $this->recordBatchProjectionMappings($onDemandTier, $persistentTier, $profile, $metaByUuid, $res->data);
        }

        return null;
    }

    /**
     * Pushes live `Persistent -> On-Demand` updates strictly to currently active hydrated customer leases;
     * drops/acknowledges events immediately (`0` resting PII) when the customer has no active session.
     *
     * @param array<string, mixed> $rawPayload
     */
    public function pushToActiveLeasesIfOnline(
        AppTier $persistentTier,
        AppTier $onDemandTier,
        string $sourceModule,
        int $sourceRecordId,
        array $rawPayload,
        string $eventUuid,
    ): ?string {
        $emails = SqlControlPlaneActiveLeaseRegistry::extractCandidateRecipientEmails($rawPayload);
        $activeLeases = $emails !== []
            ? $this->activeLeaseRegistry->findActiveLeasesForEmails($onDemandTier, $emails)
            : [];
        if ($activeLeases === []) {
            return null;
        }

        $targetModule = TierResidencyPolicy::normalizeModuleSlug($sourceModule);
        foreach ($activeLeases as $lease) {
            $actorId = $lease['actor_id'];
            $record = $rawPayload;
            $record['user_id'] ??= $actorId;
            $record['customer_user_id'] ??= $actorId;
            $record['customer_id'] ??= $actorId;
            $pushUuid = self::deterministicUuid($eventUuid . ':active-lease:' . $lease['lease_uuid']);
            $res = $this->apiClient->post($onDemandTier, self::ENDPOINT_INBOX, [
                'event_uuid'       => $pushUuid,
                'source_tier_id'   => $persistentTier->tierId(),
                'module_name'      => self::MOD_HYDRATION_PROJECTION,
                'source_record_id' => max(0, $sourceRecordId),
                'operation'        => 'upsert',
                'payload'          => [
                    'target_module'         => $targetModule,
                    'record'                => $record,
                    '_hydration_lease_uuid' => $lease['lease_uuid'],
                    '_ephemeral_expires_at' => $lease['expires_at'],
                ],
            ], ApiPlane::System, self::SYNC_PREFIX . $pushUuid);
            if (!$res->isSuccessful()) {
                return $res->error ?? (self::HTTP_ERR_PREFIX . $res->statusCode);
            }
        }

        return null;
    }

    public static function deterministicUuid(string $seed): string
    {
        $hex = substr(hash('sha256', $seed), 0, 32);
        $hex[12] = '4';
        $hex[16] = dechex((hexdec($hex[16]) & 0x3) | 0x8);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }

    /**
     * @param array<int|string, mixed> $chunk
     * @return array{0: list<array<string, mixed>>, 1: list<string>, 2: array<string, array<string, mixed>>}
     */
    private function buildChunkBatchEvents(
        AppTier $persistentTier,
        string $leaseUuid,
        string $expiresAt,
        array $chunk,
        bool $appendReadyStatus,
    ): array {
        [$events, $uuids, $metaByUuid] = [[], [], []];
        foreach ($chunk as $idx => $proj) {
            if (!is_array($proj)) {
                continue;
            }
            $srcId = max(0, (int) ($proj['source_record_id'] ?? 0));
            $targetMod = (string) ($proj['target_module'] ?? '');
            $projUuid = self::deterministicUuid($leaseUuid . ':proj:' . $targetMod . ':' . $srcId . ':' . $idx);
            $uuids[] = $projUuid;
            $metaByUuid[$projUuid] = $proj;
            $events[] = [
                'event_uuid'       => $projUuid,
                'source_tier_id'   => $persistentTier->tierId(),
                'module_name'      => self::MOD_HYDRATION_PROJECTION,
                'source_record_id' => $srcId,
                'operation'        => 'upsert',
                'payload'          => [
                    'target_module'         => $targetMod,
                    'record'                => is_array($proj['record'] ?? null) ? $proj['record'] : [],
                    '_hydration_lease_uuid' => $leaseUuid,
                    '_ephemeral_expires_at' => $expiresAt,
                ],
            ];
        }
        if ($appendReadyStatus) {
            $statusUuid = self::deterministicUuid($leaseUuid . ':status:ready:ok');
            $uuids[] = $statusUuid;
            $events[] = [
                'event_uuid'       => $statusUuid,
                'source_tier_id'   => AppTier::controlPlane()->tierId(),
                'module_name'      => 'ephemeral_lease_status',
                'source_record_id' => 0,
                'operation'        => 'upsert',
                'payload'          => [
                    'lease_uuid'    => $leaseUuid,
                    'status'        => 'ready',
                    'denial_reason' => null,
                    'expires_at'    => $expiresAt,
                ],
            ];
        }

        return [$events, $uuids, $metaByUuid];
    }

    /**
     * @param array<string, array<string, mixed>> $metaByUuid
     * @param array<string, mixed>                $responseData
     */
    private function recordBatchProjectionMappings(
        AppTier $onDemandTier,
        AppTier $persistentTier,
        SyncProfile $profile,
        array $metaByUuid,
        array $responseData,
    ): void {
        if ($metaByUuid === []) {
            return;
        }
        $localIdByUuid = [];
        foreach (is_array($responseData['results'] ?? null) ? $responseData['results'] : [] as $entry) {
            if (is_array($entry) && isset($entry['event_uuid'])) {
                $localIdByUuid[(string) $entry['event_uuid']] = (int) ($entry['local_record_id'] ?? 0);
            }
        }
        $fallbackSingleId = ($localIdByUuid === [] && count($metaByUuid) === 1)
            ? (int) ($responseData['local_record_id'] ?? 0)
            : 0;

        foreach ($metaByUuid as $uuid => $proj) {
            $srcId = max(0, (int) ($proj['source_record_id'] ?? 0));
            $srcMod = (string) ($proj['source_module'] ?? '');
            $targetMod = (string) ($proj['target_module'] ?? '');
            $localId = $localIdByUuid[$uuid] ?? $fallbackSingleId;
            if ($srcId > 0 && $localId > 0 && $srcMod !== '' && $targetMod !== '') {
                $hash = hash('sha256', (string) json_encode($proj['record'] ?? []));
                $this->identityMap->recordMapping(new SyncIdentityMapPayloadDto(
                    $profile->id,
                    $persistentTier->value,
                    $srcMod,
                    $srcId,
                    $onDemandTier->value,
                    $targetMod,
                    $localId,
                    $hash,
                    $hash
                ));
            }
        }
    }
}
