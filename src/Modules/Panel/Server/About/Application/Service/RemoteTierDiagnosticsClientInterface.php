<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Remote Tier Diagnostics Client Interface.
 *
 * Contract for querying live or cached system requirements and benchmark diagnostics
 * across independent architectural tiers (Panel, Helpdesk, CRM) via REST API.
 *
 * @package App\Modules\Panel\Server\About\Application\Service
 */
interface RemoteTierDiagnosticsClientInterface
{
    /**
     * Fetches diagnostic benchmark report for a specific application tier.
     *
     * @param AppTier     $tier           Target application tier to inspect.
     * @param string|null $filterCategory Optional category or subcategory filter.
     * @param bool        $forceRefresh   Whether to bypass cache and execute live inspection.
     * @return array<string, mixed> Structured diagnostics payload including summary, categories, and meta.
     */
    public function fetchDiagnostics(
        AppTier $tier,
        ?string $filterCategory = null,
        bool $forceRefresh = false
    ): array;

    /**
     * Clears cached diagnostic report for the specified tier.
     *
     * @param AppTier     $tier           Target application tier.
     * @param string|null $filterCategory Optional category filter.
     */
    public function clearCache(AppTier $tier, ?string $filterCategory = null): void;
}
