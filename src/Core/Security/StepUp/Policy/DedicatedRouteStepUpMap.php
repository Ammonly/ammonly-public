<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\StepUp\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Deterministic mapping table for dedicated `/api/v1/*` and `/htmx/engine/*` state-changing routes.
 */
final readonly class DedicatedRouteStepUpMap
{
    /** @var array<string, string> */
    private const array PREFIX_CRUD_MODULES = [
        '/api/v1/access'                    => 'system_access',
        '/api/v1/access-definitions'        => 'system_access',
        '/api/v1/security/sharing-policies' => 'system_access',
        '/api/v1/system/sso-providers'      => 'sso_providers',
        '/api/v1/system/updates'            => 'system_updates',
        '/api/v1/discounts'                 => 'discounts',
        '/api/v1/tax/rates'                 => 'taxes',
        '/api/v1/tax/groups'                => 'taxes',
        '/api/v1/tax/rules'                 => 'taxes',
    ];

    /** @var list<string> */
    private const array ENGINE_RECORD_EDIT_TAILS = [
        'kanban-move', 'content-versions-restore', 'change-password', 'quick-note',
        'complete-and-followup', 'reschedule', 'lock', 'sla-pause', 'pending-timer',
    ];

    /** @return array{kind: 'crud', module: string, op: string}|null */
    public static function resolveEngineRecordSubTail(string $module, string $tail): ?array
    {
        $isSubEdit = in_array($tail, self::ENGINE_RECORD_EDIT_TAILS, true)
            || preg_match('#^checklist/(?:\d+/(?:toggle|note)|stage)$#', $tail) === 1
            || preg_match('#^relations/[a-z0-9_]+/(?:link|unlink/\d+)$#', $tail) === 1
            || preg_match('#^emails/(?:rescan|link|unlink/\d+)$#', $tail) === 1;

        return match (true) {
            $isSubEdit => ['kind' => 'crud', 'module' => $module, 'op' => 'edit'],
            $tail === 'split' || ($module === 'emails' && $tail === 'smart-create')
                => ['kind' => 'crud', 'module' => 'tickets', 'op' => 'create'],
            $module === 'tickets' && $tail === 'publish-kb'
                => ['kind' => 'crud', 'module' => 'knowledge_base', 'op' => 'create'],
            default => null,
        };
    }

    public static function isEngineSelfServiceOrPreviewPath(string $path): bool
    {
        $widgetPattern = '#^/api/v1/engine/(?:widgets(?:/.*)?|widget/cache/reset|grid-tabs(?:/\d+)?)$#i';
        if (
            preg_match('#^/(?:api/v1|htmx)/engine/(?:avatar/(?:generate|upload)|media/upload)$#i', $path) === 1
            || preg_match($widgetPattern, $path) === 1
        ) {
            return true;
        }

        return preg_match(
            '#^/(?:api/v1/|htmx/)?engine/[a-z0-9_-]+/'
            . '(?:check-password|\d+/check-password|export|import/analyze|export-modal|export-download'
            . '|import-upload|\d+/(?:favorite|pin|mark-timeline-read)|widget/(?:positions|reset|\d+/(?:params|reset))'
            . '|record-views/[a-z0-9_-]+/preferences'
            . '|filters/(?:save-from-columns|\d+/(?:columns|columns/reset|cards|cards/reset))'
            . '|quick-search|duplicates-preview|\d+/vote)$#i',
            $path
        ) === 1;
    }

    /** @return array{kind: 'crud', module: string, op: string}|null */
    public static function resolveDedicatedTarget(string $path, string $method): ?array
    {
        return self::resolveControlPlaneTarget($path, $method)
            ?? self::resolveSystemAndAutomationTarget($path, $method)
            ?? self::resolveBusinessDomainTarget($path, $method);
    }

    public static function resolveExemptionReason(string $path): ?string
    {
        return match (true) {
            self::isPublicOrAuthBootstrapPath($path)
                => StateChangingRouteStepUpClassifier::EXEMPT_PUBLIC_OR_AUTH,
            self::isSignedSystemSyncPath($path)
                => StateChangingRouteStepUpClassifier::EXEMPT_SIGNED_SYSTEM_SYNC,
            self::isReadOnlyPostOrPreviewPath($path)
                => StateChangingRouteStepUpClassifier::EXEMPT_READ_ONLY_POST,
            self::isSelfServiceActorStatePath($path)
                => StateChangingRouteStepUpClassifier::EXEMPT_SELF_SERVICE,
            default => null,
        };
    }

    /** @return array{kind: 'crud', module: string, op: string}|null */
    private static function resolveControlPlaneTarget(string $path, string $method): ?array
    {
        if ($path === '/api/v1/system/module-builder/suggest-field') {
            return null;
        }
        $clusterNodes = ['/api/v1/cluster/unpair', '/api/v1/cluster/indexing', '/api/v1/cluster/offline'];
        $isModuleBuilder = str_starts_with($path, '/api/v1/system/module-builder')
            || preg_match('#^/api/v1/modules/(?:\d+/line-item-fields|line-item-fields/\d+)$#', $path) === 1;
        $isModuleViewDefaults = preg_match(
            '#^/api/v1/system/modules/[a-z0-9_-]+/[a-z0-9_.-]+/(?:view-defaults|user-view-overrides)$#i', $path
        ) === 1;

        return match (true) {
            $path === '/api/v1/profiles' || str_starts_with($path, '/api/v1/profiles/') => [
                'kind' => 'crud', 'module' => 'system_profiles',
                'op'   => ($method === 'POST' && preg_match('#^/api/v1/profiles/\d+/#', $path) === 1)
                    ? 'edit' : self::crudOp($method),
            ],
            str_starts_with($path, '/api/v1/server/instances') || in_array($path, $clusterNodes, true) => [
                'kind' => 'crud', 'module' => 'server_instances',
                'op'   => ($method === 'DELETE' || $path === '/api/v1/cluster/unpair') ? 'delete' : 'edit',
            ],
            $isModuleViewDefaults => ['kind' => 'crud', 'module' => 'system_modules', 'op' => 'edit'],
            $isModuleBuilder => [
                'kind' => 'crud', 'module' => 'system_modules',
                'op'   => str_starts_with($path, '/api/v1/system/module-builder/update/')
                    ? 'edit' : self::crudOp($method),
            ],
            default => self::matchPrefixCrudModule($path, $method),
        };
    }

    /** @return array{kind: 'crud', module: string, op: string}|null */
    private static function matchPrefixCrudModule(string $path, string $method): ?array
    {
        $accessEdits = [
            '/api/v1/access/module-level',
            '/api/v1/access/bulk-module-level',
            '/api/v1/access/recompile',
        ];
        foreach (self::PREFIX_CRUD_MODULES as $prefix => $moduleName) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                $isEdit = $moduleName === 'system_access' && in_array($path, $accessEdits, true);

                return ['kind' => 'crud', 'module' => $moduleName, 'op' => $isEdit ? 'edit' : self::crudOp($method)];
            }
        }

        return null;
    }

    /** @return array{kind: 'crud', module: string, op: string}|null */
    private static function resolveSystemAndAutomationTarget(string $path, string $method): ?array
    {
        $isApiAccount = $path === '/api/v1/system/api-compiler/rebuild'
            || str_starts_with($path, '/api/v1/system/api-accounts');
        $isApiEdit = $path === '/api/v1/system/api-compiler/rebuild'
            || preg_match('#^/api/v1/system/api-accounts/\d+/(?:rotate-secret|rollback)$#', $path) === 1;

        return match (true) {
            preg_match('#^/api/v1/(?:system|cluster)/view-templates/(?:import|clone)$#', $path) === 1
                => ['kind' => 'crud', 'module' => 'system_view_templates', 'op' => 'create'],
            $isApiAccount
                => ['kind' => 'crud', 'module' => 'system_api', 'op' => $isApiEdit ? 'edit' : self::crudOp($method)],
            str_starts_with($path, '/api/v1/menu/') => [
                'kind' => 'crud', 'module' => 'system_menu',
                'op'   => StateChangingRouteStepUpClassifier::crudOpForChildResource(
                    $method, $path === '/api/v1/menu/items' && $method === 'POST'
                ),
            ],
            default => self::resolveSystemOpsAndAutomationSubTarget($path),
        };
    }

    /** @return array{kind: 'crud', module: string, op: string}|null */
    private static function resolveSystemOpsAndAutomationSubTarget(string $path): ?array
    {
        $isSettings = $path === '/api/v1/settings'
            || str_starts_with($path, '/api/v1/settings/')
            || str_starts_with($path, '/api/v1/debugging/tier/');
        $isLogsAuth = $path === '/api/v1/audit/prune'
            || $path === '/api/v1/system/telemetry/backfill-geoip'
            || str_starts_with($path, '/api/v1/security/lockouts/')
            || $path === '/api/v1/security/threat-feeds/cert-pl/import';
        $wfCreates = [
            '/api/v1/workflows/import', '/api/v1/workflows/wizard-save', '/api/v1/workflows/blueprints/apply',
        ];

        return match (true) {
            str_starts_with($path, '/api/v1/structure/')
                => ['kind' => 'crud', 'module' => 'system_structure', 'op' => 'edit'],
            $isSettings => ['kind' => 'crud', 'module' => 'settings_parameters', 'op' => 'edit'],
            $isLogsAuth => ['kind' => 'crud', 'module' => 'logs_auth',
                'op' => $path === '/api/v1/audit/prune' ? 'delete' : 'edit'],
            str_starts_with($path, '/api/v1/cron/')
                => ['kind' => 'crud', 'module' => 'automation_cron', 'op' => 'edit'],
            str_starts_with($path, '/api/v1/sync/')
                => ['kind' => 'crud', 'module' => 'system_modules', 'op' => 'edit'],
            str_starts_with($path, '/api/v1/workflows/') => ['kind' => 'crud', 'module' => 'automation_workflows',
                'op' => in_array($path, $wfCreates, true) ? 'create' : 'edit'],
            preg_match(
                '#^/api/v1/integrations/\d+/(?:ai-user|ai-schema|asr-config|asr-packs(?:/[a-zA-Z0-9._-]+)?)$#',
                $path
            ) === 1
                => ['kind' => 'crud', 'module' => 'integrations', 'op' => 'edit'],
            default => null,
        };
    }

    /** @return array{kind: 'crud', module: string, op: string}|null */
    private static function resolveBusinessDomainTarget(string $path, string $method): ?array
    {
        $isDocEdit = $path === '/api/v1/documents/folders/assign'
            || str_ends_with($path, '/rollback')
            || $method === 'PUT';

        return match (true) {
            str_starts_with($path, '/api/v1/documents/') => ['kind' => 'crud', 'module' => 'documents',
                'op' => StateChangingRouteStepUpClassifier::crudOpForChildResource($method, !$isDocEdit)],
            $path === '/api/v1/currencies' || str_starts_with($path, '/api/v1/currencies/') => [
                'kind' => 'crud', 'module' => 'currencies',
                'op'   => StateChangingRouteStepUpClassifier::crudOpForChildResource(
                    $method, $path === '/api/v1/currencies' && $method === 'POST'
                ),
            ],
            $path === '/api/v1/user/browser-extension/import-contacts'
                => ['kind' => 'crud', 'module' => 'contacts', 'op' => 'create'],
            default => self::resolveSalesCommerceTarget($path, $method)
                ?? self::resolveContentAndMailTarget($path, $method),
        };
    }

    /** @return array{kind: 'crud', module: string, op: string}|null */
    private static function resolveSalesCommerceTarget(string $path, string $method): ?array
    {
        [$im, $sm, $ivm, $lm] = [[], [], [], []];
        $inquiriesOp = $path === '/api/v1/inquiries' ? 'create' : 'edit';

        return match (true) {
            preg_match('#^/(?:api/v1|htmx)/logistics/conversions/([a-z0-9_-]+)/\d+(?:/([a-z0-9_-]+))?$#i', $path, $lm)
                === 1 => ['kind' => 'crud', 'module' => self::resolveLogisticsConversionModule($lm), 'op' => 'create'],
            $path === '/api/v1/logistics/purchase-orders/from-catalog'
                => ['kind' => 'crud', 'module' => 'purchase_orders', 'op' => 'create'],
            $path === '/api/v1/quotes/convert-to-order'
                => ['kind' => 'crud', 'module' => 'quotes', 'op' => 'edit'],
            $path === '/api/v1/inquiries' || preg_match('#^/api/v1/inquiries/\d+/convert-to-opportunity$#', $path) === 1
                => ['kind' => 'crud', 'module' => 'inquiries', 'op' => $inquiriesOp],
            $path === '/api/v1/carts' || preg_match('#^/api/v1/carts/\d+/convert/[a-z0-9_-]+$#i', $path) === 1
                => ['kind' => 'crud', 'module' => 'carts', 'op' => $path === '/api/v1/carts' ? 'create' : 'edit'],
            preg_match('#^/api/v1/(?:orders/\d+/generate-invoice|proforma-invoices/\d+/convert)$#', $path) === 1
                || preg_match('#^/api/v1/invoices/\d+/(status|corrections|ksef-submit)$#', $path, $im) === 1 => [
                    'kind'   => 'crud', 'module' => 'invoices',
                    'op'     => (str_ends_with($path, '/generate-invoice') || str_ends_with($path, '/convert')
                        || (($im[1] ?? '') === 'corrections')) ? 'create' : 'edit',
                ],
            preg_match('#^/api/v1/invoice-payments/\d+/allocate$#', $path) === 1
                => ['kind' => 'crud', 'module' => 'invoice_payments', 'op' => 'edit'],
            preg_match('#^/api/v1/cost-invoices/\d+/allocate-orders$#', $path) === 1
                => ['kind' => 'crud', 'module' => 'cost_invoices', 'op' => 'edit'],
            $path === '/api/v1/ksef/sync'
                => ['kind' => 'crud', 'module' => 'invoices', 'op' => 'edit'],
            $path === '/api/v1/ksef/qr-verify' || $path === '/api/v1/cost-invoices/import'
                => ['kind' => 'crud', 'module' => 'cost_invoices', 'op' => 'create'],
            preg_match('#^/api/v1/cost-invoices/\d+/create-supplier$#', $path) === 1
                => ['kind' => 'crud', 'module' => 'suppliers', 'op' => 'create'],
            preg_match('#^/api/v1/cms/orders/[^/]+$#', $path) === 1
                => ['kind' => 'crud', 'module' => 'orders', 'op' => $method === 'DELETE' ? 'delete' : 'edit'],
            preg_match('#^/api/v1/cms/(products|services)/\d+/translations/[a-z0-9_-]+$#i', $path, $sm) === 1
                => ['kind' => 'crud', 'module' => strtolower($sm[1]), 'op' => $method === 'DELETE' ? 'delete' : 'edit'],
            preg_match('#^/api/v1/line-items/([a-z0-9_]+)/\d+/(?:save-items|items/\d+)$#i', $path, $ivm) === 1
                => ['kind' => 'crud', 'module' => strtolower($ivm[1]), 'op' => 'edit'],
            default => null,
        };
    }

    /** @return array{kind: 'crud', module: string, op: string}|null */
    private static function resolveContentAndMailTarget(string $path, string $method): ?array
    {
        $cm = [];
        $km = [];
        $commentsPattern = '#^/api/v1/comments/(?:([a-z0-9_]+)/\d+|\d+(?:/toggle-pin|/toggle-verify)?)$#i';
        $mailPattern = '#^/api/v1/mail/(?:send|sync|enqueue'
            . '|webmail/(?:connect|mailboxes/\d+/(?:reauth|password|send)))$#';

        return match (true) {
            preg_match($commentsPattern, $path, $cm) === 1 => [
                'kind'   => 'crud',
                'module' => 'comments',
                'op'     => StateChangingRouteStepUpClassifier::crudOpForChildResource(
                    $method,
                    ($cm[1] ?? '') !== '' && $method === 'POST'
                ),
            ],
            preg_match($mailPattern, $path) === 1
                => ['kind' => 'crud', 'module' => 'webmail', 'op' => 'edit'],
            preg_match('#^/api/v1/pdf/templates/\d+/versions/\d+/rollback$#', $path) === 1
                => ['kind' => 'crud', 'module' => 'pdf_templates', 'op' => 'edit'],
            preg_match('#^/api/v1/([a-z0-9_]+)/\d+/status$#i', $path, $km) === 1
                => ['kind' => 'crud', 'module' => strtolower($km[1]), 'op' => 'edit'],
            default => null,
        };
    }

    private static function isPublicOrAuthBootstrapPath(string $path): bool
    {
        if (
            str_starts_with($path, '/api/v1/auth/')
            || str_starts_with($path, '/api/v1/cms/auth/')
            || in_array($path, [
                '/api/v1/security/sudo/verify', '/api/v1/security/sudo/drop', '/api/v1/cluster/handshake',
                '/api/v1/user/locale', '/api/v1/guest/ui/preferences',
                '/api/v1/logs/csp-violation', '/api/v1/logs/js-error',
            ], true)
        ) {
            return true;
        }

        return preg_match(
            '#^/api/v1/cms/(?:(?:guest/)?cart/(?:items|checkout)|tax/calculate|vat/verify-vies|contact'
            . '|products/\d+/(?:inquiry|chat/(?:start|message))|webhooks/payment'
            . '|newsletter/(?:subscribe|confirm|unsubscribe)|lead-inquiry/submit'
            . '|forms/[a-zA-Z0-9_-]{1,128}/submit)$#',
            $path
        ) === 1;
    }

    private static function isSignedSystemSyncPath(string $path): bool
    {
        return in_array($path, [
            '/api/v1/system/sync/inbox', '/api/v1/system/sync/ack',
            '/api/v1/system/sync/newsletter', '/api/v1/system/sync/commerce',
            '/api/v1/system/sync/view-defaults', '/api/v1/system/mail-servers/sync',
            '/api/v1/system/cache/purge', '/api/v1/system/vault/query', '/api/v1/system/vault/verify-grant',
            '/api/v1/system/asr/sync-pack',
        ], true);
    }

    private static function isReadOnlyPostOrPreviewPath(string $path): bool
    {
        $enginePreviewPattern = '#^/(?:api/v1/|htmx/)?engine/[a-z0-9_-]+/'
            . '(?:check-password|\d+/check-password|export|import/analyze'
            . '|export-modal|export-download|import-upload|quick-search|duplicates-preview)$#i';
        if (preg_match($enginePreviewPattern, $path) === 1) {
            return true;
        }

        return preg_match(
            '#^/api/v1/(?:system/module-builder/suggest-field|tax/(?:calculate|simulate)'
            . '|line-items/(?:calculate|[a-z0-9_]+/\d+/calculate)'
            . '|pdf/(?:compile-blocks|generate/[a-z0-9_]+/\d+|render/\d+/\d+)'
            . '|mail/(?:smtp|mailboxes|servers)/\d+/test-connection'
            . '|integrations/\d+/(?:test|ai-test))$#i',
            $path
        ) === 1;
    }

    private static function isSelfServiceActorStatePath(string $path): bool
    {
        if (self::isEngineSelfServiceOrPreviewPath($path)) {
            return true;
        }

        return preg_match(
            '#^/api/v1/(?:user/(?:preferences(?:/(?:\d+/reset|clear-my-cache|bulk-reset))?'
            . '|change-password|avatar|pinned-menu|notifications/(?:read|read-all)'
            . '|mfa/(?:enroll|confirm|revoke|default|recovery-codes/regenerate)'
            . '|webauthn/(?:register/(?:options|verify)|credentials/\d+)'
            . '|browser-extension/(?:pair|pairings/\d+|verify-handshake|authorize-purge|ai-enrich|vision-ocr))'
            . '|dav/devices(?:/\d+)?|search/settings|comments/mentions/(?:mark-all-read|\d+/mark-read)'
            . '|dashboard/(?:widgets/toggle|events/\d+/action)|(?:system/(?:tier-)?context|instance-context)/switch'
            . '|cms/account/(?:profile|tickets(?:/\d+/comments)?|wishlist(?:/merge|/\d+)?)'
            . '|ai/(?:threads/[^/]+|chat/messages|speech/transcribe|proposals/[^/]+/(?:confirm|reject))|mcp)$#i',
            $path
        ) === 1;
    }

    /** @param array<int, string> $lm */
    private static function resolveLogisticsConversionModule(array $lm): string
    {
        if (($lm[2] ?? '') !== '') {
            return strtolower($lm[2]);
        }
        return str_contains(strtolower($lm[1] ?? ''), 'cost') ? 'goods_receipts' : 'goods_issues';
    }

    private static function crudOp(string $method): string
    {
        if ($method === 'DELETE') {
            return 'delete';
        }

        return $method === 'POST' ? 'create' : 'edit';
    }
}
