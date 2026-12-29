<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Oidc;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use App\Core\Security\Sso\Domain\Model\SsoProviderConfig;
use App\Core\Security\Sso\Domain\Repository\SsoProviderRepositoryInterface;
use App\Core\Time\Domain\Contract\NtpTimeSyncServiceInterface;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Security\SsrfProtectionClientInterface;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Resolves OpenID Connect 1.0 `.well-known/openid-configuration` metadata and JWKS signing keysets
 * exclusively via HTTPS + SSRF-guarded outbound HTTP requests with bounded JWKS cache TTL.
 */
final readonly class OidcDiscoveryService
{
    private const int DEFAULT_JWKS_CACHE_TTL_SECONDS = 3600;

    /**
     * @param (Closure(string): list<string>)|null $dnsResolver
     */
    public function __construct(
        private SsrfProtectionClientInterface $httpClient,
        private SsoProviderRepositoryInterface $providerRepository,
        private ?NtpTimeSyncServiceInterface $ntpClock = null,
        private ?Closure $dnsResolver = null,
        private int $jwksCacheTtlSeconds = self::DEFAULT_JWKS_CACHE_TTL_SECONDS
    ) {
    }

    /**
     * Resolves canonical OIDC endpoints from explicit provider configuration or `.well-known` discovery.
     *
     * @return array{
     *     issuer: string,
     *     authorization_endpoint: string,
     *     token_endpoint: string,
     *     userinfo_endpoint: string|null,
     *     end_session_endpoint: string|null,
     *     jwks_uri: string
     * }
     */
    public function discoverEndpoints(SsoProviderConfig $provider): array
    {
        if ($this->hasCompleteExplicitEndpoints($provider)) {
            $tokenUrl = $this->assertSafeHttpsUrl((string) $provider->tokenEndpoint, 'token_endpoint');
            $jwksUri = $this->assertSafeHttpsUrl((string) $provider->jwksUri, 'jwks_uri');
            $authUrl = $this->assertHttpsSchemeOnly(
                (string) $provider->authorizationEndpoint,
                'authorization_endpoint'
            );
            $userinfoUrl = $provider->userinfoEndpoint !== null && trim($provider->userinfoEndpoint) !== ''
                ? $this->assertSafeHttpsUrl($provider->userinfoEndpoint, 'userinfo_endpoint')
                : null;
            $logoutUrl = $provider->endSessionEndpoint !== null && trim($provider->endSessionEndpoint) !== ''
                ? $this->assertHttpsSchemeOnly($provider->endSessionEndpoint, 'end_session_endpoint')
                : null;

            return [
                'issuer'                 => (string) $provider->issuerUrl,
                'authorization_endpoint' => $authUrl,
                'token_endpoint'         => $tokenUrl,
                'userinfo_endpoint'      => $userinfoUrl,
                'end_session_endpoint'   => $logoutUrl,
                'jwks_uri'               => $jwksUri,
            ];
        }

        $discoveryUrl = $this->assertSafeHttpsUrl($this->resolveDiscoveryUrl($provider), 'discovery_url');
        $response = $this->httpClient->get($discoveryUrl, ['Accept' => 'application/json'], 5);
        if ($response['status'] !== 200 || trim($response['body']) === '') {
            throw new UnexpectedValueException(
                'OIDC discovery request failed with status ' . $response['status'] . '.'
            );
        }

        $doc = json_decode($response['body'], true);
        if (!is_array($doc)) {
            throw new UnexpectedValueException('OIDC discovery response is not a valid JSON object.');
        }

        return $this->extractValidatedEndpoints($provider, $doc);
    }

    /**
     * Resolves the JWKS signing key array from unexpired provider cache or fetches fresh keys from `jwks_uri`.
     *
     * @return list<array<string, mixed>>
     */
    public function resolveJwks(SsoProviderConfig $provider, bool $forceRefresh = false): array
    {
        if (!$forceRefresh && $this->isJwksCacheFresh($provider)) {
            $cachedKeys = $this->parseJwksKeys((string) $provider->jwksCacheJson);
            if ($cachedKeys !== []) {
                return $cachedKeys;
            }
        }

        $rawJwksUri = $provider->jwksUri !== null && trim($provider->jwksUri) !== ''
            ? trim($provider->jwksUri)
            : $this->discoverEndpoints($provider)['jwks_uri'];
        $jwksUri = $this->assertSafeHttpsUrl($rawJwksUri, 'jwks_uri');

        $response = $this->httpClient->get($jwksUri, ['Accept' => 'application/json'], 5);
        if ($response['status'] !== 200 || trim($response['body']) === '') {
            throw new UnexpectedValueException('OIDC JWKS fetch failed with status ' . $response['status'] . '.');
        }

        $keys = $this->parseJwksKeys($response['body']);
        if ($keys === []) {
            throw new UnexpectedValueException('OIDC JWKS endpoint returned zero signing keys.');
        }

        if ($provider->id > 0) {
            $this->providerRepository->forTierId($provider->tierId)->updateJwksCache($provider->id, $response['body']);
        }

        return $keys;
    }

    private function hasCompleteExplicitEndpoints(SsoProviderConfig $provider): bool
    {
        return $provider->issuerUrl !== null && trim($provider->issuerUrl) !== ''
            && $provider->authorizationEndpoint !== null && trim($provider->authorizationEndpoint) !== ''
            && $provider->tokenEndpoint !== null && trim($provider->tokenEndpoint) !== ''
            && $provider->jwksUri !== null && trim($provider->jwksUri) !== '';
    }

    private function resolveDiscoveryUrl(SsoProviderConfig $provider): string
    {
        if ($provider->discoveryUrl !== null && trim($provider->discoveryUrl) !== '') {
            return trim($provider->discoveryUrl);
        }

        if ($provider->issuerUrl !== null && trim($provider->issuerUrl) !== '') {
            return rtrim(trim($provider->issuerUrl), '/') . '/.well-known/openid-configuration';
        }

        throw new UnexpectedValueException('OIDC provider requires an issuer_url or discovery_url.');
    }

    /**
     * @param array<string, mixed> $doc
     * @return array{
     *     issuer: string,
     *     authorization_endpoint: string,
     *     token_endpoint: string,
     *     userinfo_endpoint: string|null,
     *     end_session_endpoint: string|null,
     *     jwks_uri: string
     * }
     */
    private function extractValidatedEndpoints(SsoProviderConfig $provider, array $doc): array
    {
        $issuer = $this->readDocEndpoint($doc, 'issuer') ?? '';
        $authUrl = $this->readDocEndpoint($doc, 'authorization_endpoint', $provider->authorizationEndpoint) ?? '';
        $tokenUrl = $this->readDocEndpoint($doc, 'token_endpoint', $provider->tokenEndpoint) ?? '';
        $jwksUri = $this->readDocEndpoint($doc, 'jwks_uri', $provider->jwksUri) ?? '';

        if ($issuer === '' || $authUrl === '' || $tokenUrl === '' || $jwksUri === '') {
            throw new UnexpectedValueException('OIDC discovery document is missing mandatory endpoints.');
        }

        $this->assertMatchingConfiguredIssuer($provider, $issuer);

        $userinfoUrl = $this->readDocEndpoint($doc, 'userinfo_endpoint', $provider->userinfoEndpoint);
        $logoutUrl = $this->readDocEndpoint($doc, 'end_session_endpoint', $provider->endSessionEndpoint);

        return [
            'issuer'                 => $issuer,
            'authorization_endpoint' => $this->assertHttpsSchemeOnly($authUrl, 'authorization_endpoint'),
            'token_endpoint'         => $this->assertSafeHttpsUrl($tokenUrl, 'token_endpoint'),
            'userinfo_endpoint'      => $userinfoUrl !== null
                ? $this->assertSafeHttpsUrl($userinfoUrl, 'userinfo_endpoint')
                : null,
            'end_session_endpoint'   => $logoutUrl !== null
                ? $this->assertHttpsSchemeOnly($logoutUrl, 'end_session_endpoint')
                : null,
            'jwks_uri'               => $this->assertSafeHttpsUrl($jwksUri, 'jwks_uri'),
        ];
    }

    /**
     * @param array<string, mixed> $doc
     */
    private function readDocEndpoint(array $doc, string $key, ?string $fallback = null): ?string
    {
        $raw = is_string($doc[$key] ?? null) ? trim($doc[$key]) : trim((string) $fallback);
        return $raw !== '' ? $raw : null;
    }

    private function assertMatchingConfiguredIssuer(SsoProviderConfig $provider, string $issuer): void
    {
        $configured = $provider->issuerUrl !== null ? rtrim(trim($provider->issuerUrl), '/') : '';
        if ($configured !== '' && rtrim($issuer, '/') !== $configured) {
            throw new UnexpectedValueException('OIDC discovery issuer mismatch against configured issuer_url.');
        }
    }

    private function isJwksCacheFresh(SsoProviderConfig $provider): bool
    {
        $cacheJson = $provider->jwksCacheJson !== null ? trim($provider->jwksCacheJson) : '';
        $cachedAt = $provider->jwksCachedAt !== null ? trim($provider->jwksCachedAt) : '';
        if ($cacheJson === '' || $cachedAt === '') {
            return false;
        }
        $cachedTs = $this->parseUtcTimestamp($cachedAt);
        if ($cachedTs === null) {
            return false;
        }

        $now = $this->ntpClock !== null ? $this->ntpClock->getAdjustedTimestamp() : time();

        return ($now - $cachedTs) < max(1, $this->jwksCacheTtlSeconds);
    }

    private function parseUtcTimestamp(string $value): ?int
    {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        if ($dt !== false) {
            return $dt->getTimestamp();
        }

        $hasExplicitTz = preg_match('/(?:Z|[+-]\d{2}:?\d{2}|\bUTC\b|\bGMT\b)$/i', $value) === 1;
        $ts = strtotime($hasExplicitTz ? $value : ($value . ' UTC'));

        return $ts !== false ? $ts : null;
    }

    private function assertSafeHttpsUrl(string $rawUrl, string $fieldName): string
    {
        $httpsUrl = $this->assertHttpsSchemeOnly($rawUrl, $fieldName);
        try {
            return SsrfGuard::assertUrlSafe($httpsUrl, false, $this->dnsResolver);
        } catch (InvalidArgumentException $e) {
            throw new UnexpectedValueException(
                'OIDC SSRF guard blocked ' . $fieldName . ': ' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    private function assertHttpsSchemeOnly(string $rawUrl, string $fieldName): string
    {
        $trimmed = trim($rawUrl);
        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        $host = (string) parse_url($trimmed, PHP_URL_HOST);
        if ($scheme !== 'https' || $host === '') {
            throw new UnexpectedValueException('OIDC ' . $fieldName . ' must use a valid https:// URL.');
        }

        return $trimmed;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parseJwksKeys(string $rawJson): array
    {
        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded) || !isset($decoded['keys']) || !is_array($decoded['keys'])) {
            return [];
        }

        $keys = [];
        foreach ($decoded['keys'] as $entry) {
            if (is_array($entry) && isset($entry['kty']) && is_string($entry['kty'])) {
                $keys[] = $entry;
            }
        }

        return $keys;
    }
}
