<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;

/**
 * Immutable domain configuration aggregate for an OIDC or SAML 2.0 Identity Provider.
 */
final readonly class SsoProviderConfig
{
    /**
     * @param list<string> $scopes
     * @param array<string, string> $attributeMapping
     * @param array<string, array{profile_id?: int, access_id?: int, structure_id?: int}> $groupProfileMapping
     * @param list<string> $allowedDomains
     */
    public function __construct(
        public int $id,
        public int $tierId,
        public string $slug,
        public SsoProtocol $protocol,
        public string $displayName,
        public string $iconClass = 'bi bi-shield-lock',
        public ?string $issuerUrl = null,
        public ?string $discoveryUrl = null,
        public ?string $authorizationEndpoint = null,
        public ?string $tokenEndpoint = null,
        public ?string $userinfoEndpoint = null,
        public ?string $endSessionEndpoint = null,
        public ?string $jwksUri = null,
        public ?string $jwksCacheJson = null,
        public ?string $clientId = null,
        public ?string $clientSecret = null,
        public ?string $samlEntityId = null,
        public ?string $samlSsoUrl = null,
        public ?string $samlSloUrl = null,
        public ?string $samlX509Cert = null,
        public ?string $spEntityId = null,
        public ?string $spX509Cert = null,
        public ?string $spSigningKey = null,
        public array $scopes = ['openid', 'profile', 'email'],
        public array $attributeMapping = [],
        public array $groupProfileMapping = [],
        public array $allowedDomains = [],
        public bool $jitEnabled = false,
        public SsoLinkPolicy $linkPolicy = SsoLinkPolicy::VerifiedEmail,
        public SsoMfaPolicy $mfaPolicy = SsoMfaPolicy::Adaptive,
        public ?int $defaultProfileId = null,
        public ?int $defaultAccessId = null,
        public ?int $defaultStructureId = null,
        public int $sortOrder = 10,
        public int $specialAccess = 1,
        public ?string $jwksCachedAt = null
    ) {
        if (!preg_match('/^[a-z0-9][a-z0-9\-_]{1,62}$/', $this->slug)) {
            throw new InvalidArgumentException('SSO provider slug must contain lowercase alphanumeric/dash chars.');
        }
        if (trim($this->displayName) === '') {
            throw new InvalidArgumentException('SSO provider display name cannot be empty.');
        }
    }

    public function isAvailable(): bool
    {
        return $this->specialAccess === 1;
    }

    /**
     * Safe public button descriptor for login templates and unauthenticated endpoints (zero secrets).
     *
     * @return array{slug: string, protocol: string, display_name: string, icon_class: string}
     */
    public function toPublicSummary(): array
    {
        return [
            'slug'         => $this->slug,
            'protocol'     => $this->protocol->value,
            'display_name' => $this->displayName,
            'icon_class'   => $this->iconClass,
        ];
    }

    /**
     * Safe administrative representation masking encrypted secret keys.
     *
     * @return array<string, mixed>
     */
    public function toAdminSummary(): array
    {
        return [
            'id'                     => $this->id,
            'tier_id'                => $this->tierId,
            'slug'                   => $this->slug,
            'protocol'               => $this->protocol->value,
            'display_name'           => $this->displayName,
            'icon_class'             => $this->iconClass,
            'issuer_url'             => $this->issuerUrl,
            'discovery_url'          => $this->discoveryUrl,
            'authorization_endpoint' => $this->authorizationEndpoint,
            'token_endpoint'         => $this->tokenEndpoint,
            'userinfo_endpoint'      => $this->userinfoEndpoint,
            'end_session_endpoint'   => $this->endSessionEndpoint,
            'jwks_uri'               => $this->jwksUri,
            'client_id'              => $this->clientId,
            'has_client_secret'      => $this->clientSecret !== null && $this->clientSecret !== '',
            'saml_entity_id'         => $this->samlEntityId,
            'saml_sso_url'           => $this->samlSsoUrl,
            'saml_slo_url'           => $this->samlSloUrl,
            'saml_x509_cert'         => $this->samlX509Cert,
            'sp_entity_id'           => $this->spEntityId,
            'sp_x509_cert'           => $this->spX509Cert,
            'has_sp_signing_key'     => $this->spSigningKey !== null && $this->spSigningKey !== '',
            'scopes'                 => $this->scopes,
            'attribute_mapping'      => $this->attributeMapping,
            'group_profile_mapping'  => $this->groupProfileMapping,
            'allowed_domains'        => $this->allowedDomains,
            'jit_enabled'            => $this->jitEnabled,
            'link_policy'            => $this->linkPolicy->value,
            'mfa_policy'             => $this->mfaPolicy->value,
            'default_profile_id'     => $this->defaultProfileId,
            'default_access_id'      => $this->defaultAccessId,
            'default_structure_id'   => $this->defaultStructureId,
            'sort_order'             => $this->sortOrder,
            'special_access'         => $this->specialAccess,
        ];
    }
}
