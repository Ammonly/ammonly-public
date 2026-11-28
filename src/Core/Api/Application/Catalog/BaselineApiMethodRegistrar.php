<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Catalog;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Enterprise Baseline API Method Registrar Orchestrator.
 *
 * Populates ApiMethodCatalog with foundational REST endpoint definitions across all architectural tiers.
 *
 * @package App\Core\Api\Application\Catalog
 */
final class BaselineApiMethodRegistrar
{
    /**
     * Registers all standard baseline API methods into catalog.
     *
     * @param ApiMethodCatalog $catalog Target catalog.
     */
    public static function registerAll(ApiMethodCatalog $catalog): void
    {
        $allTiers = [AppTier::Panel, AppTier::Helpdesk, AppTier::Crm, AppTier::Shop];

        BaselineCoreMethodRegistrar::register($catalog, $allTiers);
        BaselineEngineMethodRegistrar::register($catalog, $allTiers);
        BaselineAdministrationMethodRegistrar::register($catalog, $allTiers);
        BaselineCommerceMethodRegistrar::register($catalog);
        BaselineOperationsMethodRegistrar::register($catalog, $allTiers);
        BaselineSsoAndWebAuthnMethodRegistrar::register($catalog, $allTiers);
        BaselineThreePlaneMethodRegistrar::register($catalog, $allTiers);
    }
}
