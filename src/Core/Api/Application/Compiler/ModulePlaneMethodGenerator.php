<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Compiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\ApiFieldProjectionGuard;
use App\Core\Api\Domain\Model\ApiAccessLevel;
use App\Core\Api\Domain\Model\ApiMethodDefinition;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Compiles metadata-driven Engine, Capability, and Action API methods per active module.
 *
 * Enforces:
 * - `is_control_plane_only = 1` -> `ApiPlane::System` (`PanelOnly`).
 * - `type = 'log'` -> strictly read-only (`list`, `read`, `fields`, `schema`, `export`).
 * - Optional capabilities (`kanban`, `gantt`, `calendar`, `nested_set`, `grid`, `inventory`)
 *   generated solely when enabled on the module record.
 * - Separate `edit_state` capability for `special_access` transitions.
 *
 * @package App\Core\Api\Application\Compiler
 */
final readonly class ModulePlaneMethodGenerator
{
    /** @var list<string> Control-plane administrative modules bound to `ApiPlane::System`. */
    private const array CONTROL_PLANE_MODULES = [
        'account_lockouts', 'automation_cron', 'automation_queue', 'layout_widgets',
        'logs_api', 'logs_cron', 'mail_queue', 'mail_servers', 'mail_smtp',
        'server_instances', 'sso_providers', 'sync_monitor', 'sync_profiles',
        'system_access', 'system_actions', 'system_api', 'system_debugging',
        'system_fields', 'system_modules', 'system_profiles',
        'system_record_views', 'system_sections', 'system_sharing', 'system_uitypes',
        'user_password_resets', 'view_templates', 'workflows',
    ];

    /** @var list<string> Read-safe action names permitted on `log` modules. */
    private const array READ_ONLY_ACTION_NAMES = [
        'export_data', 'export_pdf', 'bulk_pdf', 'download_document',
    ];

    /**
     * Generates compiled API method definitions for a single active module row.
     *
     * @param array<string, mixed>       $moduleRow
     * @param list<array<string, mixed>> $moduleActions
     * @param list<array<string, mixed>> $globalActions
     * @param list<string>               $moduleFields
     * @param list<array<string, mixed>> $customDeclarations
     * @return list<ApiMethodDefinition>
     */
    public function generateForModule(
        AppTier $tier,
        array $moduleRow,
        array $moduleActions = [],
        array $globalActions = [],
        array $moduleFields = [],
        array $customDeclarations = [],
    ): array {
        $mod = trim((string) ($moduleRow['name'] ?? ''));
        if ($mod === '') {
            return [];
        }

        $type = strtolower(trim((string) ($moduleRow['type'] ?? 'crud')));
        $plane = $this->resolveModulePlane($moduleRow, $mod);
        $fieldsRead = $moduleFields !== [] ? ApiFieldProjectionGuard::sanitizeReadableFieldList($moduleFields) : null;
        $fieldsWrite = $moduleFields !== []
            ? ApiFieldProjectionGuard::sanitizeWritableFieldList($moduleFields, false)
            : null;
        $ctx = [
            'tier'         => $tier,
            'mod'          => $mod,
            'plane'        => $plane,
            'fields_read'  => $fieldsRead,
            'fields_write' => $fieldsWrite,
        ];

        $methods = $this->generateBaseTypeMethods($type, $ctx);
        $methods = array_merge($methods, $this->generateCapabilityMethods($moduleRow, $type, $ctx));
        $methods = array_merge(
            $methods,
            $this->generateActionMethods($type, array_merge($globalActions, $moduleActions), $ctx)
        );

        return array_merge($methods, $this->generateCustomDeclarations($customDeclarations, $ctx));
    }

    /** @param array<string, mixed> $moduleRow */
    private function resolveModulePlane(array $moduleRow, string $mod): ApiPlane
    {
        $isControlOnly = !empty($moduleRow['is_control_plane_only'])
            || !empty($moduleRow['is_configuration'])
            || in_array($mod, self::CONTROL_PLANE_MODULES, true)
            || SqlModuleCatalogReader::isConfigurationModule($mod);

        return $isControlOnly ? ApiPlane::System : ApiPlane::User;
    }

    /**
     * @param array<string, mixed> $ctx
     * @return list<ApiMethodDefinition>
     */
    private function generateBaseTypeMethods(string $type, array $ctx): array
    {
        $mod = (string) $ctx['mod'];
        $base = '/api/v1/' . $ctx['plane']->value . '/engine/' . $mod;

        if ($type === 'dynamic') {
            return [
                $this->buildDef($ctx, "engine.{$mod}.view", 'GET', $base, 'view'),
            ];
        }

        $methods = [
            $this->buildDef($ctx, "module.{$mod}.list", 'GET', $base, 'view'),
            $this->buildDef($ctx, "engine.{$mod}.list_explicit", 'GET', "{$base}/list", 'view'),
            $this->buildDef($ctx, "module.{$mod}.read", 'GET', "{$base}/{id}", 'view'),
            $this->buildDef($ctx, "engine.{$mod}.fields", 'GET', "{$base}/fields", 'view'),
            $this->buildDef($ctx, "engine.{$mod}.schema", 'GET', "{$base}/schema", 'view'),
            $this->buildDef($ctx, "engine.{$mod}.export", 'POST', "{$base}/export", 'view'),
        ];

        if ($type === 'log') {
            return $methods;
        }

        return array_merge($methods, [
            $this->buildDef($ctx, "module.{$mod}.create", 'POST', $base, 'create'),
            $this->buildDef($ctx, "module.{$mod}.update", 'PUT', "{$base}/{id}", 'edit'),
            $this->buildDef($ctx, "module.{$mod}.state", 'PATCH', "{$base}/{id}/state", 'edit_state', 'edit_state'),
            $this->buildDef($ctx, "module.{$mod}.delete", 'DELETE', "{$base}/{id}", 'delete'),
            $this->buildDef($ctx, "engine.{$mod}.relation_options", 'GET', "{$base}/relation-options", 'view'),
            $this->buildDef($ctx, "engine.{$mod}.timeline", 'GET', "{$base}/{id}/timeline", 'view'),
            $this->buildDef($ctx, "engine.{$mod}.activity_stream", 'GET', "{$base}/{id}/activity-stream", 'view'),
            $this->buildDef(
                $ctx,
                "engine.{$mod}.mark_timeline_read",
                'POST',
                "{$base}/{id}/mark-timeline-read",
                'view'
            ),
            $this->buildDef($ctx, "engine.{$mod}.quick_note", 'POST', "{$base}/{id}/quick-note", 'edit'),
            $this->buildDef($ctx, "engine.{$mod}.duplicates", 'GET', "{$base}/{id}/duplicates", 'view'),
            $this->buildDef($ctx, "engine.{$mod}.merge", 'POST', "{$base}/{id}/merge", 'edit'),
            $this->buildDef($ctx, "engine.{$mod}.import.analyze", 'POST', "{$base}/import/analyze", 'create'),
            $this->buildDef($ctx, "engine.{$mod}.import.execute", 'POST', "{$base}/import/execute", 'create'),
        ], !$ctx['tier']->hasCapability('cms') ? [
            $this->buildDef(
                $ctx,
                "engine.{$mod}.record_views.blocks",
                'GET',
                "{$base}/record-views/{slug}/blocks",
                'view'
            ),
            $this->buildDef(
                $ctx,
                "engine.{$mod}.record_views.preferences.save",
                'PUT',
                "{$base}/record-views/{slug}/preferences",
                'view'
            ),
            $this->buildDef(
                $ctx,
                "engine.{$mod}.record_views.preferences.reset",
                'DELETE',
                "{$base}/record-views/{slug}/preferences",
                'view'
            ),
        ] : []);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $ctx
     * @return list<ApiMethodDefinition>
     */
    private function generateCapabilityMethods(array $row, string $type, array $ctx): array
    {
        $mod = (string) $ctx['mod'];
        $planeVal = $ctx['plane']->value;
        $base = "/api/v1/{$planeVal}/engine/{$mod}";
        $methods = [];

        $hasKanban = !empty($row['has_kanban']) || $this->hasNonEmptyJson($row['kanban_config_json'] ?? null);
        if ($hasKanban && $type === 'crud') {
            $methods[] = $this->buildDef($ctx, "engine.{$mod}.kanban", 'GET', "{$base}/kanban", 'view');
            $methods[] = $this->buildDef(
                $ctx,
                "engine.{$mod}.kanban_move",
                'PATCH',
                "{$base}/{id}/kanban-move",
                'edit'
            );
        }

        if (!empty($row['has_gantt'])) {
            $methods[] = $this->buildDef($ctx, "engine.{$mod}.gantt", 'GET', "{$base}/gantt", 'view');
            $methods[] = $this->buildDef($ctx, "engine.{$mod}.record_gantt", 'GET', "{$base}/{id}/gantt", 'view');
        }

        if (!empty($row['has_calendar']) || $this->hasNonEmptyJson($row['calendar_config_json'] ?? null)) {
            $methods[] = $this->buildDef(
                $ctx,
                "engine.{$mod}.calendar_events",
                'GET',
                "{$base}/calendar-events",
                'view'
            );
            $methods[] = $this->buildDef(
                $ctx,
                "engine.{$mod}.record_calendar_events",
                'GET',
                "{$base}/{id}/calendar-events",
                'view'
            );
        }

        if (!empty($row['has_nested_set'])) {
            $methods[] = $this->buildDef($ctx, "engine.{$mod}.hierarchy", 'GET', "{$base}/{id}/hierarchy", 'view');
        }

        if (!empty($row['has_grid'])) {
            $methods[] = $this->buildDef($ctx, "engine.{$mod}.grid", 'GET', "{$base}/grid", 'view');
            $methods[] = $this->buildDef(
                $ctx,
                "engine.{$mod}.widget_positions",
                'POST',
                "{$base}/widget/positions",
                'view'
            );
        }

        if (!empty($row['has_line_items']) && $type === 'crud') {
            $invBase = "/api/v1/{$planeVal}/line-items/{$mod}/{id}";
            $methods[] = $this->buildDef($ctx, "line_items.{$mod}.items", 'GET', "{$invBase}/items", 'view');
            $methods[] = $this->buildDef($ctx, "line_items.{$mod}.calculate", 'POST', "{$invBase}/calculate", 'edit');
            $methods[] = $this->buildDef($ctx, "line_items.{$mod}.save_items", 'POST', "{$invBase}/save-items", 'edit');
            $methods[] = $this->buildDef(
                $ctx,
                "line_items.{$mod}.delete_item",
                'DELETE',
                "{$invBase}/items/{itemId}",
                'edit'
            );
        }

        return $methods;
    }

    /**
     * @param list<array<string, mixed>> $actions
     * @param array<string, mixed>       $ctx
     * @return list<ApiMethodDefinition>
     */
    private function generateActionMethods(string $type, array $actions, array $ctx): array
    {
        if ($type === 'dynamic' || $actions === []) {
            return [];
        }

        $mod = (string) $ctx['mod'];
        $base = '/api/v1/' . $ctx['plane']->value . '/engine/' . $mod;
        $methods = [];
        $seen = [];

        foreach ($actions as $actionRow) {
            $actName = trim((string) ($actionRow['name'] ?? ''));
            $targetType = strtolower(trim((string) ($actionRow['target_type'] ?? 'single')));
            if ($actName === '' || $targetType === 'global' || isset($seen[$actName . ':' . $targetType])) {
                continue;
            }
            if ($type === 'log' && !in_array($actName, self::READ_ONLY_ACTION_NAMES, true)) {
                continue;
            }
            $seen[$actName . ':' . $targetType] = true;

            $pattern = $targetType === 'bulk'
                ? "{$base}/bulk-actions/{$actName}"
                : "{$base}/{id}/actions/{$actName}";
            $code = $targetType === 'bulk'
                ? "action.{$mod}.bulk.{$actName}"
                : "action.{$mod}.single.{$actName}";

            $methods[] = $this->buildDef($ctx, $code, 'POST', $pattern, 'action', $actName);
        }

        return $methods;
    }

    /**
     * @param list<array<string, mixed>> $declarations
     * @param array<string, mixed>       $ctx
     * @return list<ApiMethodDefinition>
     */
    private function generateCustomDeclarations(array $declarations, array $ctx): array
    {
        $methods = [];
        foreach ($declarations as $decl) {
            $code = trim((string) ($decl['code'] ?? ''));
            $verb = strtoupper(trim((string) ($decl['method'] ?? 'GET')));
            $path = trim((string) ($decl['path'] ?? ''));
            if ($code === '' || $path === '') {
                continue;
            }
            $plane = isset($decl['plane']) && is_string($decl['plane'])
                ? (ApiPlane::tryFromSegment($decl['plane']) ?? $ctx['plane'])
                : $ctx['plane'];
            $localCtx = $ctx;
            $localCtx['plane'] = $plane;
            $capType = is_string($decl['capability_type'] ?? null) ? $decl['capability_type'] : 'view';
            $capKey = is_string($decl['capability_key'] ?? null) ? $decl['capability_key'] : '';
            $methods[] = $this->buildDef($localCtx, $code, $verb, $path, $capType, $capKey);
        }

        return $methods;
    }

    /** @param array<string, mixed> $ctx */
    private function buildDef(
        array $ctx,
        string $code,
        string $verb,
        string $pattern,
        string $capabilityType,
        string $capabilityKey = '',
    ): ApiMethodDefinition {
        /** @var ApiPlane $plane */
        $plane = $ctx['plane'];
        /** @var AppTier $tier */
        $tier = $ctx['tier'];
        $mod = (string) $ctx['mod'];
        $isSystemPlane = $plane === ApiPlane::System;
        $sudoControlMutation = $isSystemPlane
            && $verb !== 'GET'
            && in_array($mod, ['system_api', 'system_profiles', 'system_access', 'server_instances'], true);

        return new ApiMethodDefinition(
            methodCode:          $code,
            httpMethod:          $verb,
            routePattern:        $pattern,
            moduleName:          $mod,
            requiredScope:       $isSystemPlane ? 'system' : '',
            accessLevel:         $isSystemPlane ? ApiAccessLevel::PanelOnly : ApiAccessLevel::Authenticated,
            allowedTiers:        [$tier],
            isModuleScoped:      true,
            isPanelOnly:         $isSystemPlane,
            category:            'Engine',
            apiPlane:            $plane,
            capabilityType:      $capabilityType,
            capabilityKey:       $capabilityKey,
            fieldsRead:          $ctx['fields_read'],
            fieldsWrite:         $ctx['fields_write'],
            requiresIdempotency: false,
            requiresStepUpSudo:  $sudoControlMutation,
        );
    }

    private function hasNonEmptyJson(mixed $raw): bool
    {
        if (!is_string($raw)) {
            return is_array($raw) && $raw !== [];
        }
        $trimmed = trim($raw);

        return $trimmed !== '' && $trimmed !== '{}' && $trimmed !== '[]' && $trimmed !== 'null';
    }
}
