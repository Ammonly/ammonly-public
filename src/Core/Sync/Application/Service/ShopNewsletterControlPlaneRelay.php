<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Infrastructure\Client\TierRestApiClientInterface;

/**
 * Relays Shop <-> CRM newsletter subscription synchronization signals to the Panel Control Plane
 * (`POST /api/v1/sync/record`) without any direct Shop <-> CRM connection.
 *
 * @package App\Core\Sync\Application\Service
 */
final readonly class ShopNewsletterControlPlaneRelay
{
    private StorefrontControlPlaneRelay $relay;

    public function __construct(
        ?TierRestApiClientInterface $panelClient = null,
        ?StorefrontControlPlaneRelay $relay = null
    ) {
        $this->relay = $relay ?? new StorefrontControlPlaneRelay($panelClient);
    }

    public static function fromEnvironment(): self
    {
        return new self(null, StorefrontControlPlaneRelay::fromEnvironment());
    }

    public function isConfigured(): bool
    {
        return $this->relay->isConfigured();
    }

    public function relayShopSubscriptionToPanel(int $shopSubscriptionId, string $operation = 'update'): ?int
    {
        return $this->relay->relayForTargetId('shop', 'shop_newsletter', $shopSubscriptionId, $operation, 2);
    }

    public function relayCrmNewsletterToPanel(int $crmRecordId, string $operation = 'update'): bool
    {
        return $this->relay->relayForUpdate('crm', 'newsletter', $crmRecordId, $operation, 2);
    }
}
