<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\DTO\TierTopologyDto;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Repository\ClusterTierRegistryRepositoryInterface;
use App\Core\Tier\Infrastructure\Repository\SqlClusterTierRegistryRepository;
use PDO;

/**
 * Service providing architectural tier topology and paired cluster instances list.
 *
 * @package App\Core\Tier\Application\Service
 */
final readonly class TierTopologyService
{
    private ClusterTierRegistryRepositoryInterface $repository;

    public function __construct(
        PDO|ClusterTierRegistryRepositoryInterface|null $pdo = null,
        ?ClusterTierRegistryRepositoryInterface $repository = null,
        private ?ClusterPairingService $pairingService = null,
    ) {
        if ($repository !== null) {
            $this->repository = $repository;
        } elseif ($pdo instanceof ClusterTierRegistryRepositoryInterface) {
            $this->repository = $pdo;
        } else {
            $this->repository = new SqlClusterTierRegistryRepository($pdo);
        }
    }

    /**
     * Resolves configured tiers as topology DTOs.
     *
     * By default (`$includeUninstalled = false`), returns only active/installed/paired tiers
     * unless `$statusFilter` explicitly asks for `'inactive'` or `'uninstalled'`.
     *
     * @param string|null $statusFilter       Optional status filter ('active', 'inactive', 'all').
     * @param string|null $tierFilter         Optional tier profile filter ('panel', 'helpdesk', 'crm', 'shop').
     * @param bool        $includeUninstalled Whether to include uninstalled/unpaired tier slots.
     * @return list<TierTopologyDto>
     */
    public function listTiers(
        ?string $statusFilter = null,
        ?string $tierFilter = null,
        bool $includeUninstalled = false,
    ): array {
        $resolvedTier = $tierFilter !== null && trim($tierFilter) !== ''
            ? AppTier::tryFromProfile($tierFilter)
            : null;

        $rows = $this->repository->fetchTierRows($resolvedTier);
        if ($rows !== []) {
            $dtos = array_map(static fn(array $row): TierTopologyDto => TierTopologyDto::fromRow($row), $rows);

            return $this->applyFilter($dtos, $statusFilter, $resolvedTier, $includeUninstalled);
        }

        $defaults = array_map(
            static fn(AppTier $tier): TierTopologyDto => TierTopologyDto::fromTier($tier),
            AppTier::cases()
        );

        return $this->applyFilter($defaults, $statusFilter, $resolvedTier, true);
    }

    /**
     * Returns tier codes that are not yet installed or paired, available for Proxmox-style Join Token pairing.
     *
     * @return list<TierTopologyDto>
     */
    public function listUnpairedTiers(): array
    {
        $all = $this->listTiers('all', null, true);

        return array_values(array_filter(
            $all,
            static fn(TierTopologyDto $dto): bool =>
                !(AppTier::tryFromTierId($dto->tierId)?->isControlPlane() ?? false) && !$dto->isActive
        ));
    }

    /**
     * Updates whether search engines (`Googlebot`, `Bingbot`, etc.) are permitted to index a tier.
     */
    public function updateSearchIndexing(
        int $tierId,
        bool $isSearchIndexable,
        ?ClusterPairingService $pairingService = null,
    ): TierTopologyDto {
        $tier = AppTier::tryFromTierId($tierId);
        if ($tier === null) {
            throw new \InvalidArgumentException('Unknown architectural tier ID.');
        }

        $current = $this->listTiers('all', $tier->value, true)[0] ?? null;
        $effectivePairing = $pairingService ?? $this->pairingService;
        if (
            !$tier->isControlPlane()
            && $current !== null
            && $current->topologyMode === 'remote'
            && $current->pairingStatus === 'paired'
            && $effectivePairing !== null
        ) {
            $effectivePairing->syncRemoteSearchIndexing($tier, $isSearchIndexable);
        }

        $this->repository->updateTierSearchIndexing($tier, $isSearchIndexable);
        $updated = $this->listTiers('all', $tier->value, true);

        return $updated[0] ?? new TierTopologyDto(
            id: $tier->tierId(),
            tierId: $tier->tierId(),
            name: $tier->displayName(),
            code: $tier->value,
            environment: 'production',
            webUrl: '/' . $tier->folderName(),
            apiBaseUrl: '/api/v1/' . $tier->folderName(),
            apiDocUrl: '/' . $tier->folderName() . '/api',
            isSearchIndexable: $isSearchIndexable,
        );
    }

    /**
     * @param list<TierTopologyDto> $list
     * @return list<TierTopologyDto>
     */
    private function applyFilter(
        array $list,
        ?string $filter,
        ?AppTier $targetTier,
        bool $includeUninstalled,
    ): array {
        $filtered = $targetTier !== null
            ? array_values(array_filter(
                $list,
                static fn(TierTopologyDto $dto): bool => $dto->tierId === $targetTier->tierId()
            ))
            : $list;

        $clean = $filter !== null ? strtolower(trim($filter)) : '';
        if ($clean === 'all') {
            return $filtered;
        }
        if ($clean !== '') {
            return array_values(array_filter(
                $filtered,
                static fn(TierTopologyDto $dto): bool =>
                    strtolower($dto->status) === $clean || strtolower($dto->pairingStatus) === $clean
            ));
        }

        return $includeUninstalled
            ? $filtered
            : array_values(array_filter($filtered, static fn(TierTopologyDto $dto): bool => $dto->isActive));
    }
}
