<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Grid\Widget\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Immutable value object capturing the validated active tier scope for grid widget operations.
 *
 * Ensures every dashboard and module grid operation reads/writes exclusively against a single
 * tier prefix (`p_`, `h_`, `c_`, `s_`) and isolates per-user layout preferences across tiers.
 *
 * @package App\Core\Grid\Widget\Domain\Model
 */
final readonly class WidgetTierScope
{
    public function __construct(
        public AppTier $tier,
        public string $tablePrefix,
        public bool $isCrossTier,
        public bool $explicitlyRequested = false,
    ) {
    }

    /**
     * Returns a tier-isolated preference module key so layout coordinates and chart parameters
     * never collide across Panel, Helpdesk, CRM, and Shop dashboards.
     */
    public function preferenceModuleKey(string $moduleName): string
    {
        return $this->isCrossTier ? $this->tier->value . ':' . $moduleName : $moduleName;
    }

    /**
     * Returns the query parameter value to preserve on tab/navigation URLs, or null when implicit.
     */
    public function tierQueryValue(): ?string
    {
        return ($this->isCrossTier || $this->explicitlyRequested) ? $this->tier->value : null;
    }
}
