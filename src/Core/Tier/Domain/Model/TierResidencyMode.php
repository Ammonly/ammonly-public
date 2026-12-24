<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Canonical Data Residency & Synchronization Archetype for an Architectural Tier.
 *
 * - `control_plane`: Orchestrates downward `Control Plane -> Tier` System-API traffic; never accepts upward calls.
 * - `persistent`: System-of-Record / operational tier storing business data permanently with standard API CRUD & audit.
 * - `on_demand`: Zero-rest-PII edge tier enforcing Write-Only intake + Post-Sync ACK eviction and lease-bound
 *   on-demand hydration for authenticated sessions and dedicated share links (`link` / `link + password`).
 *
 * @package App\Core\Tier\Domain\Model
 */
enum TierResidencyMode: string
{
    case ControlPlane = 'control_plane';
    case Persistent = 'persistent';
    case OnDemand = 'on_demand';

    public function isControlPlane(): bool
    {
        return $this === self::ControlPlane;
    }

    public function isPersistent(): bool
    {
        return $this === self::Persistent;
    }

    public function isOnDemand(): bool
    {
        return $this === self::OnDemand;
    }

    public function requiresPostSyncEviction(): bool
    {
        return $this === self::OnDemand;
    }

    public function requiresLeaseForPrivateReads(): bool
    {
        return $this === self::OnDemand;
    }

    public function suppressesLocalCrudAuditPii(): bool
    {
        return $this === self::OnDemand;
    }

    public static function fromRaw(?string $raw, self $fallback = self::Persistent): self
    {
        $clean = strtolower(trim((string) $raw));

        return match ($clean) {
            'control_plane' => self::ControlPlane,
            'on_demand', 'ephemeral', 'ephemeral_on_demand' => self::OnDemand,
            'persistent', 'persistent_mirror', 'persistent_override' => self::Persistent,
            default => $fallback,
        };
    }
}
