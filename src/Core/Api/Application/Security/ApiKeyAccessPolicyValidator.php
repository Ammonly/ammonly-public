<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Routing\ResolvedApiRouteContextResolver;
use App\Core\Api\Domain\Model\ApiKey;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Api\Domain\Model\ResolvedApiRouteContext;
use App\Core\Security\Http\ClientIpResolver;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Shared fail-closed access policy validator for database-backed API keys (`ApiKey`).
 *
 * Enforces identical usability, secondary client secret (`X-API-Secret`), 3-Plane isolation,
 * IP/CIDR allowlisting (`ClientIpResolver`), and mTLS certificate SHA-256 fingerprint pinning
 * across `GlobalAuthenticationMiddleware` and `ApiTokenMiddleware`.
 *
 * @package App\Core\Api\Application\Security
 */
final readonly class ApiKeyAccessPolicyValidator
{
    private const string ENV_TRUST_CLIENT_CERT_HEADER = 'TRUST_CLIENT_CERT_HEADER';

    public function __construct(
        private ?ClientIpResolver $ipResolver = null,
        private ?bool $trustClientCertHeader = null,
    ) {
    }

    /**
     * Returns whether `X-Client-Cert-Fingerprint` header fallback is explicitly enabled via env.
     */
    public static function trustClientCertHeaderFromEnvironment(): bool
    {
        $raw = strtolower(trim(
            (string) ($_ENV[self::ENV_TRUST_CLIENT_CERT_HEADER] ?? getenv(self::ENV_TRUST_CLIENT_CERT_HEADER) ?: '')
        ));

        return in_array($raw, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Evaluates all mandatory policy constraints for an API key on the current `/api/v1/*` request.
     */
    public function isPermitted(?ApiKey $apiKey, ServerRequestInterface $request): bool
    {
        if (
            $apiKey === null
            || !str_starts_with($request->getUri()->getPath(), '/api/v1/')
            || !$apiKey->isUsable()
            || !$apiKey->verifyClientSecret($request->getHeaderLine('X-API-Secret'))
            || !$this->isApiKeyPermittedOnPlane($request, $apiKey)
        ) {
            return false;
        }

        $resolver = $this->ipResolver ?? ClientIpResolver::fromEnvironment();
        $clientIp = $resolver->resolve($request);
        $mtlsFingerprint = $this->resolveClientCertFingerprint($request, $resolver);

        return $apiKey->isIpAllowed($clientIp)
            && $this->matchesMtlsFingerprint($apiKey->mtlsFingerprint, $mtlsFingerprint);
    }

    /**
     * Verifies that the API key plane (`system|user|guest`) and system-account status match the target route plane.
     */
    public function isApiKeyPermittedOnPlane(ServerRequestInterface $request, ApiKey $apiKey): bool
    {
        $resolved = $request->getAttribute(ResolvedApiRouteContext::ATTRIBUTE_NAME);
        if (!$resolved instanceof ResolvedApiRouteContext) {
            $path = $request->getUri()->getPath();
            if (!str_starts_with($path, '/api/v1/')) {
                return false;
            }
            $resolved = (new ResolvedApiRouteContextResolver())->resolve($request);
        }
        if ($resolved->plane === ApiPlane::System && !$apiKey->isSystemAccount) {
            return false;
        }

        return $apiKey->apiPlane === $resolved->plane;
    }

    /**
     * Resolves mTLS client certificate SHA-256 fingerprint from direct TLS cert/param or opt-in trusted proxy.
     */
    public function resolveClientCertFingerprint(
        ServerRequestInterface $request,
        ?ClientIpResolver $ipResolver = null,
    ): ?string {
        $serverParams = $request->getServerParams();
        $rawCert = trim((string) ($serverParams['SSL_CLIENT_CERT'] ?? ''));
        $directFp = $this->normalizeFingerprint((string) ($serverParams['SSL_CLIENT_FINGERPRINT'] ?? ''));
        if ($rawCert !== '' || $directFp !== '') {
            $verifyStatus = strtoupper(trim((string) ($serverParams['SSL_CLIENT_VERIFY'] ?? '')));
            if ($verifyStatus !== 'SUCCESS') {
                return null;
            }

            return $rawCert !== '' ? $this->computeCertSha256Fingerprint($rawCert) : $directFp;
        }

        return $this->resolveTrustedProxyCertHeader($request, $serverParams, $ipResolver);
    }

    /** @param array<string, mixed> $serverParams */
    private function resolveTrustedProxyCertHeader(
        ServerRequestInterface $request,
        array $serverParams,
        ?ClientIpResolver $ipResolver,
    ): ?string {
        $trustHeader = $this->trustClientCertHeader ?? self::trustClientCertHeaderFromEnvironment();
        if (!$trustHeader) {
            return null;
        }

        $resolver = $ipResolver ?? $this->ipResolver ?? ClientIpResolver::fromEnvironment();
        $remoteAddr = trim((string) ($serverParams['REMOTE_ADDR'] ?? ''));
        $isTrustedPeer = $remoteAddr !== ''
            && filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false
            && $resolver->isTrustedProxy($remoteAddr);
        if (!$isTrustedPeer) {
            return null;
        }

        $headerFp = $this->normalizeFingerprint($request->getHeaderLine('X-Client-Cert-Fingerprint'));

        return $headerFp !== '' ? $headerFp : null;
    }

    private function matchesMtlsFingerprint(?string $expectedRaw, ?string $presentedRaw): bool
    {
        $expected = $this->normalizeFingerprint($expectedRaw);
        if ($expected === '') {
            return true;
        }
        $actual = $this->normalizeFingerprint($presentedRaw);

        return $actual !== '' && hash_equals($expected, $actual);
    }

    private function normalizeFingerprint(?string $raw): string
    {
        if ($raw === null) {
            return '';
        }
        $stripped = (string) preg_replace('/\Asha256\s*:\s*/i', '', trim($raw));

        return strtolower((string) preg_replace('/[:\s]+/', '', $stripped));
    }

    private function computeCertSha256Fingerprint(string $rawCert): ?string
    {
        $pem = str_contains($rawCert, '%20') || str_contains($rawCert, '%0A') || str_contains($rawCert, '%0a')
            ? rawurldecode($rawCert)
            : $rawCert;
        if (preg_match('/-----BEGIN CERTIFICATE-----(.*?)-----END CERTIFICATE-----/s', $pem, $matches) !== 1) {
            return null;
        }
        $der = base64_decode((string) preg_replace('/\s+/', '', $matches[1]), true);

        return is_string($der) && $der !== '' ? hash('sha256', $der) : null;
    }
}
