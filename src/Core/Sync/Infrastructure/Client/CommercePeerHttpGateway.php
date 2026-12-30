<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\ClusterAwareTierApiClient;
use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Cryptography\ActorTokenRuntimeFactory;
use App\Core\Security\Cryptography\TierCryptographicSigner;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Application\Service\TierTopologyService;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Remote System-Plane HTTP gateway for cross-tier Commerce synchronization (`/api/v1/system/sync/commerce`)
 * over signed Panel S2S transport (`TierApiClientInterface`, `ApiPlane::System`).
 */
final class CommercePeerHttpGateway
{
    public const string CANONICAL_SYNC_ENDPOINT = '/api/v1/system/sync/commerce';
    public const string SYSTEM_PLANE_SYNC_PATH = '/sync/commerce';

    private ?string $lastError = null;

    public function __construct(
        private readonly TierApiClientInterface $client,
        private readonly AppTier $targetTier,
    ) {
    }

    /**
     * Resolves a Panel S2S `TierApiClientInterface` (with `ActorTokenSigner`) and flags whether
     * `workspace` and `cms` peers are configured for remote System-Plane communication.
     *
     * @return array{0: TierApiClientInterface, 1: ?TierApiClientInterface, 2: ?TierApiClientInterface}
     */
    public static function resolvePanelClients(
        PDO $panelPdo,
        ?TierApiClientInterface $injectedClient = null,
        ?string $basePath = null,
    ): array {
        $root = $basePath ?? dirname(__DIR__, 5);
        $panel = AppTier::panel();
        $peerStore = new ClusterPeerKeyStore($root);
        $topology = new TierTopologyService($panelPdo);
        $signedClient = $injectedClient ?? new ClusterAwareTierApiClient(
            $panel,
            null,
            $topology,
            $peerStore,
            new TierCryptographicSigner(),
            $root,
            actorSigner: ActorTokenRuntimeFactory::createForTier($panel, $root)
        );

        if ($injectedClient !== null) {
            return [$signedClient, $signedClient, $signedClient];
        }

        $peerFactory = new ClusterSyncPeerClientFactory($peerStore);
        [$wsUrl] = $peerFactory->resolveEndpointAndToken(AppTier::workspace());
        [$cmsUrl] = $peerFactory->resolveEndpointAndToken(AppTier::cms());
        $wsRemote = $wsUrl !== '' || self::isRemoteTopologyActive($panelPdo, $topology, AppTier::workspace());
        $cmsRemote = $cmsUrl !== '' || self::isRemoteTopologyActive($panelPdo, $topology, AppTier::cms());

        return [
            $signedClient,
            $wsRemote ? $signedClient : null,
            $cmsRemote ? $signedClient : null,
        ];
    }

    public function consumeLastError(): ?string
    {
        $err = $this->lastError;
        $this->lastError = null;

        return $err;
    }

    /**
     * @param array<string, mixed> $query
     * @return array{ok: bool, status: int, data: array<string, mixed>}
     */
    public function pull(string $entity, array $query = []): array
    {
        $res = $this->client->get(
            $this->targetTier,
            self::SYSTEM_PLANE_SYNC_PATH,
            ['entity' => $entity] + $query,
            ApiPlane::System
        );
        if (!$res->isSuccessful()) {
            $detail = trim((string) ($res->error ?? ''));
            $this->lastError = sprintf('HTTP %d%s', $res->statusCode, $detail !== '' ? ': ' . $detail : '');
        }
        $data = is_array($res->data['data'] ?? null) ? $res->data['data'] : $res->data;

        return ['ok' => $res->isSuccessful(), 'status' => $res->statusCode, 'data' => $data];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok: bool, status: int, data: array<string, mixed>}
     */
    public function push(string $entity, string $operation, array $payload = []): array
    {
        $res = $this->client->put(
            $this->targetTier,
            self::SYSTEM_PLANE_SYNC_PATH,
            ['entity' => $entity, 'operation' => $operation] + $payload,
            ApiPlane::System
        );
        if (!$res->isSuccessful()) {
            $detail = trim((string) ($res->error ?? ''));
            $this->lastError = sprintf('HTTP %d%s', $res->statusCode, $detail !== '' ? ': ' . $detail : '');
        }
        $data = is_array($res->data['data'] ?? null) ? $res->data['data'] : $res->data;

        return ['ok' => $res->isSuccessful(), 'status' => $res->statusCode, 'data' => $data];
    }

    /**
     * @param array<string, mixed> $party
     * @return array{workspace_company_id: ?int, workspace_contact_id: ?int}
     */
    public function resolveWorkspaceParty(array $party): array
    {
        $res = $this->push('catalog', 'resolve_party', ['record' => $party]);
        $match = $res['ok'] && is_array($res['data']['party'] ?? null) ? $res['data']['party'] : [];

        return [
            'workspace_company_id' => !empty($match['workspace_company_id'])
                ? (int) $match['workspace_company_id']
                : null,
            'workspace_contact_id' => !empty($match['workspace_contact_id'])
                ? (int) $match['workspace_contact_id']
                : null,
        ];
    }

    /**
     * @param list<array{item_type: string, sku: string}> $specs
     * @return array<string, ?int>
     */
    public function resolveWorkspaceSkus(array $specs): array
    {
        if ($specs === []) {
            return [];
        }
        $res = $this->push('catalog', 'resolve_skus', ['items' => $specs]);
        $rawMap = $res['ok'] && is_array($res['data']['sku_map'] ?? null) ? $res['data']['sku_map'] : [];
        $clean = [];
        foreach ($rawMap as $key => $val) {
            $clean[(string) $key] = $val !== null && (int) $val > 0 ? (int) $val : null;
        }

        return $clean;
    }

    private static function isRemoteTopologyActive(PDO $pdo, TierTopologyService $topology, AppTier $tier): bool
    {
        if (!SqlTableSchemaHelper::tableExists($pdo, AppTier::panel()->coreTable('tiers'))) {
            return false;
        }
        $rows = $topology->listTiers('all', $tier->value, true);
        $dto = $rows[0] ?? null;

        return $dto !== null
            && $dto->isActive
            && $dto->topologyMode === 'remote'
            && $dto->pairingStatus !== 'uninstalled';
    }
}
