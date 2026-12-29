<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Compiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiAccessLevel;
use App\Core\Api\Domain\Model\ApiMethodDefinition;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Generates protocol-level REST API methods across System, User, and Guest planes for a tier.
 *
 * Domain-specific guest/user endpoints (Shop cart/checkout/newsletter, Helpdesk CSAT,
 * CRM RSVP/KSeF) are emitted strictly when their backing modules are active on the tier.
 *
 * @package App\Core\Api\Application\Compiler
 */
final readonly class CorePlaneMethodGenerator
{
    /** @var list<array{0:string,1:string,2:string,3:string,4?:bool,5?:bool}> */
    private const array BASE_SYSTEM_SPECS = [
        ['system.health', 'GET', '/api/v1/system/health', 'core'],
        ['system.sync.outbox', 'GET', '/api/v1/system/sync/outbox', 'sync_monitor'],
        ['system.sync.inbox', 'POST', '/api/v1/system/sync/inbox', 'sync_monitor', true, false],
        ['system.sync.ack', 'POST', '/api/v1/system/sync/ack', 'sync_monitor'],
        ['system.mail_servers.sync', 'PUT', '/api/v1/system/mail-servers/sync', 'mail_servers'],
        ['system.api_compiler.rebuild', 'POST', '/api/v1/system/api-compiler/rebuild', 'system_api', false, true],
        ['system.api_accounts.list', 'GET', '/api/v1/system/api-accounts', 'system_api'],
        ['system.api_accounts.create', 'POST', '/api/v1/system/api-accounts', 'system_api', true, true],
        ['system.api_accounts.inspector', 'GET', '/api/v1/system/api-accounts/{id}/inspector', 'system_api'],
        ['system.api_accounts.openapi', 'GET', '/api/v1/system/api-accounts/{id}/openapi.json', 'system_api'],
        [
            'system.api_accounts.rotate_secret', 'POST',
            '/api/v1/system/api-accounts/{id}/rotate-secret', 'system_api', false, true,
        ],
        ['system.api_accounts.delete', 'DELETE', '/api/v1/system/api-accounts/{id}', 'system_api', false, true],
        ['system.profiles.list', 'GET', '/api/v1/system/profiles', 'system_profiles'],
        ['system.profiles.matrix', 'PUT', '/api/v1/system/profiles/{id}/matrix', 'system_profiles', false, true],
        ['system.access.list', 'GET', '/api/v1/system/access', 'system_access'],
        ['system.access.update', 'PUT', '/api/v1/system/access/{id}', 'system_access', false, true],
        ['system.settings.list', 'GET', '/api/v1/system/settings', 'settings_parameters'],
        ['system.settings.update', 'PUT', '/api/v1/system/settings/{key}', 'settings_parameters'],
        ['system.debugging.status', 'GET', '/api/v1/system/debugging/status', 'system_debugging'],
        ['system.debugging.toggle', 'POST', '/api/v1/system/debugging/toggle', 'system_debugging', false, true],
        ['system.lockouts.list', 'GET', '/api/v1/system/security/lockouts', 'account_lockouts'],
        ['system.lockouts.unlock', 'POST', '/api/v1/system/security/lockouts/{id}/unlock', 'account_lockouts'],
    ];

    /** @var list<array{0:string,1:string,2:string,3:string,4?:bool,5?:bool}> */
    private const array PANEL_SYSTEM_SPECS = [
        ['system.cluster.nodes', 'GET', '/api/v1/system/cluster/nodes', 'server_instances'],
        ['system.cluster.join', 'POST', '/api/v1/system/cluster/join', 'server_instances', true, true],
        ['system.sync.orchestrate', 'POST', '/api/v1/system/sync/orchestrate', 'sync_monitor'],
        ['system.module_builder.build', 'POST', '/api/v1/system/module-builder/build', 'system_modules', true, true],
        ['system.view_templates.import', 'POST', '/api/v1/system/view-templates/import', 'view_templates'],
    ];

    private const string SCOPE_SESSION_MFA = 'session:mfa';
    private const string SCOPE_ENGINE_READ = 'engine:read';
    private const string SCOPE_MEDIA_WRITE = 'media:write';
    private const string SCOPE_USER_READ = 'user:read';

    /** @var list<array{0:string,1:string,2:string,3:string,4:string,5:string,6?:bool}> */
    private const array BASE_USER_SPECS = [
        ['user.me.read', 'GET', '/api/v1/user/me', 'user', 'authenticated', self::SCOPE_USER_READ],
        ['user.preferences.update', 'PUT', '/api/v1/user/preferences', 'user', 'authenticated', 'user:write'],
        ['user.menu.read', 'GET', '/api/v1/user/menu', 'user', 'authenticated', self::SCOPE_USER_READ],
        [
            'user.notifications.list', 'GET', '/api/v1/user/notifications',
            'notifications', 'authenticated', 'notifications:read',
        ],
        [
            'user.notifications.read', 'POST', '/api/v1/user/notifications/read',
            'notifications', 'authenticated', 'notifications:write',
        ],
        [
            'user.notifications.read_all', 'POST', '/api/v1/user/notifications/read-all',
            'notifications', 'authenticated', 'notifications:write',
        ],
        [
            'user.tasks.list', 'GET', '/api/v1/user/tasks',
            'automation_queue', 'authenticated', self::SCOPE_USER_READ,
        ],
        ['user.auth.logout', 'POST', '/api/v1/user/auth/logout', 'auth', 'session_only', 'session:auth'],
        ['user.auth.sudo', 'POST', '/api/v1/user/auth/sudo', 'auth', 'session_only', 'session:sudo'],
        ['user.mfa.setup', 'POST', '/api/v1/user/mfa/setup', 'auth', 'session_only', self::SCOPE_SESSION_MFA],
        ['user.mfa.disable', 'POST', '/api/v1/user/mfa/disable', 'auth', 'session_only', self::SCOPE_SESSION_MFA, true],
        [
            'user.webauthn.register', 'POST', '/api/v1/user/webauthn/register',
            'auth', 'session_only', self::SCOPE_SESSION_MFA, true,
        ],
        ['user.js_errors.log', 'POST', '/api/v1/user/js-errors', 'logs', 'authenticated', 'logs:write'],
        [
            'user.engine.uitypes', 'GET', '/api/v1/user/engine/uitypes',
            'engine', 'authenticated', self::SCOPE_ENGINE_READ,
        ],
        [
            'user.engine.ownership.autocomplete', 'GET', '/api/v1/user/engine/ownership/autocomplete',
            'engine', 'authenticated', self::SCOPE_ENGINE_READ,
        ],
        [
            'user.engine.shared_emails.autocomplete', 'GET', '/api/v1/user/engine/shared-emails/autocomplete',
            'engine', 'authenticated', self::SCOPE_ENGINE_READ,
        ],
        [
            'user.engine.avatar.catalog', 'GET', '/api/v1/user/engine/avatar/catalog',
            'media', 'authenticated', 'media:read',
        ],
        [
            'user.engine.avatar.generate', 'POST', '/api/v1/user/engine/avatar/generate',
            'media', 'authenticated', self::SCOPE_MEDIA_WRITE,
        ],
        [
            'user.engine.avatar.upload', 'POST', '/api/v1/user/engine/avatar/upload',
            'media', 'authenticated', self::SCOPE_MEDIA_WRITE,
        ],
        [
            'user.engine.media.upload', 'POST', '/api/v1/user/engine/media/upload',
            'media', 'authenticated', self::SCOPE_MEDIA_WRITE,
        ],
    ];

    /** @var list<array{0:string,1:string,2:string}> */
    private const array BASE_GUEST_SPECS = [
        ['guest.health', 'GET', '/api/v1/guest/health'],
        ['guest.auth.login', 'POST', '/api/v1/guest/auth/login'],
        ['guest.auth.mfa_verify', 'POST', '/api/v1/guest/auth/mfa-verify'],
        ['guest.auth.webauthn.options', 'POST', '/api/v1/guest/auth/webauthn/options'],
        ['guest.auth.webauthn.verify', 'POST', '/api/v1/guest/auth/webauthn/verify'],
        ['guest.auth.sso.providers', 'GET', '/api/v1/guest/auth/sso/providers'],
        ['guest.auth.sso.callback', 'POST', '/api/v1/guest/auth/sso/callback'],
        ['guest.auth.password_reset.request', 'POST', '/api/v1/guest/auth/password-reset/request'],
        ['guest.auth.password_reset.confirm', 'POST', '/api/v1/guest/auth/password-reset/confirm'],
        ['guest.ui.bootstrap', 'GET', '/api/v1/guest/ui/bootstrap'],
        ['guest.ui.preferences', 'POST', '/api/v1/guest/ui/preferences'],
        ['guest.security.csp_report', 'POST', '/api/v1/guest/security/csp-report'],
    ];

    /**
     * @param list<string> $activeModules
     * @return list<ApiMethodDefinition>
     */
    public function generate(AppTier $tier, array $activeModules): array
    {
        $active = array_fill_keys($activeModules, true);

        return array_merge(
            $this->generateSystemPlane($tier),
            $this->generateUserPlane($tier, $active),
            $this->generateGuestPlane($tier, $active)
        );
    }

    /** @return list<ApiMethodDefinition> */
    private function generateSystemPlane(AppTier $tier): array
    {
        $specs = TierAccessPolicy::canManageSystemMetadata($tier)
            ? array_merge(self::BASE_SYSTEM_SPECS, self::PANEL_SYSTEM_SPECS)
            : self::BASE_SYSTEM_SPECS;

        $methods = [];
        foreach ($specs as $s) {
            $methods[] = new ApiMethodDefinition(
                methodCode:          $s[0],
                httpMethod:          $s[1],
                routePattern:        $s[2],
                moduleName:          $s[3],
                requiredScope:       'system',
                accessLevel:         ApiAccessLevel::PanelOnly,
                allowedTiers:        [$tier],
                isPanelOnly:         true,
                apiPlane:            ApiPlane::System,
                capabilityType:      'view',
                requiresIdempotency: $s[4] ?? false,
                requiresStepUpSudo:  $s[5] ?? false,
            );
        }

        return $methods;
    }

    /**
     * @param array<string, bool> $active
     * @return list<ApiMethodDefinition>
     */
    private function generateUserPlane(AppTier $tier, array $active): array
    {
        $methods = [];
        foreach (self::BASE_USER_SPECS as $s) {
            $methods[] = $this->usrFromSpec($tier, $s);
        }

        if (
            TierAccessPolicy::hasCapability($tier, 'commerce_catalog')
            && isset($active['invoices'])
        ) {
            $methods[] = new ApiMethodDefinition(
                methodCode:          'user.invoices.ksef.submit',
                httpMethod:          'POST',
                routePattern:        '/api/v1/user/invoices/{id}/ksef/submit',
                moduleName:          'invoices',
                requiredScope:       'invoices:write',
                accessLevel:         ApiAccessLevel::Authenticated,
                allowedTiers:        [$tier],
                apiPlane:            ApiPlane::User,
                capabilityType:      'action',
                capabilityKey:       'ksef_submit',
                requiresIdempotency: true,
            );
        }

        $isStorefront = TierAccessPolicy::hasCapability($tier, 'cms');
        $ordMod = $isStorefront ? $this->pickActive($active, 'cms_orders', 'orders') : null;
        if ($ordMod !== null) {
            $methods[] = $this->usr(
                'user.cms.account.orders',
                'GET',
                '/api/v1/user/cms/account/orders',
                $ordMod,
                $tier,
                'view'
            );
            $methods[] = $this->usr(
                'user.cms.account.order.detail',
                'GET',
                '/api/v1/user/cms/account/orders/{id}',
                $ordMod,
                $tier,
                'view'
            );
        }

        return $methods;
    }

    /**
     * @param array<string, bool> $active
     * @return list<ApiMethodDefinition>
     */
    private function generateGuestPlane(AppTier $tier, array $active): array
    {
        $methods = [];
        foreach (self::BASE_GUEST_SPECS as $s) {
            $methods[] = $this->gstCap($s[0], $s[1], $s[2], 'core', $tier, 'public');
        }

        $isStorefront = TierAccessPolicy::hasCapability($tier, 'cms');
        $isSupportTier = TierAccessPolicy::hasCapability($tier, 'support')
            || TierAccessPolicy::hasCapability($tier, 'company_isolation')
            || TierAccessPolicy::hasCapability($tier, 'workspace');
        $hasCsat = $isSupportTier && isset($active['tickets']);
        $hasRsvp = !$isStorefront
            && !TierAccessPolicy::canManageSystemMetadata($tier)
            && isset($active['calendar']);
        if ($hasCsat) {
            $methods[] = $this->gstCap(
                'guest.workspace.csat',
                'POST',
                '/api/v1/guest/workspace/csat/{token}',
                'tickets',
                $tier,
                'public'
            );
        }
        if ($hasRsvp) {
            $methods[] = $this->gstCap(
                'guest.workspace.calendar.rsvp',
                'POST',
                '/api/v1/guest/workspace/calendar/rsvp/{token}',
                'calendar',
                $tier,
                'public'
            );
        } elseif ($isStorefront) {
            $methods = array_merge($methods, $this->generateShopGuestMethods($tier, $active));
        }

        return $methods;
    }

    /**
     * @param array<string, bool> $active
     * @return list<ApiMethodDefinition>
     */
    private function generateShopGuestMethods(AppTier $tier, array $active): array
    {
        $groups = [
            [$this->pickActive($active, 'cms_products', 'products'), [
                ['guest.cms.catalog', 'GET', '/api/v1/guest/cms/catalog', 'public', false],
                ['guest.cms.product', 'GET', '/api/v1/guest/cms/products/{slug}', 'public', false],
                ['guest.cms.categories', 'GET', '/api/v1/guest/cms/categories', 'public', false],
            ]],
            [$this->pickActive($active, 'cms_pages', 'cms_pages'), [
                ['guest.cms.page', 'GET', '/api/v1/guest/cms/pages/{slug}', 'public', false],
                ['guest.cms.position', 'GET', '/api/v1/guest/cms/positions/{position}', 'public', false],
            ]],
            [$this->pickActive($active, 'cms_carts', 'carts'), [
                ['guest.cms.cart.read', 'GET', '/api/v1/guest/cms/cart', 'view', false],
                ['guest.cms.cart.item.add', 'POST', '/api/v1/guest/cms/cart/items', 'create', false],
                ['guest.cms.cart.item.update', 'PUT', '/api/v1/guest/cms/cart/items/{itemId}', 'edit', false],
                ['guest.cms.cart.item.remove', 'DELETE', '/api/v1/guest/cms/cart/items/{itemId}', 'delete', false],
            ]],
            [$this->pickActive($active, 'cms_orders', 'orders'), [
                ['guest.cms.checkout', 'POST', '/api/v1/guest/cms/checkout', 'create', true],
                ['guest.cms.order.track', 'GET', '/api/v1/guest/cms/orders/{orderNumber}', 'view', false],
                [
                    'guest.cms.webhook.payment', 'POST',
                    '/api/v1/guest/cms/webhooks/payment/{provider}', 'public', false,
                ],
            ]],
            [$this->pickActive($active, 'cms_forms', 'forms'), [
                ['guest.cms.newsletter.subscribe', 'POST', '/api/v1/guest/cms/newsletter/subscribe', 'public', false],
                ['guest.cms.newsletter.confirm', 'POST', '/api/v1/guest/cms/newsletter/confirm', 'public', false],
                [
                    'guest.cms.newsletter.unsubscribe', 'POST',
                    '/api/v1/guest/cms/newsletter/unsubscribe', 'public', false,
                ],
                ['guest.cms.leads.submit', 'POST', '/api/v1/guest/cms/lead-inquiry/submit', 'public', false],
                ['guest.cms.forms.submit', 'POST', '/api/v1/guest/cms/forms/{slug}/submit', 'public', false],
            ]],
        ];

        $methods = [];
        foreach ($groups as [$modName, $specs]) {
            if ($modName === null) {
                continue;
            }
            foreach ($specs as [$code, $verb, $path, $cap, $idemp]) {
                $methods[] = $this->gstCap($code, $verb, $path, $modName, $tier, $cap, $idemp);
            }
        }

        return $methods;
    }

    /** @param array<string, bool> $active */
    private function pickActive(array $active, string $primary, string $fallback): ?string
    {
        if (isset($active[$primary])) {
            return $primary;
        }

        return isset($active[$fallback]) ? $fallback : null;
    }

    /**
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6?: bool} $spec
     */
    private function usrFromSpec(AppTier $tier, array $spec): ApiMethodDefinition
    {
        return new ApiMethodDefinition(
            methodCode:         $spec[0],
            httpMethod:         $spec[1],
            routePattern:       $spec[2],
            moduleName:         $spec[3],
            requiredScope:      $spec[5],
            accessLevel:        ApiAccessLevel::Authenticated,
            allowedTiers:       [$tier],
            apiPlane:           ApiPlane::User,
            capabilityType:     $spec[4],
            requiresStepUpSudo: $spec[6] ?? false,
        );
    }

    private function usr(
        string $code, string $verb, string $pattern, string $module,
        AppTier $tier, string $capType, string $requiredScope = '',
    ): ApiMethodDefinition {
        return $this->usrFromSpec($tier, [$code, $verb, $pattern, $module, $capType, $requiredScope]);
    }

    private function gstCap(
        string $code, string $verb, string $pattern, string $module,
        AppTier $tier, string $capType, bool $idempotent = false,
    ): ApiMethodDefinition {
        return new ApiMethodDefinition(
            methodCode:          $code,
            httpMethod:          $verb,
            routePattern:        $pattern,
            moduleName:          $module,
            accessLevel:         ApiAccessLevel::Public,
            allowedTiers:        [$tier],
            apiPlane:            ApiPlane::Guest,
            capabilityType:      $capType,
            requiresIdempotency: $idempotent,
        );
    }
}
