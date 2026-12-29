<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\SsoProviders\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use App\Core\Security\Sso\Domain\Model\SsoLinkPolicy;
use App\Core\Security\Sso\Domain\Model\SsoMfaPolicy;
use App\Core\Security\Sso\Domain\Model\SsoProtocol;
use App\Core\Security\Sso\Domain\Model\SsoProviderConfig;
use App\Core\Security\Sso\Domain\Repository\SsoProviderRepositoryInterface;
use App\Core\Security\Sso\Oidc\OidcDiscoveryService;
use App\Core\Security\Sso\Saml\SamlXmlSignatureVerifier;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Security\SsoProviders\Application\DTO\SsoProviderUpsertRequestDto;
use Closure;
use InvalidArgumentException;

/**
 * Application service orchestrating multi-tier SSO provider CRUD and live OIDC/SAML connection probes.
 *
 * @package App\Modules\Panel\Security\SsoProviders\Application\Service
 */
final readonly class SsoProviderManagementApplicationService
{
    public function __construct(
        private SsoProviderRepositoryInterface $providerRepository,
        private OidcDiscoveryService $oidcDiscoveryService,
        private ?Closure $dnsResolver = null,
    ) {
    }

    public static function fromControllerArgs(
        object $providerSource,
        ?OidcDiscoveryService $oidcDiscoveryService = null,
        ?Closure $dnsResolver = null,
    ): self {
        if ($providerSource instanceof self) {
            return $providerSource;
        }
        if (!$providerSource instanceof SsoProviderRepositoryInterface || $oidcDiscoveryService === null) {
            throw new InvalidArgumentException(
                'Valid SSO provider repository and OIDC discovery service are required.'
            );
        }

        return new self($providerSource, $oidcDiscoveryService, $dnsResolver);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listManageableSummaries(int $tierId): array
    {
        $providers = $this->providerRepository->forTierId($tierId)->findAllManageable();

        return array_values(array_map(
            static fn(SsoProviderConfig $p): array => $p->toAdminSummary(),
            $providers
        ));
    }

    public function findProvider(int $tierId, int $id): ?SsoProviderConfig
    {
        return $this->providerRepository->forTierId($tierId)->findById($id);
    }

    public function createProvider(SsoProviderUpsertRequestDto $dto, int $actorUserId): SsoProviderConfig
    {
        $config = $this->hydrateConfig(0, $dto, null);

        return $this->providerRepository
            ->forTierId($config->tierId)
            ->save($config, max(1, $actorUserId));
    }

    public function updateProvider(
        int $id,
        SsoProviderUpsertRequestDto $dto,
        SsoProviderConfig $existing,
        int $actorUserId,
    ): SsoProviderConfig {
        $config = $this->hydrateConfig($id, $dto, $existing);

        return $this->providerRepository
            ->forTierId($dto->tierId)
            ->save($config, max(1, $actorUserId));
    }

    public function markDeleted(int $tierId, int $id): bool
    {
        return $this->providerRepository->forTierId($tierId)->markDeleted($id);
    }

    /**
     * @return array{ok: bool, data?: array<string, mixed>, error?: string}
     */
    public function probeProvider(SsoProviderConfig $provider): array
    {
        if ($provider->protocol === SsoProtocol::Oidc) {
            $endpoints = $this->oidcDiscoveryService->discoverEndpoints($provider);
            $jwks = $this->oidcDiscoveryService->resolveJwks($provider, true);

            return [
                'ok'   => true,
                'data' => [
                    'protocol'  => 'oidc',
                    'reachable' => true,
                    'endpoints' => $endpoints,
                    'jwks_keys' => count($jwks),
                ],
            ];
        }

        $certPem = SamlXmlSignatureVerifier::normalizeX509Certificate((string) $provider->samlX509Cert);
        $parsed = openssl_x509_parse($certPem);
        if (!is_array($parsed)) {
            return ['ok' => false, 'error' => 'Configured IdP X.509 certificate is invalid.'];
        }

        $validTo = isset($parsed['validTo_time_t'])
            ? gmdate(DATE_ATOM, (int) $parsed['validTo_time_t'])
            : null;

        return [
            'ok'   => true,
            'data' => [
                'protocol'   => 'saml2',
                'valid_cert' => true,
                'subject'    => $parsed['name'] ?? '',
                'valid_to'   => $validTo,
            ],
        ];
    }

    private function hydrateConfig(
        int $id,
        SsoProviderUpsertRequestDto $dto,
        ?SsoProviderConfig $existing,
    ): SsoProviderConfig {
        foreach ([
            $dto->issuerUrl, $dto->discoveryUrl, $dto->authorizationEndpoint,
            $dto->tokenEndpoint, $dto->userinfoEndpoint, $dto->endSessionEndpoint,
            $dto->jwksUri, $dto->samlSsoUrl, $dto->samlSloUrl,
        ] as $url) {
            if (trim($url) !== '') {
                SsrfGuard::assertUrlSafe(trim($url), false, $this->dnsResolver);
            }
        }
        $secret = trim($dto->clientSecret) !== '' ? trim($dto->clientSecret) : $existing?->clientSecret;
        $signingKey = trim($dto->spSigningKey) !== '' ? trim($dto->spSigningKey) : $existing?->spSigningKey;

        return new SsoProviderConfig(
            id: $id, tierId: AppTier::tryFromTierId($dto->tierId)?->tierId() ?? 1,
            slug: strtolower(trim($dto->slug)), protocol: SsoProtocol::from($dto->protocol),
            displayName: trim($dto->displayName),
            iconClass: trim($dto->iconClass) !== '' ? trim($dto->iconClass) : 'bi bi-shield-lock',
            issuerUrl: $this->nullIfEmpty($dto->issuerUrl), discoveryUrl: $this->nullIfEmpty($dto->discoveryUrl),
            authorizationEndpoint: $this->nullIfEmpty($dto->authorizationEndpoint),
            tokenEndpoint: $this->nullIfEmpty($dto->tokenEndpoint),
            userinfoEndpoint: $this->nullIfEmpty($dto->userinfoEndpoint),
            endSessionEndpoint: $this->nullIfEmpty($dto->endSessionEndpoint),
            jwksUri: $this->nullIfEmpty($dto->jwksUri), jwksCacheJson: $existing?->jwksCacheJson,
            clientId: $this->nullIfEmpty($dto->clientId), clientSecret: $secret,
            samlEntityId: $this->nullIfEmpty($dto->samlEntityId), samlSsoUrl: $this->nullIfEmpty($dto->samlSsoUrl),
            samlSloUrl: $this->nullIfEmpty($dto->samlSloUrl), samlX509Cert: $this->nullIfEmpty($dto->samlX509Cert),
            spEntityId: $this->nullIfEmpty($dto->spEntityId), spX509Cert: $this->nullIfEmpty($dto->spX509Cert),
            spSigningKey: $signingKey, scopes: array_values(array_filter(array_map('strval', $dto->scopes))),
            attributeMapping: $dto->attributeMapping, groupProfileMapping: $dto->groupProfileMapping,
            allowedDomains: array_values(array_filter(array_map('strval', $dto->allowedDomains))),
            jitEnabled: $dto->jitEnabled, linkPolicy: SsoLinkPolicy::from($dto->linkPolicy),
            mfaPolicy: SsoMfaPolicy::from($dto->mfaPolicy), defaultProfileId: $dto->defaultProfileId,
            defaultAccessId: $dto->defaultAccessId, defaultStructureId: $dto->defaultStructureId,
            sortOrder: max(0, $dto->sortOrder), specialAccess: $dto->specialAccess
        );
    }

    private function nullIfEmpty(string $value): ?string
    {
        return trim($value) !== '' ? trim($value) : null;
    }
}
