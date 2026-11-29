<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Infrastructure\Client\ClusterSyncPeerClientFactory;
use App\Core\Sync\Infrastructure\Client\TierRestApiClientInterface;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Unified Control-Plane Relay for Shop <-> CRM synchronization events.
 *
 * Forwards record mutation signals to Panel `/api/v1/sync/record` using paired
 * `ClusterSyncPeerClientFactory` credentials (with HMAC signing when configured)
 * without opening any direct Shop <-> CRM database or HTTP trust channel.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class StorefrontControlPlaneRelay
{
    private const string SYNC_ENDPOINT = '/api/v1/sync/record';

    public function __construct(
        private ?TierRestApiClientInterface $panelClient = null
    ) {
    }

    public static function fromEnvironment(
        ?AppTier $activeTier = null,
        ?ClusterPeerKeyStore $peerKeyStore = null,
    ): self {
        $resolvedTier = $activeTier ?? (new \App\Core\Tier\Application\Service\TierPrefixResolver())->resolveTier();
        if (!$resolvedTier->isPanel()) {
            return new self(null);
        }

        $factory = new ClusterSyncPeerClientFactory($peerKeyStore);

        return new self($factory->createOptionalForTier(AppTier::from('panel')));
    }

    public function isConfigured(): bool
    {
        return $this->panelClient !== null;
    }

    /**
     * Relays a sync command to Panel Control Plane and returns normalized response payload or null on failure.
     *
     * @return array<string, mixed>|null
     */
    public function relayRecordSync(
        string $sourceTier,
        string $module,
        int $recordId,
        string $operation = 'update',
        int $profileId = 2
    ): ?array {
        if ($this->panelClient === null || $recordId <= 0 || trim($sourceTier) === '' || trim($module) === '') {
            return null;
        }

        $res = $this->panelClient->post(self::SYNC_ENDPOINT, [
            'source_tier' => $sourceTier,
            'module'      => $module,
            'record_id'   => $recordId,
            'profile_id'  => $profileId,
            'operation'   => $operation,
        ]);

        if (!$res->isSuccess()) {
            return null;
        }

        return isset($res->data['data']) && is_array($res->data['data'])
            ? $res->data['data']
            : $res->data;
    }

    public function relayForTargetId(
        string $sourceTier,
        string $module,
        int $recordId,
        string $operation = 'update',
        int $profileId = 2
    ): ?int {
        $payload = $this->relayRecordSync($sourceTier, $module, $recordId, $operation, $profileId);
        $targetId = is_array($payload) && isset($payload['target_record_id'])
            ? (int) $payload['target_record_id']
            : 0;

        return $targetId > 0 ? $targetId : null;
    }

    public function relayForUpdate(
        string $sourceTier,
        string $module,
        int $recordId,
        string $operation = 'update',
        int $profileId = 2
    ): bool {
        $payload = $this->relayRecordSync($sourceTier, $module, $recordId, $operation, $profileId);
        if (!is_array($payload)) {
            return false;
        }

        return !empty($payload['updated']) || ($payload['status'] ?? '') === 'success';
    }
}
