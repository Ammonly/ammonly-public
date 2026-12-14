<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Client;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;

/**
 * Runtime registry holding the active container's `TierApiClientInterface` (`ClusterAwareTierApiClient`).
 *
 * Bridges early-boot services (`CentralEngine` gateways) to the topology-aware inter-tier API client
 * (`InternalSubRequestApiClient` locally, `HttpTierApiClient` remotely) without circular DI construction.
 *
 * @package App\Core\Api\Client
 */
final class ClusterTierClientRuntimeRegistry implements ResettableCacheInterface
{
    private static ?TierApiClientInterface $client = null;

    public static function set(?TierApiClientInterface $client): void
    {
        RuntimeMemoryRegistry::register(self::class);
        self::$client = $client;
    }

    public static function get(): ?TierApiClientInterface
    {
        return self::$client;
    }

    public static function resetMemoryState(): void
    {
        self::$client = null;
    }
}
