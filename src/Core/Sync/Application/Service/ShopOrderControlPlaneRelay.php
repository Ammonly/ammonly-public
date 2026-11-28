<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Infrastructure\Client\TierRestApiClientInterface;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Relays Shop <-> CRM order synchronization requests to the Panel Control Plane (`/api/v1/sync/record`)
 * when an isolated tier DB account (`usr_shop` or `usr_crm`) lacks cross-prefix DML privileges.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class ShopOrderControlPlaneRelay
{
    private StorefrontControlPlaneRelay $relay;

    public function __construct(
        ?TierRestApiClientInterface $panelClient = null,
        ?StorefrontControlPlaneRelay $relay = null
    ) {
        $this->relay = $relay ?? new StorefrontControlPlaneRelay($panelClient);
    }

    public static function fromEnvironment(
        ?AppTier $activeTier = null,
        ?ClusterPeerKeyStore $peerKeyStore = null,
    ): self {
        return new self(null, StorefrontControlPlaneRelay::fromEnvironment($activeTier, $peerKeyStore));
    }

    public function isConfigured(): bool
    {
        return $this->relay->isConfigured();
    }

    public function relayShopOrderToCrm(int $shopOrderId): ?int
    {
        return $this->relay->relayForTargetId('shop', 'shop_orders', $shopOrderId, 'create', 2);
    }

    public function relayCrmOrderToShop(int $crmOrderId, string $operation = 'update'): bool
    {
        return $this->relay->relayForUpdate('crm', 'orders', $crmOrderId, $operation, 2);
    }
}
