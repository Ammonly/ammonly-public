<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Catalog;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiAccessLevel;
use App\Core\Api\Domain\Model\ApiMethodDefinition;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Baseline API Method Registrar for SSO (OIDC 1.0 + SAML 2.0), FIDO2/WebAuthn Passkeys,
 * MFA recovery regeneration, and Storefront Shop MFA endpoints.
 */
final class BaselineSsoAndWebAuthnMethodRegistrar
{
    private const string PATH_SSO_ID = '/api/v1/system/sso-providers/{id}';

    /**
     * @param list<AppTier> $allTiers
     */
    public static function register(ApiMethodCatalog $catalog, array $allTiers): void
    {
        self::registerPublicSsoAndWebAuthnMethods($catalog, $allTiers);
        self::registerAuthenticatedUserMfaAndWebAuthnMethods($catalog, $allTiers);
        self::registerPanelSsoAdministrationMethods($catalog);
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerPublicSsoAndWebAuthnMethods(ApiMethodCatalog $catalog, array $allTiers): void
    {
        $catalog->register(new ApiMethodDefinition(
            'auth.sso.providers', 'GET', '/api/v1/auth/sso/providers', 'User',
            accessLevel: ApiAccessLevel::Public, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'auth.sso.initiate', 'POST', '/api/v1/auth/sso/{slug}/initiate', 'User',
            accessLevel: ApiAccessLevel::Public, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'auth.sso.exchange', 'POST', '/api/v1/auth/sso/{slug}/exchange', 'User',
            accessLevel: ApiAccessLevel::Public, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'auth.sso.acs', 'POST', '/api/v1/auth/sso/{slug}/acs', 'User',
            accessLevel: ApiAccessLevel::Public, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'auth.sso.metadata', 'GET', '/api/v1/auth/sso/{slug}/metadata.xml', 'User',
            accessLevel: ApiAccessLevel::Public, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'auth.sso.backchannel_logout', 'POST', '/api/v1/auth/sso/{slug}/backchannel-logout', 'User',
            accessLevel: ApiAccessLevel::Public, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'auth.sso.slo', 'POST', '/api/v1/auth/sso/{slug}/slo', 'User',
            accessLevel: ApiAccessLevel::Public, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'auth.webauthn.options', 'POST', '/api/v1/auth/webauthn/options', 'User',
            accessLevel: ApiAccessLevel::Public, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'auth.webauthn.verify', 'POST', '/api/v1/auth/webauthn/verify', 'User',
            accessLevel: ApiAccessLevel::Public, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'shop.auth.mfa_verify', 'POST', '/api/v1/shop/auth/mfa-verify', 'Shop',
            accessLevel: ApiAccessLevel::Public, allowedTiers: [AppTier::from('shop')]
        ));
    }

    /**
     * @param list<AppTier> $allTiers
     */
    private static function registerAuthenticatedUserMfaAndWebAuthnMethods(
        ApiMethodCatalog $catalog,
        array $allTiers
    ): void {
        $catalog->register(new ApiMethodDefinition(
            'user.mfa.recovery_codes.regenerate', 'POST', '/api/v1/user/mfa/recovery-codes/regenerate', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.webauthn.credentials.list', 'GET', '/api/v1/user/webauthn/credentials', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.webauthn.register.options', 'POST', '/api/v1/user/webauthn/register/options', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.webauthn.register.verify', 'POST', '/api/v1/user/webauthn/register/verify', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'user.webauthn.credentials.revoke', 'DELETE', '/api/v1/user/webauthn/credentials/{id}', 'User',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'security.sudo.verify', 'POST', '/api/v1/security/sudo/verify', 'Security',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'security.sudo.status', 'GET', '/api/v1/security/sudo/status', 'Security',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
        $catalog->register(new ApiMethodDefinition(
            'security.sudo.drop', 'POST', '/api/v1/security/sudo/drop', 'Security',
            accessLevel: ApiAccessLevel::Authenticated, allowedTiers: $allTiers
        ));
    }

    private static function registerPanelSsoAdministrationMethods(ApiMethodCatalog $catalog): void
    {
        $panelOnly = [AppTier::from('panel')];

        $catalog->register(new ApiMethodDefinition(
            'system.sso_providers.list', 'GET', '/api/v1/system/sso-providers', 'Security',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.sso_providers.create', 'POST', '/api/v1/system/sso-providers', 'Security',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.sso_providers.detail', 'GET', self::PATH_SSO_ID, 'Security',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.sso_providers.update', 'PUT', self::PATH_SSO_ID, 'Security',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.sso_providers.delete', 'DELETE', self::PATH_SSO_ID, 'Security',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'system.sso_providers.test', 'POST', '/api/v1/system/sso-providers/{id}/test', 'Security',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'security.sharing_policies.matrix', 'GET', '/api/v1/security/sharing-policies', 'Security',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'security.sharing_policies.update', 'POST', '/api/v1/security/sharing-policies', 'Security',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
        $catalog->register(new ApiMethodDefinition(
            'security.sharing_policies.bulk', 'POST', '/api/v1/security/sharing-policies/bulk', 'Security',
            accessLevel: ApiAccessLevel::PanelOnly, allowedTiers: $panelOnly, isPanelOnly: true
        ));
    }
}
