<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Catalog;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\{ApiAccessLevel, ApiMethodDefinition, ApiPlane};
use App\Core\Tier\{Application\Policy\TierAccessPolicy, Domain\Model\AppTier};

/**
 * Registers 3-Plane (`system`, `user`, `guest`), Shop Storefront, Engine Sub-Resource,
 * Domain Action, CRON, Sudo, and OpenAPI contract endpoints into `ApiMethodCatalog`.
 */
final class BaselineThreePlaneMethodRegistrar
{
    private const string ROUTE_SHOP_ORDER_BY_NO = '/api/v1/shop/orders/{orderNumber}';
    private const string ROUTE_SHOP_PROD_TRANS_LANG = '/api/v1/shop/products/{id}/translations/{lang}';
    private const string ROUTE_SHOP_SERV_TRANS_LANG = '/api/v1/shop/services/{id}/translations/{lang}';
    private const string ROUTE_SYS_LANG_TRANS = '/api/v1/system/languages/{id}/translations';
    private const string ROUTE_SYS_LANG_TRANS_ID = '/api/v1/system/languages/{id}/translations/{translationId}';
    private const string ROUTE_MOD_INV_FIELDS_ID = '/api/v1/modules/inventory-fields/{id}';
    private const string ROUTE_UPDATES_INTEGRITY = '/api/v1/system/updates/verify-integrity';
    private const string ROUTE_UPDATES_INSPECT_URL = '/api/v1/system/updates/inspect-url';
    private const string ROUTE_HOTFIX_URL = '/api/v1/system/updates/hotfixes/inspect-url';
    private const string ROUTE_UPDATES_OFFLINE = '/api/v1/system/updates/offline';
    private const string ROUTE_UPDATES_OFFLINE_TOK = '/api/v1/system/updates/offline/preview-token';
    private const string ROUTE_ACC_ROTATE = '/api/v1/system/api-accounts/{id}/rotate-secret';
    private const string ROUTE_ACC_OPENAPI = '/api/v1/system/api-accounts/{id}/openapi.json';
    private const string ROUTE_CERT_PL = '/api/v1/security/threat-feeds/cert-pl/import';

    /**
     * @param list<AppTier> $allTiers
     */
    public static function register(ApiMethodCatalog $catalog, array $allTiers): void
    {
        self::registerSystemPlaneMethods($catalog, $allTiers);
        self::registerGuestAndShopMethods($catalog, $allTiers);
        self::registerEngineExtendedAndConfigMethods($catalog, $allTiers);
        self::registerUserAndPlatformMethods($catalog, $allTiers);
    }

