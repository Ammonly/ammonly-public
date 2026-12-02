<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Catalog;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiAccessLevel;
use App\Core\Api\Domain\Model\ApiMethodDefinition;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Baseline Administration API Method Registrar.
 *
 * Registers access control, security profiles, organizational structure, module builder, and ops endpoints.
 */
final class BaselineAdministrationMethodRegistrar
{
    private const string PATH_ACCESS_DEF_ITEM = '/api/v1/access-definitions/{id}';

    /** @param list<AppTier> $allTiers */
    public static function register(ApiMethodCatalog $catalog, array $allTiers): void
    {
        self::registerAccessEndpoints($catalog, $allTiers);
        self::registerProfileEndpoints($catalog, $allTiers);
        self::registerStructureEndpoints($catalog, $allTiers);
        self::registerModuleBuilderEndpoints($catalog);
        self::registerPlatformOpsEndpoints($catalog);
    }

    /** @return list<AppTier> */
    private static function controlPlaneTiers(): array
    {
        return array_values(array_filter(
            AppTier::cases(),
            static fn(AppTier $t): bool => TierAccessPolicy::canManageSystemMetadata($t)
        ));
    }

    /** @param list<AppTier> $allTiers */
    private static function registerAccessEndpoints(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $panelOnly = self::controlPlaneTiers();

        $catalog->register(new ApiMethodDefinition(
            'system.access.matrix', 'GET', '/api/v1/access/matrix', 'Access',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.access.module_level', 'POST', '/api/v1/access/module-level', 'Access',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.access.bulk_module_level', 'POST', '/api/v1/access/bulk-module-level', 'Access',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.access.rules.list', 'GET', '/api/v1/access/rules/{module}', 'Access',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.access.rules.create', 'POST', '/api/v1/access/rules', 'Access',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.access.rules.delete', 'DELETE', '/api/v1/access/rules/{id}', 'Access',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.access.recompile', 'POST', '/api/v1/access/recompile', 'Access',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.users.access_matrix', 'GET', '/api/v1/users/{id}/access-matrix', 'Access',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));

        self::registerAccessDefinitionEndpoints($catalog);
    }

    private static function registerAccessDefinitionEndpoints(ApiMethodCatalog $catalog): void
    {
        $panelOnly = self::controlPlaneTiers();

        $catalog->register(new ApiMethodDefinition(
            'system.access_definitions.list', 'GET', '/api/v1/access-definitions', 'Access',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.access_definitions.create', 'POST', '/api/v1/access-definitions', 'Access',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.access_definitions.detail', 'GET', self::PATH_ACCESS_DEF_ITEM, 'Access',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.access_definitions.update', 'PUT', self::PATH_ACCESS_DEF_ITEM, 'Access',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.access_definitions.patch', 'PATCH', self::PATH_ACCESS_DEF_ITEM, 'Access',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.access_definitions.delete', 'DELETE', self::PATH_ACCESS_DEF_ITEM, 'Access',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.access_definitions.modules', 'GET', '/api/v1/access-definitions/{id}/modules', 'Access',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.access_definitions.module_update', 'POST', '/api/v1/access-definitions/{id}/module', 'Access',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.access_definitions.rules.list', 'GET', '/api/v1/access-definitions/{id}/rules', 'Access',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.access_definitions.rules.create', 'POST', '/api/v1/access-definitions/{id}/rules', 'Access',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.access_definitions.rules.delete',
            'DELETE',
            '/api/v1/access-definitions/{id}/rules/{ruleId}',
            'Access',
            accessLevel: ApiAccessLevel::PanelOnly,
            allowedTiers: $panelOnly,
            isPanelOnly: true
        ));
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerProfileEndpoints(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $panelOnly = self::controlPlaneTiers();

        $catalog->register(new ApiMethodDefinition(
            'system.profiles.list', 'GET', '/api/v1/profiles', 'Profiles',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.profiles.matrix', 'GET', '/api/v1/profiles/{id}/matrix', 'Profiles',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.profiles.matrix.save', 'POST', '/api/v1/profiles/{id}/matrix', 'Profiles',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.profiles.module.save', 'POST', '/api/v1/profiles/{id}/module', 'Profiles',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.profiles.bulk_module.save', 'POST', '/api/v1/profiles/{id}/bulk-module', 'Profiles',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.profiles.field.save', 'POST', '/api/v1/profiles/{id}/field', 'Profiles',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.profiles.bulk_field.save', 'POST', '/api/v1/profiles/{id}/bulk-field', 'Profiles',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.profiles.action.save', 'POST', '/api/v1/profiles/{id}/action', 'Profiles',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.users.profile_matrix', 'GET', '/api/v1/users/{id}/profile-matrix', 'Profiles',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerStructureEndpoints(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $panelOnly = self::controlPlaneTiers();

        $catalog->register(new ApiMethodDefinition(
            'system.structure.tree', 'GET', '/api/v1/structure/tree', 'Structure',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.structure.map_points', 'GET', '/api/v1/structure/map-points', 'Structure',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.structure.map_points_id', 'GET', '/api/v1/structure/map-points/{id}', 'Structure',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.structure.can_delete', 'GET', '/api/v1/structure/{id}/can-delete', 'Structure',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.structure.reassign', 'POST', '/api/v1/structure/{id}/reassign', 'Structure',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.structure.users.list', 'GET', '/api/v1/structure/{id}/users', 'Structure',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.structure.users.sync', 'POST', '/api/v1/structure/{id}/users', 'Structure',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
    }

    private static function registerModuleBuilderEndpoints(ApiMethodCatalog $catalog): void
    {
        $panelOnly = self::controlPlaneTiers();

        $catalog->register(new ApiMethodDefinition(
            'system.builder.options', 'GET', '/api/v1/system/module-builder/metadata-options', 'ModuleBuilder',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.builder.schema', 'GET', '/api/v1/system/module-builder/schema/{id}', 'ModuleBuilder',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.builder.suggest', 'POST', '/api/v1/system/module-builder/suggest-field', 'ModuleBuilder',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.builder.create', 'POST', '/api/v1/system/module-builder/create', 'ModuleBuilder',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.builder.update', 'PUT', '/api/v1/system/module-builder/update/{id}', 'ModuleBuilder',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.builder.update_post', 'POST', '/api/v1/system/module-builder/update/{id}', 'ModuleBuilder',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.builder.delete', 'DELETE', '/api/v1/system/module-builder/{id}', 'ModuleBuilder',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.extensions.packages', 'GET', '/api/v1/system/extensions/packages', 'ModuleBuilder',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
    }

    private static function registerPlatformOpsEndpoints(ApiMethodCatalog $catalog): void
    {
        $panelOnly = self::controlPlaneTiers();
        $allTiers  = AppTier::cases();

        $catalog->register(new ApiMethodDefinition(
            'system.settings.read', 'GET', '/api/v1/settings', 'Settings',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.settings.update', 'POST', '/api/v1/settings', 'Settings',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.settings.catalog', 'GET', '/api/v1/settings/catalog', 'Settings',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.settings.item.read', 'GET', '/api/v1/settings/{key}', 'Settings',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.settings.item.update', 'PUT', '/api/v1/settings/{key}', 'Settings',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.instance.context', 'GET', '/api/v1/instance/context', 'Instance',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.audit.list', 'GET', '/api/v1/audit', 'Audit',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.audit.prune', 'POST', '/api/v1/audit/prune', 'Audit',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.cron.trigger', 'POST', '/api/v1/cron/trigger', 'Cron',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.cron.activity', 'GET', '/api/v1/cron/{id}/activity', 'Cron',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.search.settings.read', 'GET', '/api/v1/search/settings', 'Search',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.search.settings.save', 'POST', '/api/v1/search/settings', 'Search',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));

        self::registerDebuggingEndpoints($catalog);
        self::registerClusterTopologyEndpoints($catalog);
    }

    private static function registerClusterTopologyEndpoints(ApiMethodCatalog $catalog): void
    {
        $panelOnly = self::controlPlaneTiers();
        $allTiers  = AppTier::cases();

        $catalog->register(new ApiMethodDefinition(
            'system.server.instances.list', 'GET', '/api/v1/server/instances', 'ServerInstances',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.server.instances.preview', 'POST', '/api/v1/server/instances/preview-token', 'ServerInstances',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.server.instances.pair', 'POST', '/api/v1/server/instances/pair', 'ServerInstances',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.server.instances.ping', 'POST', '/api/v1/server/instances/{id}/ping', 'ServerInstances',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.server.instances.unpair', 'DELETE', '/api/v1/server/instances/{id}/pair', 'ServerInstances',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.server.instances.indexing', 'PATCH', '/api/v1/server/instances/{id}/indexing', 'ServerInstances',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.server.instances.indexing_post',
            'POST',
            '/api/v1/server/instances/{id}/indexing',
            'ServerInstances',
            accessLevel: ApiAccessLevel::PanelOnly,
            allowedTiers: $panelOnly,
            isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.cluster.handshake', 'POST', '/api/v1/cluster/handshake', 'Cluster',
            accessLevel: ApiAccessLevel::Public, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.cluster.health', 'GET', '/api/v1/cluster/health', 'Cluster',
            requiredScope: 'cluster:read', accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.cluster.unpair', 'POST', '/api/v1/cluster/unpair', 'Cluster',
            requiredScope: 'cluster:write', accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        foreach ([
            ['system.sync.record', 'POST', '/api/v1/sync/record', 'cluster:sync'],
            ['system.sync.events', 'GET', '/api/v1/sync/events', 'sync:read'],
            ['system.sync.retry', 'POST', '/api/v1/sync/retry/{id}', 'sync:write'],
        ] as [$name, $httpMethod, $pattern, $scope]) {
            $catalog->register(new ApiMethodDefinition(
                $name, $httpMethod, $pattern, 'Sync', requiredScope: $scope,
                accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
            ));
        }
    }

    private static function registerDebuggingEndpoints(ApiMethodCatalog $catalog): void
    {
        $panelOnly = self::controlPlaneTiers();
        foreach ([
            ['system.debugging.tiers', 'GET', '/api/v1/debugging/tiers'],
            ['system.debugging.tier', 'GET', '/api/v1/debugging/tier/{tier}'],
            ['system.debugging.level', 'POST', '/api/v1/debugging/tier/{tier}/level'],
            ['system.debugging.logs', 'GET', '/api/v1/debugging/tier/{tier}/logs'],
            ['system.debugging.logs.clear', 'POST', '/api/v1/debugging/tier/{tier}/logs/clear'],
            ['system.debugging.logs.download', 'GET', '/api/v1/debugging/tier/{tier}/logs/download'],
        ] as [$name, $httpMethod, $pattern]) {
            $catalog->register(new ApiMethodDefinition(
                $name, $httpMethod, $pattern, 'Debugging',
                accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
            ));
        }
    }
}
