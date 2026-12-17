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
    public function __construct(
        private ?ClientIpResolver $ipResolver = null,
    ) {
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

        return $apiKey->isIpAllowed($clientIp) && $apiKey->isMtlsAllowed($mtlsFingerprint);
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
     * Resolves mTLS client certificate SHA-256 fingerprint from direct TLS server param or trusted reverse proxy.
     */
    public function resolveClientCertFingerprint(
        ServerRequestInterface $request,
        ?ClientIpResolver $ipResolver = null,
    ): ?string {
        $serverParams = $request->getServerParams();
        $directFp = trim((string) ($serverParams['SSL_CLIENT_FINGERPRINT'] ?? ''));
        if ($directFp !== '') {
            return $directFp;
        }

        $resolver = $ipResolver ?? $this->ipResolver ?? ClientIpResolver::fromEnvironment();
        $remoteAddr = trim((string) ($serverParams['REMOTE_ADDR'] ?? ''));
        $isTrustedPeer = $remoteAddr !== ''
            && filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false
            && $resolver->isTrustedProxy($remoteAddr);
        if (!$isTrustedPeer) {
            return null;
        }

        $headerFp = trim($request->getHeaderLine('X-Client-Cert-Fingerprint'));

        return $headerFp !== '' ? $headerFp : null;
    }
}