    /** @param list<AppTier> $allTiers */
    private static function registerSystemPlaneMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $panel = [AppTier::from('panel')];
        $mailTiers = [AppTier::from('crm'), AppTier::from('helpdesk')];
        $sysSpecs = [
            ['system.plane.health', 'GET', '/api/v1/system/health', $allTiers, false, null],
            ['system.cache.purge', 'POST', '/api/v1/system/cache/purge', $allTiers, false, 'system'],
            ['system.sync.outbox', 'GET', '/api/v1/system/sync/outbox', $allTiers, false, 'system'],
            ['system.sync.inbox', 'POST', '/api/v1/system/sync/inbox', $allTiers, false, 'system'],
            ['system.sync.ack', 'POST', '/api/v1/system/sync/ack', $allTiers, false, 'system'],
            ['system.mail_servers.sync', 'PUT', '/api/v1/system/mail-servers/sync', $mailTiers, false, 'system'],
            ['system.api_compiler.rebuild', 'POST', '/api/v1/system/api-compiler/rebuild', $panel, true, null],
            ['system.api_accounts.list', 'GET', '/api/v1/system/api-accounts', $panel, true, null],
            ['system.api_accounts.create', 'POST', '/api/v1/system/api-accounts', $panel, true, null],
            ['system.api_accounts.delete', 'DELETE', '/api/v1/system/api-accounts/{id}', $panel, true, null],
            ['system.api_accounts.rotate', 'POST', self::ROUTE_ACC_ROTATE, $panel, true, null],
            ['system.api_accounts.inspector', 'GET', '/api/v1/system/api-accounts/{id}/inspector', $panel, true, null],
            ['system.api_accounts.openapi', 'GET', self::ROUTE_ACC_OPENAPI, $panel, true, null],
            ['system.api_accounts.options', 'GET', '/api/v1/system/api-accounts/options', $panel, true, null],
            ['system.api_accounts.versions', 'GET', '/api/v1/system/api-accounts/{id}/versions', $panel, true, null],
            ['system.api_accounts.rollback', 'POST', '/api/v1/system/api-accounts/{id}/rollback', $panel, true, null],
            ['system.api_accounts.logs', 'GET', '/api/v1/system/api-accounts/{id}/logs', $panel, true, null],
            ['system.context.root', 'GET', '/api/v1/system/context', $panel, true, null],
            ['system.context.list', 'GET', '/api/v1/system/context/list', $panel, true, null],
            ['system.context.switch', 'POST', '/api/v1/system/context/switch', $panel, true, null],
            ['system.builder.root', 'GET', '/api/v1/system/module-builder', $panel, true, null],
            ['system.builder.update_patch', 'PATCH', '/api/v1/system/module-builder/update/{id}', $panel, true, null],
            ['system.builder.suggest_get', 'GET', '/api/v1/system/module-builder/suggest-field', $panel, true, null],
            ['system.view_templates.import', 'POST', '/api/v1/system/view-templates/import', $panel, true, null],
            ['system.view_templates.clone', 'POST', '/api/v1/system/view-templates/clone', $panel, true, null],
            ['system.cluster.offline', 'POST', '/api/v1/cluster/offline', $allTiers, false, 'system'],
            ['system.cluster.vt_clone', 'POST', '/api/v1/cluster/view-templates/clone', $allTiers, false, 'system'],
            ['system.updates.overview', 'GET', '/api/v1/system/updates', $panel, true, null],
            ['system.updates.offline.status', 'GET', self::ROUTE_UPDATES_OFFLINE, $panel, true, null],
            ['system.updates.offline.toggle', 'PUT', self::ROUTE_UPDATES_OFFLINE, $panel, true, null],
            ['system.updates.offline.preview_token', 'POST', self::ROUTE_UPDATES_OFFLINE_TOK, $panel, true, null],
            ['system.updates.verify_integrity', 'POST', self::ROUTE_UPDATES_INTEGRITY, $panel, true, null],
            ['system.updates.history', 'GET', '/api/v1/system/updates/history', $panel, true, null],
            ['system.updates.history_detail', 'GET', '/api/v1/system/updates/history/{id}', $panel, true, null],
            ['system.updates.inspect', 'POST', '/api/v1/system/updates/inspect', $panel, true, null],
            ['system.updates.upload_chunk', 'POST', '/api/v1/system/updates/upload-chunk', $panel, true, null],
            ['system.updates.inspect_url', 'POST', self::ROUTE_UPDATES_INSPECT_URL, $panel, true, null],
            ['system.updates.apply', 'POST', '/api/v1/system/updates/apply', $panel, true, null],
            ['system.updates.finalize', 'POST', '/api/v1/system/updates/finalize', $panel, true, null],
            ['system.updates.discard_staged', 'DELETE', '/api/v1/system/updates/staged/{token}', $panel, true, null],
            ['system.updates.hotfixes.list', 'GET', '/api/v1/system/updates/hotfixes', $panel, true, null],
            ['system.updates.hotfixes.detail', 'GET', '/api/v1/system/updates/hotfixes/{id}', $panel, true, null],
            ['system.updates.hotfixes.inspect', 'POST', '/api/v1/system/updates/hotfixes/inspect', $panel, true, null],
            ['system.updates.hotfixes.inspect_url', 'POST', self::ROUTE_HOTFIX_URL, $panel, true, null],
            ['system.updates.hotfixes.apply', 'POST', '/api/v1/system/updates/hotfixes/apply', $panel, true, null],
            ['system.lang.trans.list', 'GET', self::ROUTE_SYS_LANG_TRANS, $panel, true, null],
            ['system.lang.trans.create', 'POST', self::ROUTE_SYS_LANG_TRANS, $panel, true, null],
            ['system.lang.trans.update', 'PUT', self::ROUTE_SYS_LANG_TRANS_ID, $panel, true, null],
            ['system.lang.trans.delete', 'DELETE', self::ROUTE_SYS_LANG_TRANS_ID, $panel, true, null],
            ['system.instance.root', 'GET', '/api/v1/instance', $panel, true, null],
            ['system.instance_ctx.list', 'GET', '/api/v1/instance-context/list', $panel, true, null],
            ['system.instance_ctx.switch', 'POST', '/api/v1/instance-context/switch', $panel, true, null],
            ['system.server_dns.list', 'GET', '/api/v1/server-dns', $panel, true, null],
            ['system.about.root', 'GET', '/api/v1/about', $panel, true, null],
            ['system.about.licenses', 'GET', '/api/v1/about/licenses', $panel, true, null],
            ['system.access.root', 'GET', '/api/v1/access', $panel, true, null],
            ['system.structure.root', 'GET', '/api/v1/structure', $panel, true, null],
            ['system.audit.security_events', 'GET', '/api/v1/audit/security-events', $panel, true, null],
            ['system.audit.integrity', 'GET', '/api/v1/audit/integrity', $panel, true, null],
            ['system.audit.prune_get', 'GET', '/api/v1/audit/prune', $panel, true, null],
            ['system.lockouts.list', 'GET', '/api/v1/security/lockouts', $panel, true, null],
            ['system.lockouts.unlock', 'POST', '/api/v1/security/lockouts/{id}/unlock', $panel, true, null],
            ['system.lockouts.bulk_unlock', 'POST', '/api/v1/security/lockouts/bulk-unlock', $panel, true, null],
            ['system.sharing_policies.list', 'GET', '/api/v1/security/sharing-policies', $panel, true, null],
            ['system.sharing_policies.save', 'POST', '/api/v1/security/sharing-policies', $panel, true, null],
            ['system.sharing_policies.bulk', 'POST', '/api/v1/security/sharing-policies/bulk', $panel, true, null],
            ['system.threat_feeds.cert_pl_import', 'POST', self::ROUTE_CERT_PL, $panel, true, null],
            ['system.admin.list', 'GET', '/api/v1/administrators', $panel, true, null],
            ['system.admin.auth_hist', 'GET', '/api/v1/administrators/{id}/auth-history', $panel, true, null],
            ['system.admin.login_loc', 'GET', '/api/v1/administrators/{id}/login-locations', $panel, true, null],
            ['system.admin.pwd_changes', 'GET', '/api/v1/administrators/{id}/password-changes', $panel, true, null],
            ['system.admin.pwd_resets', 'GET', '/api/v1/administrators/{id}/password-resets', $panel, true, null],
            ['system.debugging.list', 'GET', '/api/v1/debugging', $panel, true, null],
            ['system.profiles.action', 'POST', '/api/v1/profiles/{id}/{action}', $panel, true, null],
            ['system.sync.list', 'GET', '/api/v1/sync', $panel, true, null],
            ['system.telemetry.backfill_geoip', 'POST', '/api/v1/system/telemetry/backfill-geoip', $panel, true, null],
        ];
        foreach ($sysSpecs as [$code, $verb, $path, $tiers, $panelOnly, $scope]) {
            $catalog->register(new ApiMethodDefinition(
                methodCode:    $code,
                httpMethod:    $verb,
                routePattern:  $path,
                moduleName:    'System',
                requiredScope: $scope ?? '',
                accessLevel:   $panelOnly ? ApiAccessLevel::PanelOnly : ApiAccessLevel::Authenticated,
                allowedTiers:  $tiers,
                isPanelOnly:   $panelOnly,
                apiPlane:      ApiPlane::System,
            ));
        }
    }

    /** @param list<AppTier> $allTiers */
    private static function registerGuestAndShopMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $guestSpecs = [
            ['guest.plane.health', 'GET', '/api/v1/guest/health', $allTiers],
            ['guest.ui.bootstrap', 'GET', '/api/v1/guest/ui/bootstrap', $allTiers],
            ['guest.ui.preferences', 'POST', '/api/v1/guest/ui/preferences', $allTiers],
            ['guest.auth.forgot_password', 'POST', '/api/v1/auth/forgot-password', $allTiers],
            ['guest.auth.reset_password', 'POST', '/api/v1/auth/reset-password', $allTiers],
            ['guest.auth.sso_slo', 'GET', '/api/v1/auth/sso/{slug}/slo', $allTiers],
            ['guest.logs.csp_violation', 'POST', '/api/v1/logs/csp-violation', $allTiers],
        ];
        foreach ($guestSpecs as [$code, $verb, $path, $tiers]) {
            $catalog->register(new ApiMethodDefinition(
                $code, $verb, $path, 'Guest', accessLevel: ApiAccessLevel::Public,
                allowedTiers: $tiers, apiPlane: ApiPlane::Guest
            ));
        }

        $shopTiers = array_values(array_filter(
            $allTiers,
            static fn(AppTier $t): bool => TierAccessPolicy::hasCapability($t, 'storefront')
                || TierAccessPolicy::canManageSystemMetadata($t)
        ));
        $shopGuest = [
            ['shop.products.list', 'GET', '/api/v1/shop/products'],
            ['shop.products.slug', 'GET', '/api/v1/shop/products/{slug}'],
            ['shop.services.slug', 'GET', '/api/v1/shop/services/{slug}'],
            ['shop.categories.list', 'GET', '/api/v1/shop/categories'],
            ['shop.cart.items.get', 'GET', '/api/v1/shop/cart/items'],
            ['shop.cart.items.add', 'POST', '/api/v1/shop/cart/items'],
            ['shop.cart.checkout', 'POST', '/api/v1/shop/cart/checkout'],
            ['shop.guest.cart.items.get', 'GET', '/api/v1/shop/guest/cart/items'],
            ['shop.guest.cart.items.add', 'POST', '/api/v1/shop/guest/cart/items'],
            ['shop.guest.cart.checkout', 'POST', '/api/v1/shop/guest/cart/checkout'],
            ['shop.guest.orders.track', 'GET', '/api/v1/shop/guest/orders/{orderNumber}'],
            ['shop.pages.list', 'GET', '/api/v1/shop/pages'],
            ['shop.pages.slug', 'GET', '/api/v1/shop/pages/{slug}'],
            ['shop.tax.calculate', 'POST', '/api/v1/shop/tax/calculate'],
            ['shop.vat.verify_vies', 'POST', '/api/v1/shop/vat/verify-vies'],
            ['shop.auth.register', 'POST', '/api/v1/shop/auth/register'],
            ['shop.auth.login', 'POST', '/api/v1/shop/auth/login'],
            ['shop.auth.logout', 'POST', '/api/v1/shop/auth/logout'],
            ['shop.contact.submit', 'POST', '/api/v1/shop/contact'],
            ['shop.products.inquiry', 'POST', '/api/v1/shop/products/{id}/inquiry'],
            ['shop.products.chat.start', 'POST', '/api/v1/shop/products/{id}/chat/start'],
            ['shop.products.chat.msg', 'POST', '/api/v1/shop/products/{id}/chat/message'],
            ['shop.products.chat.list', 'GET', '/api/v1/shop/products/{id}/chat/messages'],
            ['shop.products.faq', 'GET', '/api/v1/shop/products/{id}/faq'],
            ['shop.webhooks.payment', 'POST', '/api/v1/shop/webhooks/payment'],
            ['shop.newsletter.subscribe', 'POST', '/api/v1/shop/newsletter/subscribe'],
            ['shop.newsletter.confirm', 'POST', '/api/v1/shop/newsletter/confirm'],
            ['shop.newsletter.unsubscribe', 'POST', '/api/v1/shop/newsletter/unsubscribe'],
        ];
        foreach ($shopGuest as [$code, $verb, $path]) {
            $catalog->register(new ApiMethodDefinition(
                $code, $verb, $path, 'Shop', accessLevel: ApiAccessLevel::Public,
                allowedTiers: $shopTiers, apiPlane: ApiPlane::Guest
            ));
        }

        foreach ([
            ['shop.account.profile.get', 'GET', '/api/v1/shop/account/profile'],
            ['shop.account.profile.put', 'PUT', '/api/v1/shop/account/profile'],
            ['shop.account.orders.list', 'GET', '/api/v1/shop/account/orders'],
            ['shop.account.orders.detail', 'GET', '/api/v1/shop/account/orders/{id}'],
            ['shop.account.orders.pdf', 'GET', '/api/v1/shop/account/orders/{id}/pdf'],
            ['shop.orders.track', 'GET', self::ROUTE_SHOP_ORDER_BY_NO],
            ['shop.orders.update', 'PUT', self::ROUTE_SHOP_ORDER_BY_NO],
            ['shop.orders.delete', 'DELETE', self::ROUTE_SHOP_ORDER_BY_NO],
            ['shop.account.tickets.list', 'GET', '/api/v1/shop/account/tickets'],
            ['shop.account.tickets.create', 'POST', '/api/v1/shop/account/tickets'],
            ['shop.account.tickets.detail', 'GET', '/api/v1/shop/account/tickets/{id}'],
            ['shop.account.tickets.comments.create', 'POST', '/api/v1/shop/account/tickets/{id}/comments'],
            ['shop.account.wishlist.list', 'GET', '/api/v1/shop/account/wishlist'],
            ['shop.account.wishlist.toggle', 'POST', '/api/v1/shop/account/wishlist'],
            ['shop.account.wishlist.merge', 'POST', '/api/v1/shop/account/wishlist/merge'],
            ['shop.account.wishlist.delete', 'DELETE', '/api/v1/shop/account/wishlist/{productId}'],
            ['shop.products.trans.list', 'GET', '/api/v1/shop/products/{id}/translations'],
            ['shop.products.trans.put', 'PUT', self::ROUTE_SHOP_PROD_TRANS_LANG],
            ['shop.products.trans.delete', 'DELETE', self::ROUTE_SHOP_PROD_TRANS_LANG],
            ['shop.services.trans.list', 'GET', '/api/v1/shop/services/{id}/translations'],
            ['shop.services.trans.put', 'PUT', self::ROUTE_SHOP_SERV_TRANS_LANG],
            ['shop.services.trans.delete', 'DELETE', self::ROUTE_SHOP_SERV_TRANS_LANG],
        ] as [$code, $verb, $path]) {
            $catalog->register(new ApiMethodDefinition(
                $code, $verb, $path, 'Shop', accessLevel: ApiAccessLevel::Authenticated,
                allowedTiers: $shopTiers, apiPlane: ApiPlane::User
            ));
        }
    }

    /** @param list<AppTier> $allTiers */
    private static function registerEngineExtendedAndConfigMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $scopedSpecs = [
            ['engine.record.state', 'PATCH', '/api/v1/engine/{module}/{id}/state'],
            ['engine.record.kanban_move', 'PATCH', '/api/v1/engine/{module}/{id}/kanban-move'],
            ['engine.record.activity_stream', 'GET', '/api/v1/engine/{module}/{id}/activity-stream'],
            ['engine.record.quick_note', 'POST', '/api/v1/engine/{module}/{id}/quick-note'],
            ['engine.record.duplicates', 'GET', '/api/v1/engine/{module}/{id}/duplicates'],
            ['engine.record.merge', 'POST', '/api/v1/engine/{module}/{id}/merge'],
            ['engine.record.domain_action', 'POST', '/api/v1/engine/{module}/{id}/actions/{action}'],
            ['engine.module.bulk_domain_action', 'POST', '/api/v1/engine/{module}/bulk-actions/{action}'],
            ['engine.module.bulk_actions_list', 'GET', '/api/v1/engine/{module}/bulk-actions'],
            ['engine.module.bulk_editable', 'GET', '/api/v1/engine/{module}/bulk-editable-fields'],
            ['engine.module.calendar_users', 'GET', '/api/v1/engine/{module}/calendar-users'],
            ['engine.module.save_column_filter', 'POST', '/api/v1/engine/{module}/filters/save-from-columns'],
            ['engine.record.calendar_events', 'GET', '/api/v1/engine/{module}/{id}/calendar-events'],
            ['engine.record.work_time', 'GET', '/api/v1/engine/{module}/{id}/work-time-records'],
        ];
        foreach ($scopedSpecs as [$code, $verb, $path]) {
            $catalog->register(new ApiMethodDefinition(
                $code, $verb, $path, 'Engine', accessLevel: ApiAccessLevel::Authenticated,
                allowedTiers: $allTiers, isModuleScoped: true
            ));
        }

        $unscopedEngine = [
            ['engine.uitypes.catalog', 'GET', '/api/v1/engine/uitypes'],
            ['engine.shared_emails.auto', 'GET', '/api/v1/engine/shared-emails/autocomplete'],
            ['engine.calendar.followup', 'POST', '/api/v1/engine/calendar/{id}/complete-and-followup'],
            ['engine.picklists.values.list', 'GET', '/api/v1/engine/system_picklists/{id}/values'],
            ['engine.picklists.values.create', 'POST', '/api/v1/engine/system_picklists/{id}/values'],
            ['engine.picklists.values.reorder', 'POST', '/api/v1/engine/system_picklists/{id}/values/reorder'],
            ['engine.picklists.values.update', 'PUT', '/api/v1/engine/system_picklists/{id}/values/{valId}'],
            ['engine.picklists.values.delete', 'DELETE', '/api/v1/engine/system_picklists/{id}/values/{valId}'],
            ['engine.languages.trans.list', 'GET', '/api/v1/engine/system_languages/{id}/translations'],
            ['engine.languages.trans.create', 'POST', '/api/v1/engine/system_languages/{id}/translations'],
            ['engine.languages.trans.update', 'PUT', '/api/v1/engine/system_languages/{id}/translations/{transId}'],
            ['engine.languages.trans.delete', 'DELETE', '/api/v1/engine/system_languages/{id}/translations/{transId}'],
            ['engine.tags.values.list', 'GET', '/api/v1/engine/system_tags/{id}/values'],
            ['engine.tags.values.create', 'POST', '/api/v1/engine/system_tags/{id}/values'],
            ['engine.tags.values.update', 'PUT', '/api/v1/engine/system_tags/{id}/values/{valId}'],
            ['engine.tags.values.delete', 'DELETE', '/api/v1/engine/system_tags/{id}/values/{valId}'],
            ['engine.tags.values.toggle', 'POST', '/api/v1/engine/system_tags/{id}/values/{valId}/toggle-block'],
            ['engine.tags.module.list', 'GET', '/api/v1/engine/tags/module/{moduleId}'],
            ['engine.tags.module.inline', 'POST', '/api/v1/engine/tags/module/{moduleId}/inline'],
            ['engine.grid_tabs.create', 'POST', '/api/v1/engine/grid-tabs'],
            ['engine.grid_tabs.update', 'PUT', '/api/v1/engine/grid-tabs/{id}'],
            ['engine.grid_tabs.delete', 'DELETE', '/api/v1/engine/grid-tabs/{id}'],
            ['engine.widgets.move_tab', 'PATCH', '/api/v1/engine/widgets/{id}/tab'],
        ];
        foreach ($unscopedEngine as [$code, $verb, $path]) {
            $catalog->register(new ApiMethodDefinition(
                $code, $verb, $path, 'Engine', accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
            ));
        }
    }

    /** @param list<AppTier> $allTiers */
    private static function registerUserAndPlatformMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $userSpecs = [
            ['commerce.inquiries.list', 'GET', '/api/v1/inquiries'],
            ['commerce.inquiries.create', 'POST', '/api/v1/inquiries'],
            ['commerce.carts.list', 'GET', '/api/v1/carts'],
            ['commerce.carts.create', 'POST', '/api/v1/carts'],
            ['commerce.quotes.root', 'GET', '/api/v1/quotes'],
            ['commerce.inventory.root', 'GET', '/api/v1/inventory'],
            ['commerce.tax.root', 'GET', '/api/v1/tax'],
            ['engine.record.status_alias', 'POST', '/api/v1/{module}/{id}/status'],
            ['pdf.generate.record', 'POST', '/api/v1/pdf/generate/{module}/{id}'],
            ['pdf.render.record', 'POST', '/api/v1/pdf/render/{templateId}/{recordId}'],
            ['pdf.templates.ver_rollback', 'POST', '/api/v1/pdf/templates/{id}/versions/{versionId}/rollback'],
            ['documents.root.list', 'GET', '/api/v1/documents'],
            ['documents.upload.single', 'POST', '/api/v1/documents/upload'],
            ['documents.versions.list', 'GET', '/api/v1/documents/{id}/versions'],
            ['documents.versions.create', 'POST', '/api/v1/documents/{id}/versions'],
            ['documents.versions.rollback', 'POST', '/api/v1/documents/{id}/versions/{versionId}/rollback'],
            ['inventory.mod.calculate', 'POST', '/api/v1/inventory/{module}/{id}/calculate'],
            ['inventory.mod.items.list', 'GET', '/api/v1/inventory/{module}/{id}/items'],
            ['inventory.mod.items.delete', 'DELETE', '/api/v1/inventory/{module}/{id}/items/{itemId}'],
            ['inventory.mod.items.save', 'POST', '/api/v1/inventory/{module}/{id}/save-items'],
            ['modules.inv_fields.list', 'GET', '/api/v1/modules/{id}/inventory-fields'],
            ['modules.inv_fields.create', 'POST', '/api/v1/modules/{id}/inventory-fields'],
            ['modules.inv_fields.put', 'PUT', self::ROUTE_MOD_INV_FIELDS_ID],
            ['modules.inv_fields.patch', 'PATCH', self::ROUTE_MOD_INV_FIELDS_ID],
            ['modules.inv_fields.delete', 'DELETE', self::ROUTE_MOD_INV_FIELDS_ID],
            ['dashboard.widgets.list', 'GET', '/api/v1/dashboard/widgets'],
            ['projects.gantt.read', 'GET', '/api/v1/projects/gantt'],
            ['projects.record.gantt', 'GET', '/api/v1/projects/{id}/gantt'],
            ['project_stages.record.gantt', 'GET', '/api/v1/project-stages/{id}/gantt'],
            ['mail.mailboxes.test_conn', 'POST', '/api/v1/mail/mailboxes/{id}/test-connection'],
            ['mail.servers.test_conn', 'POST', '/api/v1/mail/servers/{id}/test-connection'],
            ['mail.webmail.folders', 'GET', '/api/v1/mail/webmail/mailboxes/{id}/folders'],
            ['mail.webmail.messages', 'GET', '/api/v1/mail/webmail/mailboxes/{id}/messages'],
            ['mail.webmail.message_uid', 'GET', '/api/v1/mail/webmail/mailboxes/{id}/messages/{uid}'],
            ['mail.webmail.message_part', 'GET', '/api/v1/mail/webmail/mailboxes/{id}/messages/{uid}/parts/{partId}'],
            ['mail.webmail.reauth', 'POST', '/api/v1/mail/webmail/mailboxes/{id}/reauth'],
            ['mail.webmail.send', 'POST', '/api/v1/mail/webmail/mailboxes/{id}/send'],
            ['cron.root.list', 'GET', '/api/v1/cron'],
            ['cron.tasks.list', 'GET', '/api/v1/cron/tasks'],
            ['cron.lock.job', 'POST', '/api/v1/cron/lock/{id}'],
            ['cron.unlock.job', 'POST', '/api/v1/cron/unlock/{id}'],
            ['cron.unlock_timeout.job', 'POST', '/api/v1/cron/unlock-timeout/{id}'],
            ['cron.log.write', 'POST', '/api/v1/cron/log'],
            ['cron.cleanup.logs', 'POST', '/api/v1/cron/tasks/cleanup-logs'],
            ['cron.cleanup.sessions', 'POST', '/api/v1/cron/tasks/cleanup-sessions'],
            ['cron.cleanup.logs_short', 'POST', '/api/v1/cron/cleanup-logs'],
            ['cron.cleanup.sessions_short', 'POST', '/api/v1/cron/cleanup-sessions'],
            ['i18n.languages.list', 'GET', '/api/v1/languages'],
            ['i18n.translations.cat', 'GET', '/api/v1/translations/{category}'],
            ['layout.root.list', 'GET', '/api/v1/layout'],
            ['layout.positions.code', 'GET', '/api/v1/layout/positions/{code}'],
            ['logs.frontend.list', 'GET', '/api/v1/logs/frontend'],
            ['logs.frontend.clear', 'POST', '/api/v1/logs/frontend/clear'],
            ['logs.js_error.write', 'POST', '/api/v1/logs/js-error'],
            ['mail.webmail.check_new', 'GET', '/api/v1/mail/webmail/check-new'],
            ['mail.webmail.attach_zip', 'GET', '/api/v1/mail/webmail/mailboxes/{id}/messages/{uid}/attachments-zip'],
            ['meta.bundle', 'GET', '/api/v1/meta/bundle'],
            ['meta.metadata_bundle', 'GET', '/api/v1/meta/metadata-bundle'],
            ['meta.modules', 'GET', '/api/v1/meta/modules'],
            ['user.avatar.get', 'GET', '/api/v1/user/avatar'],
            ['user.change_password.get', 'GET', '/api/v1/user/change-password'],
            ['user.mfa.default.get', 'GET', '/api/v1/user/mfa/default'],
            ['user.pinned_menu.get', 'GET', '/api/v1/user/pinned-menu'],
            ['user.sessions.list', 'GET', '/api/v1/user/sessions'],
            ['user.sessions.revoke_others', 'POST', '/api/v1/user/sessions/revoke-others'],
            ['user.sessions.delete', 'DELETE', '/api/v1/user/sessions/{id}'],
            ['workflows.status', 'GET', '/api/v1/workflows/{id}/status'],
            ['workflows.mode', 'PATCH', '/api/v1/workflows/{id}/mode'],
            ['workflows.run', 'POST', '/api/v1/workflows/{id}/run'],
            ['workflows.abort', 'POST', '/api/v1/workflows/{id}/abort'],
            ['ai.assistants.list', 'GET', '/api/v1/ai/assistants'],
            ['ai.threads.list', 'GET', '/api/v1/ai/threads'],
            ['ai.threads.read', 'GET', '/api/v1/ai/threads/{uuid}'],
            ['ai.threads.delete', 'DELETE', '/api/v1/ai/threads/{uuid}'],
            ['ai.chat.messages', 'POST', '/api/v1/ai/chat/messages'],
            ['ai.speech.transcribe', 'POST', '/api/v1/ai/speech/transcribe'],
            ['ai.proposals.confirm', 'POST', '/api/v1/ai/proposals/{token}/confirm'],
            ['ai.proposals.reject', 'POST', '/api/v1/ai/proposals/{token}/reject'],
            ['mcp.manifest', 'GET', '/api/v1/mcp/manifest'],
            ['mcp.rpc', 'POST', '/api/v1/mcp'],
            ['integrations.connection.test', 'POST', '/api/v1/integrations/{id}/test'],
            ['ai.integrations.test', 'POST', '/api/v1/integrations/{id}/ai-test'],
            ['ai.integrations.models', 'GET', '/api/v1/integrations/{id}/ai-models'],
            ['ai.integrations.user', 'POST', '/api/v1/integrations/{id}/ai-user'],
            ['ai.integrations.schema_get', 'GET', '/api/v1/integrations/{id}/ai-schema'],
            ['ai.integrations.schema_put', 'PUT', '/api/v1/integrations/{id}/ai-schema'],
            ['ai.logs.payload', 'GET', '/api/v1/logs/ai-chat/{id}/payload'],
        ];
        foreach ($userSpecs as [$code, $verb, $path]) {
            $catalog->register(new ApiMethodDefinition(
                $code, $verb, $path, 'Core', accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
            ));
        }
    }
}
