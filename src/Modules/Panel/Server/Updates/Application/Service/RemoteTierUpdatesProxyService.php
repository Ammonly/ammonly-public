<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Updates\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\ClusterAwareTierApiClient;
use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Security\Cryptography\TierCryptographicSigner;
use App\Core\Tier\Application\DTO\TierTopologyDto;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Application\Service\TierTopologyService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Domain\Model\SystemPatchRecordDto;
use App\Core\Updater\Domain\Model\SystemVersionRecordDto;
use PDO;

/**
 * Topology-aware collaborator resolving active/paired tier cards and querying remote paired workload nodes
 * over signed System-plane REST API (`/api/v1/{tier}/system/updates*`) without cross-prefix local PDO queries.
 *
 * @package App\Modules\Panel\Server\Updates\Application\Service
 */
final readonly class RemoteTierUpdatesProxyService
{
    private TierTopologyService $topologyService;
    private AppTier $localTier;
    private ?TierApiClientInterface $tierApiClient;

    public function __construct(
        private string $projectRoot,
        ?PDO $pdo = null,
        ?TierTopologyService $topologyService = null,
        ?TierApiClientInterface $tierApiClient = null,
        ?AppTier $localTier = null,
    ) {
        $this->topologyService = $topologyService ?? new TierTopologyService($pdo);
        $this->localTier = $localTier ?? (new TierPrefixResolver(pdo: $pdo))->resolveTier();
        $this->tierApiClient = $tierApiClient ?? ($this->localTier->isControlPlane()
            ? new ClusterAwareTierApiClient(
                $this->localTier,
                null,
                $this->topologyService,
                new ClusterPeerKeyStore($this->projectRoot),
                new TierCryptographicSigner(),
                $this->projectRoot
            )
            : null);
    }

    /**
     * Lists active/paired topology DTOs (`p_core_tiers`, including dynamic `Tier 5..N`, excluding uninstalled tiers).
     *
     * @return list<TierTopologyDto>
     */
    public function listInstalledTierTopologies(): array
    {
        if (!$this->localTier->isControlPlane()) {
            return [TierTopologyDto::fromTier($this->localTier)];
        }

        return $this->topologyService->listTiers();
    }

    public function findTierTopology(AppTier $tier): ?TierTopologyDto
    {
        if (!$this->localTier->isControlPlane()) {
            return $tier === $this->localTier ? TierTopologyDto::fromTier($tier) : null;
        }
        $matches = $this->topologyService->listTiers('all', $tier->value, true);

        return $matches[0] ?? null;
    }

    public function shouldProxyOverClusterApi(AppTier $tier, ?TierTopologyDto $dto): bool
    {
        return $this->localTier->isControlPlane()
            && $tier !== $this->localTier
            && $dto !== null
            && $dto->isActive
            && $dto->topologyMode === 'remote';
    }

    public function isTierUninstalled(AppTier $tier, ?TierTopologyDto $dto): bool
    {
        return $this->localTier->isControlPlane()
            && !$tier->isControlPlane()
            && ($dto === null || !$dto->isActive || $dto->pairingStatus === 'uninstalled');
    }

    /** @return array<string, mixed> */
    public function buildCustomOrRemoteTierCard(TierTopologyDto $dto): array
    {
        $appTier = AppTier::tryFromProfile($dto->code) ?? AppTier::tryFromTierId($dto->tierId);
        if ($appTier === null) {
            return [
                'tier'                  => $dto->code,
                'name'                  => $dto->name,
                'prefix'                => 't' . $dto->tierId . '_',
                'icon'                  => 'bi bi-hdd-network',
                'current_version'       => null,
                'serial_number'         => '',
                'installed_at'          => null,
                'updates_count'         => 0,
                'active_hotfixes_count' => 0,
                'topology_mode'         => $dto->topologyMode,
                'connection_status'     => $dto->topologyMode === 'remote' ? 'remote' : 'online',
            ];
        }
        $overview = $this->fetchRemoteOverview($appTier);
        $history = $this->fetchRemoteHistory($appTier, 1, 1);

        return [
            'tier'                  => $appTier->value,
            'name'                  => $dto->name !== '' ? $dto->name : $appTier->displayName(),
            'prefix'                => $appTier->prefix(),
            'icon'                  => $appTier->iconClass(),
            'current_version'       => $overview['current_version'] ?? null,
            'serial_number'         => (string) ($overview['serial_number'] ?? ''),
            'installed_at'          => $overview['last_installed_at'] ?? null,
            'updates_count'         => (int) ($history['total'] ?? 0),
            'active_hotfixes_count' => (int) ($overview['active_hotfixes_count'] ?? 0),
            'topology_mode'         => 'remote',
            'connection_status'     => (string) ($overview['connection_status'] ?? 'unreachable'),
        ];
    }

    /** @return array<string, mixed> */
    public function fetchRemoteOverview(AppTier $tier): array
    {
        if ($this->tierApiClient === null) {
            return $this->buildOfflineOverview($tier, 'unreachable', 'Cluster API client is not configured.');
        }
        $res = $this->tierApiClient->get($tier, '/system/updates', ['tier' => $tier->value], ApiPlane::System);
        $remoteOv = is_array($res->data['overview'] ?? null) ? $res->data['overview'] : $res->data;
        if (!$res->isSuccessful() || $remoteOv === []) {
            return $this->buildOfflineOverview(
                $tier,
                'unreachable',
                $res->error ?? ('HTTP ' . $res->statusCode)
            );
        }

        $remoteOv['tier'] = $tier->value;
        $remoteOv['tier_id'] = $tier->tierId();
        $remoteOv['tier_name'] = $remoteOv['tier_name'] ?? $tier->displayName();
        $remoteOv['tier_prefix'] = $tier->prefix();
        $remoteOv['tier_icon'] = $tier->iconClass();
        $remoteOv['topology_mode'] = 'remote';
        $remoteOv['connection_status'] = 'online';

        return $remoteOv;
    }

    /** @return array<string, mixed> */
    public function buildOfflineOverview(AppTier $tier, string $status, string $reason): array
    {
        return [
            'tier'                  => $tier->value,
            'tier_id'               => $tier->tierId(),
            'tier_name'             => $tier->displayName(),
            'tier_prefix'           => $tier->prefix(),
            'tier_icon'             => $tier->iconClass(),
            'current_version'       => null,
            'current_epoch'         => 0,
            'active_hotfixes_count' => 0,
            'last_installed_at'     => null,
            'last_applied_by'       => null,
            'serial_number'         => '',
            'serial_valid'          => false,
            'topology_mode'         => 'remote',
            'connection_status'     => $status,
            'connection_error'      => $reason,
            'environment_report'    => ['passed' => false, 'checks' => []],
            'diagnostics'           => ['passed' => false, 'checks' => [], 'error' => $reason],
            'signing_keys'          => [],
            'upload_limits'         => ['upload_max_filesize' => '', 'post_max_size' => ''],
        ];
    }

    /** @return array{items: list<SystemVersionRecordDto>, total: int, page: int, per_page: int} */
    public function fetchRemoteHistory(AppTier $tier, int $page, int $perPage): array
    {
        $safePage = max(1, $page);
        $safePerPage = min(100, max(1, $perPage));
        if ($this->tierApiClient === null) {
            return ['items' => [], 'total' => 0, 'page' => $safePage, 'per_page' => $safePerPage];
        }
        $res = $this->tierApiClient->get(
            $tier,
            '/system/updates/history',
            ['tier' => $tier->value, 'page' => $safePage, 'per_page' => $safePerPage],
            ApiPlane::System
        );
        if (!$res->isSuccessful()) {
            return ['items' => [], 'total' => 0, 'page' => $safePage, 'per_page' => $safePerPage];
        }
        $items = [];
        foreach ($res->data as $row) {
            if (is_array($row)) {
                $items[] = $this->hydrateVersionDto($row);
            }
        }
        $total = isset($res->meta['total_count']) ? (int) $res->meta['total_count'] : count($items);

        return ['items' => $items, 'total' => max(0, $total), 'page' => $safePage, 'per_page' => $safePerPage];
    }

    public function fetchRemoteHistoryDetail(AppTier $tier, int $id): ?SystemVersionRecordDto
    {
        if ($this->tierApiClient === null || $id <= 0) {
            return null;
        }
        $res = $this->tierApiClient->get(
            $tier,
            '/system/updates/history/' . $id,
            ['tier' => $tier->value],
            ApiPlane::System
        );

        return ($res->isSuccessful() && $res->data !== []) ? $this->hydrateVersionDto($res->data) : null;
    }

    /** @return array{items: list<SystemPatchRecordDto>, total: int, page: int, per_page: int} */
    public function fetchRemoteHotfixes(AppTier $tier, int $page, int $perPage): array
    {
        $safePage = max(1, $page);
        $safePerPage = min(100, max(1, $perPage));
        if ($this->tierApiClient === null) {
            return ['items' => [], 'total' => 0, 'page' => $safePage, 'per_page' => $safePerPage];
        }
        $res = $this->tierApiClient->get(
            $tier,
            '/system/updates/hotfixes',
            ['tier' => $tier->value, 'page' => $safePage, 'per_page' => $safePerPage],
            ApiPlane::System
        );
        if (!$res->isSuccessful()) {
            return ['items' => [], 'total' => 0, 'page' => $safePage, 'per_page' => $safePerPage];
        }
        $items = [];
        foreach ($res->data as $row) {
            if (is_array($row)) {
                $items[] = $this->hydratePatchDto($row);
            }
        }
        $total = isset($res->meta['total_count']) ? (int) $res->meta['total_count'] : count($items);

        return ['items' => $items, 'total' => max(0, $total), 'page' => $safePage, 'per_page' => $safePerPage];
    }

    public function fetchRemoteHotfixDetail(AppTier $tier, int $id): ?SystemPatchRecordDto
    {
        if ($this->tierApiClient === null || $id <= 0) {
            return null;
        }
        $res = $this->tierApiClient->get(
            $tier,
            '/system/updates/hotfixes/' . $id,
            ['tier' => $tier->value],
            ApiPlane::System
        );

        return ($res->isSuccessful() && $res->data !== []) ? $this->hydratePatchDto($res->data) : null;
    }

    /** @return array<string, mixed> */
    public function verifyRemoteIntegrity(AppTier $tier): array
    {
        if ($this->tierApiClient === null) {
            return ['passed' => false, 'tier' => $tier->value, 'error' => 'Cluster API client is not configured.'];
        }
        $res = $this->tierApiClient->post(
            $tier,
            '/system/updates/verify-integrity',
            ['targetTier' => $tier->value],
            ApiPlane::System
        );

        return $res->isSuccessful() && $res->data !== []
            ? $res->data
            : ['passed' => false, 'tier' => $tier->value, 'error' => $res->error ?? ('HTTP ' . $res->statusCode)];
    }

    /** @param array<string, mixed> $row */
    private function hydrateVersionDto(array $row): SystemVersionRecordDto
    {
        if (!isset($row['execution_log_json']) && is_array($row['execution_log'] ?? null)) {
            $row['execution_log_json'] = (string) json_encode($row['execution_log'], JSON_UNESCAPED_SLASHES);
        }

        return SystemVersionRecordDto::fromRow($row);
    }

    /** @param array<string, mixed> $row */
    private function hydratePatchDto(array $row): SystemPatchRecordDto
    {
        if (!isset($row['touched_files_json']) && is_array($row['touched_files'] ?? null)) {
            $row['touched_files_json'] = (string) json_encode($row['touched_files'], JSON_UNESCAPED_SLASHES);
        }
        if (!isset($row['execution_log_json']) && is_array($row['execution_log'] ?? null)) {
            $row['execution_log_json'] = (string) json_encode($row['execution_log'], JSON_UNESCAPED_SLASHES);
        }

        return SystemPatchRecordDto::fromRow($row);
    }
}
