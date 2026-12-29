<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Catalog;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiAccessLevel;
use App\Core\Api\Domain\Model\ApiMethodDefinition;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Baseline Core API Method Registrar.
 *
 * Registers authentication, user preferences, DAV, MFA, menu, search, and system metadata endpoints.
 *
 * @package App\Core\Api\Application\Catalog
 */
final class BaselineCoreMethodRegistrar
{
    /**
     * @param list<AppTier> $allTiers
     */
    public static function register(ApiMethodCatalog $catalog, array $allTiers): void
    {
        self::registerAuthMethods($catalog, $allTiers);
        self::registerUserPreferenceMethods($catalog, $allTiers);
        self::registerDavAndMfaMethods($catalog, $allTiers);
        self::registerMenuAndSystemMethods($catalog, $allTiers);
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerAuthMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $catalog->register(new ApiMethodDefinition(
            'auth.login', 'POST', '/api/v1/auth/login', 'User',
            accessLevel: ApiAccessLevel::Public, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'auth.logout', 'POST', '/api/v1/auth/logout', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'auth.mfa_verify', 'POST', '/api/v1/auth/mfa-verify', 'User',
            accessLevel: ApiAccessLevel::Public, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'auth.me', 'GET', '/api/v1/auth/me', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'auth.session_status', 'GET', '/api/v1/auth/session-status', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'auth.session_keepalive', 'POST', '/api/v1/auth/session-keepalive', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.profile', 'GET', '/api/v1/user/profile', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.locale', 'POST', '/api/v1/user/locale', 'User',
            accessLevel: ApiAccessLevel::Public, allowedTiers: $allTiers
        ));
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerUserPreferenceMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $catalog->register(new ApiMethodDefinition(
            'user.preferences', 'GET', '/api/v1/user/preferences', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.preferences.update', 'POST', '/api/v1/user/preferences', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.preferences.reset', 'POST', '/api/v1/user/preferences/{id}/reset', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.preferences.detail', 'GET', '/api/v1/user/preferences/{key}', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.preferences.clear_cache', 'POST', '/api/v1/user/preferences/clear-my-cache', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.preferences.bulk_reset', 'POST', '/api/v1/user/preferences/bulk-reset', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.change_password', 'POST', '/api/v1/user/change-password', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.avatar', 'POST', '/api/v1/user/avatar', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.pinned_menu', 'POST', '/api/v1/user/pinned-menu', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.tasks.list', 'GET', '/api/v1/user/tasks', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.notifications.list', 'GET', '/api/v1/user/notifications', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.notifications.read', 'POST', '/api/v1/user/notifications/read', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.notifications.read_all', 'POST', '/api/v1/user/notifications/read-all', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerDavAndMfaMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $catalog->register(new ApiMethodDefinition(
            'user.dav.devices.list', 'GET', '/api/v1/dav/devices', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.dav.devices.create', 'POST', '/api/v1/dav/devices', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.dav.devices.delete', 'DELETE', '/api/v1/dav/devices/{id}', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.mfa.devices', 'GET', '/api/v1/user/mfa/devices', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.mfa.enroll', 'POST', '/api/v1/user/mfa/enroll', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.mfa.confirm', 'POST', '/api/v1/user/mfa/confirm', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.mfa.revoke', 'POST', '/api/v1/user/mfa/revoke', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.mfa.default', 'POST', '/api/v1/user/mfa/default', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));

        $bextTiers = array_values(array_filter(
            AppTier::cases(),
            static fn(AppTier $t): bool => !\App\Core\Tier\Application\Policy\TierAccessPolicy::canManageSystemMetadata(
                $t
            ) && !\App\Core\Tier\Application\Policy\TierAccessPolicy::hasCapability($t, 'cms')
        ));
        foreach ([
            ['user.bext.status', 'GET', '/api/v1/user/browser-extension/status'],
            ['user.bext.pair', 'POST', '/api/v1/user/browser-extension/pair'],
            ['user.bext.xpi', 'GET', '/api/v1/user/browser-extension/xpi'],
            ['user.bext.download', 'GET', '/api/v1/user/browser-extension/download/{token}'],
            ['user.bext.revoke', 'DELETE', '/api/v1/user/browser-extension/pairings/{id}'],
            ['user.bext.handshake', 'POST', '/api/v1/user/browser-extension/verify-handshake'],
            ['user.bext.import', 'POST', '/api/v1/user/browser-extension/import-contacts'],
            ['user.bext.purge', 'POST', '/api/v1/user/browser-extension/authorize-purge'],
            ['user.bext.ai_enrich', 'POST', '/api/v1/user/browser-extension/ai-enrich'],
            ['user.bext.vision_ocr', 'POST', '/api/v1/user/browser-extension/vision-ocr'],
        ] as [$code, $verb, $route]) {
            $catalog->register(new ApiMethodDefinition(
                $code, $verb, $route, 'User',
                accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $bextTiers
            ));
        }
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerMenuAndSystemMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $panelOnly = [AppTier::from('panel')];

        $catalog->register(new ApiMethodDefinition(
            'system.menu.tree', 'GET', '/api/v1/menu/tree', 'Menu',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.menu.manage_tree', 'GET', '/api/v1/menu/manage-tree', 'Menu',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.menu.items.create', 'POST', '/api/v1/menu/items', 'Menu',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.menu.items.update', 'PUT', '/api/v1/menu/items/{id}', 'Menu',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.menu.items.delete', 'DELETE', '/api/v1/menu/items/{id}', 'Menu',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.menu.reorder', 'POST', '/api/v1/menu/reorder', 'Menu',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.menu.items.move', 'POST', '/api/v1/menu/items/{id}/move', 'Menu',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.about.requirements', 'GET', '/api/v1/about/requirements', 'System',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'search.query', 'GET', '/api/v1/search', 'Search',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'search.settings.read', 'GET', '/api/v1/search/settings', 'Search',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'search.settings.save', 'POST', '/api/v1/search/settings', 'Search',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
    }
}
