<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Catalog;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiAccessLevel;
use App\Core\Api\Domain\Model\ApiMethodDefinition;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Baseline Operations API Method Registrar.
 *
 * Registers collaboration comments, webmail, GIS mapping, PDF templates, and dashboard widgets.
 *
 * @package App\Core\Api\Application\Catalog
 */
final class BaselineOperationsMethodRegistrar
{
    /**
     * @param list<AppTier> $allTiers
     */
    public static function register(ApiMethodCatalog $catalog, array $allTiers): void
    {
        self::registerCommentMethods($catalog, $allTiers);
        self::registerMailMethods($catalog, $allTiers);
        self::registerMapsMethods($catalog, $allTiers);
        self::registerPdfMethods($catalog, $allTiers);
        self::registerDashboardMethods($catalog, $allTiers);
        self::registerWorkflowMethods($catalog, $allTiers);
        self::registerChecklistMethods($catalog, $allTiers);
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerCommentMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $catalog->register(new ApiMethodDefinition(
            'ops.comments.autocomplete', 'GET', '/api/v1/comments/autocomplete', 'Comments',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.comments.mentions', 'GET', '/api/v1/comments/mentions', 'Comments',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.comments.unread_count', 'GET', '/api/v1/comments/mentions/unread-count', 'Comments',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.comments.mark_all_read', 'POST', '/api/v1/comments/mentions/mark-all-read', 'Comments',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.comments.mark_read', 'POST', '/api/v1/comments/mentions/{id}/mark-read', 'Comments',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.comments.record.list', 'GET', '/api/v1/comments/{module}/{id}', 'Comments',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.comments.record.create', 'POST', '/api/v1/comments/{module}/{id}', 'Comments',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.comments.toggle_pin', 'POST', '/api/v1/comments/{id}/toggle-pin', 'Comments',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.comments.toggle_verify', 'POST', '/api/v1/comments/{id}/toggle-verify', 'Comments',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.comments.delete', 'DELETE', '/api/v1/comments/{id}', 'Comments',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerMailMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $catalog->register(new ApiMethodDefinition(
            'ops.mail.accounts', 'GET', '/api/v1/mail/accounts', 'Mail',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.mail.send', 'POST', '/api/v1/mail/send', 'Mail',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.mail.sync', 'POST', '/api/v1/mail/sync', 'Mail',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.mail.events', 'GET', '/api/v1/mail/events', 'Mail',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.mail.test_connection', 'POST', '/api/v1/mail/smtp/{id}/test-connection', 'Mail',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.mail.enqueue', 'POST', '/api/v1/mail/enqueue', 'Mail',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.mail.webmail.recipients', 'GET', '/api/v1/mail/webmail/recipients', 'Mail',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.mail.webmail.org_domains', 'GET', '/api/v1/mail/webmail/organization-domains', 'Mail',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.mail.webmail.accounts', 'GET', '/api/v1/mail/webmail/accounts', 'Mail',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.mail.webmail.connect', 'POST', '/api/v1/mail/webmail/connect', 'Mail',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerMapsMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $catalog->register(new ApiMethodDefinition(
            'ops.maps.geocode', 'GET', '/api/v1/maps/geocode', 'Maps',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.maps.reverse', 'GET', '/api/v1/maps/reverse', 'Maps',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.maps.route', 'GET', '/api/v1/maps/route', 'Maps',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.maps.points', 'GET', '/api/v1/maps/points', 'Maps',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.maps.hierarchy', 'GET', '/api/v1/maps/hierarchy', 'Maps',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.maps.trip', 'GET', '/api/v1/maps/trip', 'Maps',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.maps.nearby', 'GET', '/api/v1/maps/nearby', 'Maps',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.maps.gpx', 'GET', '/api/v1/maps/gpx', 'Maps',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.maps.providers', 'GET', '/api/v1/maps/providers', 'Maps',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerPdfMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $catalog->register(new ApiMethodDefinition(
            'ops.pdf.templates', 'GET', '/api/v1/pdf/templates', 'Pdf',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.pdf.variables', 'GET', '/api/v1/pdf/variables', 'Pdf',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.pdf.compile_blocks', 'POST', '/api/v1/pdf/compile-blocks', 'Pdf',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.pdf.generate', 'GET', '/api/v1/pdf/generate/{templateId}/{recordId}', 'Pdf',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.pdf.versions', 'GET', '/api/v1/pdf/templates/{id}/versions', 'Pdf',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerDashboardMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $catalog->register(new ApiMethodDefinition(
            'ops.dashboard.toggle', 'POST', '/api/v1/dashboard/widgets/toggle', 'Dashboard',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.dashboard.current_events', 'GET', '/api/v1/dashboard/widgets/current-events', 'Dashboard',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.dashboard.overdue_events', 'GET', '/api/v1/dashboard/widgets/overdue-events', 'Dashboard',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.dashboard.events.detail', 'GET', '/api/v1/dashboard/events/{id}', 'Dashboard',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.dashboard.events.action', 'POST', '/api/v1/dashboard/events/{id}/action', 'Dashboard',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerWorkflowMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $catalog->register(new ApiMethodDefinition(
            'ops.workflows.import', 'POST', '/api/v1/workflows/import', 'Workflows',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.workflows.wizard_save', 'POST', '/api/v1/workflows/wizard-save', 'Workflows',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.workflows.blueprints', 'GET', '/api/v1/workflows/blueprints', 'Workflows',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.workflows.blueprints.apply', 'POST', '/api/v1/workflows/blueprints/apply', 'Workflows',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.workflows.pin_data', 'POST', '/api/v1/workflows/{id}/pin-data', 'Workflows',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.workflows.graph.get', 'GET', '/api/v1/workflows/{id}/graph', 'Workflows',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.workflows.graph.save', 'PUT', '/api/v1/workflows/{id}/graph', 'Workflows',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.workflows.summary', 'GET', '/api/v1/workflows/{id}/summary', 'Workflows',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.workflows.export', 'GET', '/api/v1/workflows/{id}/export', 'Workflows',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.workflows.monitor', 'GET', '/api/v1/workflows/{id}/monitor', 'Workflows',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.workflows.replay', 'POST', '/api/v1/workflows/{id}/replay/{runId}', 'Workflows',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.workflows.execute_manual', 'POST', '/api/v1/workflows/{id}/execute-manual', 'Workflows',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerChecklistMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $catalog->register(new ApiMethodDefinition(
            'ops.checklist.designer', 'GET', '/api/v1/engine/checklist/designer', 'Checklist',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.checklist.quick_create', 'POST', '/api/v1/engine/checklist/quick-create', 'Checklist',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.checklist.reorder', 'POST', '/api/v1/engine/checklist/reorder', 'Checklist',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.checklist.record.state', 'GET', '/api/v1/engine/{module}/{id}/checklist', 'Checklist',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.checklist.record.toggle', 'POST', '/api/v1/engine/{module}/{id}/checklist/{checklistId}/toggle',
            'Checklist', accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.checklist.record.note', 'PATCH', '/api/v1/engine/{module}/{id}/checklist/{checklistId}/note',
            'Checklist', accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.checklist.record.note_post', 'POST', '/api/v1/engine/{module}/{id}/checklist/{checklistId}/note',
            'Checklist', accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.checklist.record.stage', 'PATCH', '/api/v1/engine/{module}/{id}/checklist/stage', 'Checklist',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'ops.checklist.record.stage_post', 'POST', '/api/v1/engine/{module}/{id}/checklist/stage', 'Checklist',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers, isModuleScoped: true
        ));
    }
}
