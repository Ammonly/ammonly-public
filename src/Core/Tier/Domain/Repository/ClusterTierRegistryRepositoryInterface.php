<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Persistence contract for cluster tier topology state and scoped inter-tier API keys.
 *
 * @package App\Core\Tier\Domain\Repository
 */
interface ClusterTierRegistryRepositoryInterface
{
    /**
     * Fetches ordered tier rows from the database registry.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchTierRows(?AppTier $targetTier = null): array;

    /**
     * Registers or rotates a cluster bridge API key hash in `<prefix>core_api_key_records`.
     *
     * @param list<string> $scopes
     */
    public function upsertClusterApiKey(
        string $keyName,
        string $rawBearerToken,
        AppTier $storageTier,
        array $scopes = ['*'],
        ?int $actorTierId = null,
        ?int $ownerId = null,
    ): void;

    /**
     * Revokes a named cluster API key from `<prefix>core_api_key_records`.
     */
    public function revokeClusterApiKey(string $keyName, AppTier $storageTier): void;

    /**
     * Persists a newly paired remote tier node in `p_core_tiers`.
     *
     * @param array<string, mixed> $attributes
     */
    public function savePairedRemoteTier(AppTier $tier, array $attributes): void;

    /**
     * Updates the health-check status and optional heartbeat timestamp of a tier node.
     */
    public function updateHeartbeatStatus(AppTier $tier, string $pairingStatus, ?string $heartbeatAt): void;

    /**
     * Marks a tier node as unpaired/uninstalled in `p_core_tiers` and revokes its cluster API key.
     */
    public function markTierUninstalled(AppTier $tier): void;

    /**
     * Synchronizes enabled vs uninstalled local tiers in `p_core_tiers` during installation.
     *
     * @param list<AppTier>        $enabledTiers
     * @param array<string, array{web_url: string, api_base_url: string, api_doc_url: string}> $tierUrls
     */
    public function syncInstalledTiersTopology(
        array $enabledTiers,
        array $tierUrls = [],
        string $environment = 'production',
    ): void;

    /**
     * Updates the `is_search_indexable` policy flag for a tier in `p_core_tiers` and its local tier mirror.
     */
    public function updateTierSearchIndexing(AppTier $tier, bool $isSearchIndexable): void;
}
