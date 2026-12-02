<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Catalog;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiAccessLevel;
use App\Core\Api\Domain\Model\ApiMethodDefinition;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Baseline Engine API Method Registrar.
 *
 * Registers universal Engine CRUD, widgets, avatars, media, kanban, and document management endpoints.
 *
 * @package App\Core\Api\Application\Catalog
 */
final class BaselineEngineMethodRegistrar
{
    private const string PATH_RECORDS_MODULE_ID = '/api/v1/records/{module}/{id}';
    private const string PATH_ENGINE_MODULE_ID = '/api/v1/engine/{module}/{id}';

    /**
     * @param list<AppTier> $allTiers
     */
    public static function register(ApiMethodCatalog $catalog, array $allTiers): void
    {
        self::registerAvatarAndMediaMethods($catalog, $allTiers);
        self::registerWidgetManagementMethods($catalog, $allTiers);
        self::registerDocumentFeatureMethods($catalog, $allTiers);
        self::registerModuleSchemaAndWidgetMethods($catalog, $allTiers);
        self::registerRecordCrudMethods($catalog, $allTiers);
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerRecordCrudMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $catalog->register(new ApiMethodDefinition(
            'engine.records.list', 'GET', '/api/v1/records/{module}', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.records.create', 'POST', '/api/v1/records/{module}', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.records.read', 'GET', self::PATH_RECORDS_MODULE_ID, 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.records.update', 'PUT', self::PATH_RECORDS_MODULE_ID, 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.records.delete', 'DELETE', self::PATH_RECORDS_MODULE_ID, 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.modules.list', 'GET', '/api/v1/modules/{module}', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.modules.records.list', 'GET', '/api/v1/modules/{module}/records', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.universal.list', 'GET', '/api/v1/engine/{module}', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.universal.list_action', 'GET', '/api/v1/engine/{module}/list', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.universal.navigation', 'GET', '/api/v1/engine/{module}/{id}/navigation', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.universal.status', 'PUT', '/api/v1/engine/{module}/{id}/status', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.universal.create', 'POST', '/api/v1/engine/{module}', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.universal.read', 'GET', self::PATH_ENGINE_MODULE_ID, 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.universal.update', 'PUT', self::PATH_ENGINE_MODULE_ID, 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.universal.delete', 'DELETE', self::PATH_ENGINE_MODULE_ID, 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerModuleSchemaAndWidgetMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $catalog->register(new ApiMethodDefinition(
            'engine.schema', 'GET', '/api/v1/engine/{module}/schema', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.fields', 'GET', '/api/v1/engine/{module}/fields', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.grid', 'GET', '/api/v1/engine/{module}/grid', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.kanban', 'GET', '/api/v1/engine/{module}/kanban', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.feature.kanban', 'GET', '/api/v1/{module}/kanban', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.timeline', 'GET', '/api/v1/engine/{module}/{id}/timeline', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.hierarchy', 'GET', '/api/v1/engine/{module}/{id}/hierarchy', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.restore_revision', 'POST', '/api/v1/engine/{module}/{id}/restore-revision', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.content_versions', 'GET', '/api/v1/engine/{module}/{id}/content-versions', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.content_versions_restore',
            'POST',
            '/api/v1/engine/{module}/{id}/content-versions-restore',
            'Engine',
            accessLevel: ApiAccessLevel::Authenticated,
            allowedTiers: $allTiers,
            isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.password.reveal', 'POST', '/api/v1/engine/{module}/{id}/password-reveal', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.password.generate_record', 'POST', '/api/v1/engine/{module}/{id}/password-generate', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.password.generate_module', 'POST', '/api/v1/engine/{module}/password-generate', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.password.change_record', 'POST', '/api/v1/engine/{module}/{id}/change-password', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.password.check_record', 'POST', '/api/v1/engine/{module}/{id}/check-password', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.password.check_module', 'POST', '/api/v1/engine/{module}/check-password', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.relation_options', 'GET', '/api/v1/engine/{module}/relation-options', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.bulk_action', 'POST', '/api/v1/engine/{module}/bulk-action', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.reorder', 'POST', '/api/v1/engine/{module}/reorder', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.export', 'POST', '/api/v1/engine/{module}/export', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.import.analyze', 'POST', '/api/v1/engine/{module}/import/analyze', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.import.execute', 'POST', '/api/v1/engine/{module}/import/execute', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.import.job_status', 'GET', '/api/v1/engine/{module}/import/jobs/{id}', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.favorite', 'POST', '/api/v1/engine/{module}/{id}/favorite', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.pin', 'POST', '/api/v1/engine/{module}/{id}/pin', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.calendar.events', 'GET', '/api/v1/engine/{module}/calendar-events', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.widget.render', 'GET', '/api/v1/engine/{module}/widget/{id}/render', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.widget.positions', 'POST', '/api/v1/engine/{module}/widget/positions', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.widget.params', 'POST', '/api/v1/engine/{module}/widget/{id}/params', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.widget.reset', 'POST', '/api/v1/engine/{module}/widget/reset', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.widget.reset_single', 'POST', '/api/v1/engine/{module}/widget/{id}/reset', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        self::registerFilterCustomizationMethods($catalog, $allTiers);
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerFilterCustomizationMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $catalog->register(new ApiMethodDefinition(
            'engine.filter.columns.modal', 'GET', '/api/v1/engine/{module}/filters/{id}/columns-modal', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.filter.columns.save', 'POST', '/api/v1/engine/{module}/filters/{id}/columns', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.filter.columns.reset', 'POST', '/api/v1/engine/{module}/filters/{id}/columns/reset', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.filter.cards.modal', 'GET', '/api/v1/engine/{module}/filters/{id}/cards-modal', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.filter.cards.save', 'POST', '/api/v1/engine/{module}/filters/{id}/cards', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.filter.cards.reset', 'POST', '/api/v1/engine/{module}/filters/{id}/cards/reset', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerWidgetManagementMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $catalog->register(new ApiMethodDefinition(
            'engine.widgets.sources', 'GET', '/api/v1/engine/widgets/available-sources', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.widgets.catalog', 'GET', '/api/v1/engine/widgets/catalog', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.widgets.filters', 'GET', '/api/v1/engine/widgets/fields-and-filters', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.widgets.preview', 'POST', '/api/v1/engine/widgets/preview', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.widgets.hidden', 'GET', '/api/v1/engine/widgets/hidden', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.widgets.hide', 'POST', '/api/v1/engine/widgets/{id}/hide', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.widgets.restore', 'POST', '/api/v1/engine/widgets/{id}/restore', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.widgets.create', 'POST', '/api/v1/engine/widgets/create', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.widgets.data', 'GET', '/api/v1/engine/widgets/{id}/data', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.widgets.delete', 'DELETE', '/api/v1/engine/widgets/{id}', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.widgets.cache.reset', 'POST', '/api/v1/engine/widget/cache/reset', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerAvatarAndMediaMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $catalog->register(new ApiMethodDefinition(
            'engine.ownership.autocomplete', 'GET', '/api/v1/engine/ownership/autocomplete', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.avatar.catalog', 'GET', '/api/v1/engine/avatar/catalog', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.avatar.generate', 'POST', '/api/v1/engine/avatar/generate', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.avatar.upload', 'POST', '/api/v1/engine/avatar/upload', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.media.upload', 'POST', '/api/v1/engine/media/upload', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerDocumentFeatureMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $catalog->register(new ApiMethodDefinition(
            'engine.documents.settings', 'GET', '/api/v1/documents/settings', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.documents.bulk_upload', 'POST', '/api/v1/documents/bulk-upload', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.documents.upload_files', 'POST', '/api/v1/documents/{id}/upload-files', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.documents.files.list', 'GET', '/api/v1/documents/{id}/files', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'engine.documents.files.delete', 'DELETE', '/api/v1/documents/{id}/files/{fileId}', 'Engine',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $folderTiers = array_values(array_filter(
            AppTier::cases(),
            static fn(AppTier $t): bool => !\App\Core\Tier\Application\Policy\TierAccessPolicy::canManageSystemMetadata(
                $t
            ) && !\App\Core\Tier\Application\Policy\TierAccessPolicy::hasCapability($t, 'storefront')
        ));
        foreach ([
            ['engine.documents.folders.tree', 'GET', '/api/v1/documents/folders'],
            ['engine.documents.folders.create', 'POST', '/api/v1/documents/folders'],
            ['engine.documents.folders.update', 'PUT', '/api/v1/documents/folders/{id}'],
            ['engine.documents.folders.delete', 'DELETE', '/api/v1/documents/folders/{id}'],
            ['engine.documents.folders.assign', 'POST', '/api/v1/documents/folders/assign'],
        ] as [$code, $method, $route]) {
            $catalog->register(new ApiMethodDefinition(
                $code, $method, $route, 'Engine',
                accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $folderTiers
            ));
        }
    }
}
