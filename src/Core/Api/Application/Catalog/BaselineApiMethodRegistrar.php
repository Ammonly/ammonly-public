<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Catalog;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiAccessLevel;
use App\Core\Api\Domain\Model\ApiMethodDefinition;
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
        $allTiers = AppTier::cases();
        $workTiers = array_values(array_filter(
            $allTiers,
            static fn(AppTier $t): bool => !$t->hasCapability('cms')
        ));

        BaselineCoreMethodRegistrar::register($catalog, $allTiers);
        BaselineEngineMethodRegistrar::register($catalog, $allTiers);
        BaselineAdministrationMethodRegistrar::register($catalog, $allTiers);
        BaselineCommerceMethodRegistrar::register($catalog);
        BaselineLogisticsMethodRegistrar::register($catalog);
        BaselineOperationsMethodRegistrar::register($catalog, $allTiers);
        BaselineSsoAndWebAuthnMethodRegistrar::register($catalog, $allTiers);
        BaselineThreePlaneMethodRegistrar::register($catalog, $allTiers);

        $catalog->register(new ApiMethodDefinition(
            'engine.record_views.blocks',
            'GET',
            '/api/v1/engine/{module}/record-views/{slug}/blocks',
            'Engine',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $workTiers,
            isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.record_views.preferences.save',
            'PUT',
            '/api/v1/engine/{module}/record-views/{slug}/preferences',
            'Engine',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $workTiers,
            isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.record_views.preferences.reset',
            'DELETE',
            '/api/v1/engine/{module}/record-views/{slug}/preferences',
            'Engine',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $workTiers,
            isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.record.mark_timeline_read',
            'POST',
            '/api/v1/engine/{module}/{id}/mark-timeline-read',
            'Engine',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $allTiers,
            isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.calendar.reschedule',
            'POST',
            '/api/v1/engine/calendar/{id}/reschedule',
            'Engine',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $allTiers
        ));

        ExtensionApiMethodRegistrar::registerAll($catalog);
    }
}
